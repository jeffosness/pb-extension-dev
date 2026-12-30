<?php
// server/public/api/crm/agencyzoom/agencyzoom_helpers.php
//
// Shared AgencyZoom API helpers (GH #277). Used by save_credentials.php,
// oauth_disconnect.php, the call + transcript loggers and the token-refresh
// cron. Everything here is webhook-safe: no api_error()/exit — callers that
// are extension-facing endpoints decide how to fail.
//
// AgencyZoom API base: https://api.agencyzoom.com/v1/api/
// Spec: https://api.agencyzoom.com/openapi/agencyzoom.yaml
// Auth: POST auth/login {username, password, version:2} →
//         { jwt (24h), refreshToken (7d), expiresIn, tokenType, ownerAgent }
//       POST auth/refresh {refreshToken} → a NEW jwt + a NEW refreshToken.
//       The refresh token ROTATES: the old one returns 401 once used. Two
//       concurrent refreshes would therefore log the rep out, so every refresh
//       runs under a per-client flock (az_with_token_lock).
//       Requests carry `Authorization: Bearer <jwt>` and act with the logged-in
//       user's own permissions.
//
// Call logging model (verified against a live account 2026-12-04, see CRMS.md
// → AgencyZoom reference): a "Call Activity" in AgencyZoom IS a task with
// taskType "call". Completing a task writes a TASK entry to the lead's activity
// feed carrying the task's HTML comments. So a logged call = our HTML call block
// appended to the lead's oldest open call task, then that task completed — or,
// when there's no such task, a new call task created and completed.
//
// Gotchas the code below works around:
//   - GET tasks/{id} returns comments with the HTML STRIPPED. Writing that back
//     flattens AgencyZoom's own formatting, so we never read-modify-write via
//     it. We read the original HTML once from GET leads/{id}/tasks (which keeps
//     HTML) and keep our own copy of everything we add (the "task doc").
//   - Completed tasks drop out of leads/{id}/tasks, so later writes (a second
//     number on the same lead, the transcript) render from the task doc.
//   - PUT tasks/{id} with only {comments} is a partial update (title, due date,
//     assignee are kept). A completed task can still be updated and stays done.
//   - GET tasks/{id} for a missing id is `200 null`; completing one is a 500.

if (!defined('AGENCYZOOM_API_BASE')) {
  define('AGENCYZOOM_API_BASE', 'https://api.agencyzoom.com/v1/api/');
}

// Refresh the jwt this long before it actually expires.
const AZ_JWT_EARLY_REFRESH_SECONDS = 600;

// The cron refreshes any connection whose refresh token has less than this
// left. The refresh token lives 7 days; the cron runs daily, so 5 days of
// headroom survives several missed runs.
const AZ_CRON_REFRESH_WHEN_REMAINING = 5 * 86400;

/**
 * One HTTP call to the AgencyZoom API. $path is relative to AGENCYZOOM_API_BASE.
 * Returns [$httpCode, $json, $raw, $info] where $info is describe_api_failure-
 * ready (http_code, raw_body, curl_error) so transport failures still log why.
 */
function az_http(string $method, string $path, ?array $body = null, ?string $jwt = null, int $timeout = 20): array {
  $ch = curl_init(AGENCYZOOM_API_BASE . ltrim($path, '/'));
  $headers = ['Accept: application/json'];
  if ($jwt !== null && $jwt !== '') $headers[] = 'Authorization: Bearer ' . $jwt;
  $opts = [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST  => strtoupper($method),
    CURLOPT_TIMEOUT        => $timeout,
  ];
  if ($body !== null) {
    $headers[] = 'Content-Type: application/json';
    $opts[CURLOPT_POSTFIELDS] = json_encode($body);
  }
  $opts[CURLOPT_HTTPHEADER] = $headers;
  curl_setopt_array($ch, $opts);
  $raw  = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err  = curl_error($ch);
  curl_close($ch);
  $json = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
  $info = ['http_code' => $code, 'raw_body' => is_string($raw) ? $raw : ''];
  if ($err !== '') $info['curl_error'] = $err;
  return [$code, $json, $raw, $info];
}

/**
 * Log an AgencyZoom failure with AgencyZoom's own error text (CLAUDE.md
 * external-call rule). Routed through _pb_write_api_log so the body snippet is
 * token-scrubbed. AgencyZoom errors look like {"error": "..."} (auth) or
 * {"name","message","code","status"} (everything else); describe_api_failure
 * reads both.
 */
function az_log_failure(string $event, array $info, $json, array $extra = []): void {
  // A 2xx body that failed our checks can hold lead data (names, phones);
  // only error bodies are worth logging.
  $code = (int)($info['http_code'] ?? 0);
  if ($code >= 200 && $code < 300) { $json = null; $info['raw_body'] = ''; }
  $fail = describe_api_failure($info, $json);
  _pb_write_api_log($event, $extra + [
    'status'       => $fail['status'],
    'provider_msg' => $fail['message'],
    'body_snippet' => $fail['body_snippet'],
    'curl_error'   => $fail['curl_error'],
  ]);
}

// ---------------------------------------------------------------------------
// Tokens
// ---------------------------------------------------------------------------

/** Decode a JWT's claims WITHOUT verifying it (we only read our own tokens' exp/sub). */
function az_jwt_claims(string $jwt): array {
  $parts = explode('.', $jwt);
  if (count($parts) !== 3) return [];
  $b64 = strtr($parts[1], '-_', '+/');
  $b64 .= str_repeat('=', (4 - strlen($b64) % 4) % 4);
  $claims = json_decode((string)base64_decode($b64, true), true);
  return is_array($claims) ? $claims : [];
}

/**
 * The AgencyZoom userId from a token's `sub` claim: base64 of the numeric
 * userId (observed: "MTk5NTU0" → 199554). Tolerates a plain numeric sub.
 * NOTE: only the REFRESH token carries `sub`; the access jwt's claims are just
 * aud/exp/iat/iss/jti/nbf (verified live 2026-12-04).
 */
function az_user_id_from_jwt(string $jwt): ?int {
  $sub = (string)(az_jwt_claims($jwt)['sub'] ?? '');
  if ($sub === '') return null;
  if (ctype_digit($sub)) return (int)$sub;
  $decoded = base64_decode($sub, true);
  return (is_string($decoded) && ctype_digit($decoded)) ? (int)$decoded : null;
}

/**
 * Turn a login/refresh response into the token-file fields. Returns null when
 * the response doesn't carry both tokens. Expiry comes from the JWT `exp`
 * claims when present (authoritative), else from expiresIn / the documented
 * 7-day refresh lifetime.
 */
function az_tokens_from_auth_response($resp, ?int $now = null): ?array {
  $now = $now ?? time();
  if (!is_array($resp)) return null;
  $jwt     = (string)($resp['jwt'] ?? '');
  $refresh = (string)($resp['refreshToken'] ?? '');
  if ($jwt === '' || $refresh === '') return null;

  $jwtExp = (int)(az_jwt_claims($jwt)['exp'] ?? 0);
  if ($jwtExp <= 0) $jwtExp = $now + (int)($resp['expiresIn'] ?? 86400);
  $refreshExp = (int)(az_jwt_claims($refresh)['exp'] ?? 0);
  if ($refreshExp <= 0) $refreshExp = $now + 7 * 86400;

  return [
    'jwt'                => $jwt,
    'refresh_token'      => $refresh,
    'expires_at'         => $jwtExp - AZ_JWT_EARLY_REFRESH_SECONDS,
    'refresh_expires_at' => $refreshExp,
    'user_id'            => az_user_id_from_jwt($refresh) ?? az_user_id_from_jwt($jwt),
    'needs_reconnect'    => false,
    'refreshed_at'       => $now,
  ];
}

/**
 * Exchange email + password for tokens (POST auth/login, version 2). The
 * password is used for this one request and never stored or logged. Returns the
 * token fields, or null with:
 *   $failKind 'rejected'    — AgencyZoom said no (4xx): wrong email/password
 *             'unavailable' — couldn't reach AgencyZoom / 5xx / unexpected body,
 *                             so we must NOT tell the rep their password is wrong
 *   $failMsg  AgencyZoom's own message for a rejection (safe to show the rep,
 *             e.g. "Invalid user name and/or password"), else null.
 */
function az_login(string $username, string $password, ?string &$failMsg = null, ?string &$failKind = null): ?array {
  list($code, $json, $raw, $info) = az_http('POST', 'auth/login', [
    'username' => $username,
    'password' => $password,
    'version'  => 2,
  ]);
  $tokens = ($code === 200) ? az_tokens_from_auth_response($json) : null;
  if ($tokens === null) {
    $failKind = ($code >= 400 && $code < 500) ? 'rejected' : 'unavailable';
    $failMsg  = null;
    if ($failKind === 'rejected') {
      $fail = describe_api_failure($info, $json);
      $failMsg = $fail['message'] !== '' ? $fail['message'] : null;
    }
    az_log_failure('agencyzoom_login.error', $info, $json, ['fail_kind' => $failKind]);
    return null;
  }
  return $tokens;
}

/**
 * Look up the rep's employee id — the id tasks use in assignees[].id and
 * assigneeId — from their userId (GET employees maps userId → id). Returns null
 * when it can't be found (e.g. a producer without access to the employee list);
 * the call logger then never closes an existing task, only creates new ones.
 */
function az_lookup_assignee_id(string $jwt, ?int $userId): ?int {
  if ($userId === null) return null;
  list($code, $json, $raw, $info) = az_http('GET', 'employees', null, $jwt);
  if ($code !== 200 || !is_array($json)) {
    az_log_failure('agencyzoom_employees.error', $info, $json);
    return null;
  }
  foreach ($json as $e) {
    if (is_array($e) && (int)($e['userId'] ?? 0) === $userId && isset($e['id'])) {
      return (int)$e['id'];
    }
  }
  _pb_write_api_log('agencyzoom_employees.no_match', ['employee_count' => count($json)]);
  return null;
}

/**
 * Run $fn while holding this client's exclusive token lock. Every write to the
 * token file (refresh, connect, disconnect) goes through here so a refresh can
 * never race a disconnect and resurrect deleted tokens, and two refreshes can
 * never spend the same single-use refresh token.
 */
function az_with_token_lock(string $client_id, callable $fn) {
  // Keyed on the CURRENT id (not the token file's path, which moves during a
  // client_id rotation) so old-id and new-id callers share one lock. A
  // rotation holds this lock under both names while it moves the file; if one
  // finished while we waited, the current id changed, so take the new lock.
  for ($attempt = 0; ; $attempt++) {
    $current = client_id_current($client_id);
    $path = client_token_path_raw('agencyzoom', $current) . '.lock';
    $old  = umask(0077);
    $fh   = @fopen($path, 'c');
    umask($old);
    if ($fh === false) {
      _pb_write_api_log('agencyzoom_token_lock.unavailable', [
        'client_id_hash' => substr(hash('sha256', $client_id), 0, 12),
      ]);
      return $fn(); // proceed unlocked rather than drop the call log
    }
    flock($fh, LOCK_EX);
    if ($attempt >= 2 || client_id_current($client_id) === $current) break;
    flock($fh, LOCK_UN);
    fclose($fh);
  }
  try {
    return $fn();
  } finally {
    flock($fh, LOCK_UN);
    fclose($fh);
  }
}

/**
 * Return a usable jwt for this client, refreshing it under the lock when it's
 * near expiry (or always, with $force — the cron's keep-alive). Returns null
 * with $failReason one of: not_connected | needs_reconnect | refresh_rejected |
 * refresh_failed.
 *
 * refresh_rejected (AgencyZoom 401s the refresh token: expired, password
 * changed, already used) marks the connection needs_reconnect so the popup asks
 * the rep to log in again. A transport error / 5xx is transient and doesn't.
 */
function az_get_access_token(string $client_id, ?string &$failReason = null, bool $force = false): ?string {
  $tokens = load_agencyzoom_tokens($client_id);
  if (!is_array($tokens) || empty($tokens['refresh_token'])) { $failReason = 'not_connected'; return null; }
  if (!empty($tokens['needs_reconnect'])) { $failReason = 'needs_reconnect'; return null; }
  if (!$force && !empty($tokens['jwt']) && time() < (int)($tokens['expires_at'] ?? 0)) {
    return (string)$tokens['jwt'];
  }

  return az_with_token_lock($client_id, function () use ($client_id, $force, &$failReason) {
    // Re-read under the lock: another request may have refreshed (spending the
    // refresh token we read above) or the rep may have disconnected.
    $tokens = load_agencyzoom_tokens($client_id);
    if (!is_array($tokens) || empty($tokens['refresh_token'])) { $failReason = 'not_connected'; return null; }
    if (!empty($tokens['needs_reconnect'])) { $failReason = 'needs_reconnect'; return null; }
    $fresh = !empty($tokens['jwt']) && time() < (int)($tokens['expires_at'] ?? 0);
    if ($fresh && (!$force || time() - (int)($tokens['refreshed_at'] ?? 0) < 3600)) {
      return (string)$tokens['jwt'];
    }

    list($code, $json, $raw, $info) = az_http('POST', 'auth/refresh', ['refreshToken' => (string)$tokens['refresh_token']]);
    $new = ($code === 200) ? az_tokens_from_auth_response($json) : null;
    $hash = substr(hash('sha256', $client_id), 0, 12);
    if ($new === null) {
      // A transport failure (http 0) after AgencyZoom already rotated the token
      // leaves us holding a spent refresh token; the next refresh will 401 and
      // ask the rep to reconnect. Flag it so support can tell the two apart.
      az_log_failure('agencyzoom_token_refresh.error', $info, $json, [
        'client_id_hash'       => $hash,
        'possible_spent_token' => $code === 0,
      ]);
      if ($code === 401) {
        $tokens['needs_reconnect'] = true;
        save_agencyzoom_tokens($client_id, $tokens);
        $failReason = 'refresh_rejected';
      } else {
        $failReason = 'refresh_failed';
      }
      return null;
    }
    // Keep the fields the refresh response doesn't carry (assignee_id, created_at).
    save_agencyzoom_tokens($client_id, array_merge($tokens, $new));
    _pb_write_api_log('agencyzoom_token_refresh.ok', ['client_id_hash' => $hash, 'forced' => $force]);
    return $new['jwt'];
  });
}

/**
 * The rep's employee id, looking it up again when connect-time lookup failed
 * (a transient error there would otherwise leave every call creating new tasks
 * until the rep reconnects). At most one retry per hour; persisted under the
 * token lock.
 */
function az_ensure_assignee_id(string $client_id, string $jwt): ?int {
  $tokens = load_agencyzoom_tokens($client_id);
  if (!is_array($tokens)) return null;
  if (isset($tokens['assignee_id']) && $tokens['assignee_id'] !== null) return (int)$tokens['assignee_id'];
  if (time() - (int)($tokens['assignee_lookup_at'] ?? 0) < 3600) return null;

  $id = az_lookup_assignee_id($jwt, isset($tokens['user_id']) ? (int)$tokens['user_id'] : null);
  az_with_token_lock($client_id, function () use ($client_id, $id) {
    $t = load_agencyzoom_tokens($client_id);
    if (!is_array($t)) return; // disconnected meanwhile
    $t['assignee_id'] = $id;
    $t['assignee_lookup_at'] = time();
    save_agencyzoom_tokens($client_id, $t);
  });
  return $id;
}

// ---------------------------------------------------------------------------
// Picking the task (pure)
// ---------------------------------------------------------------------------

/**
 * Choose which open task a call closes: the OLDEST open task on the lead whose
 * type is "call", due on or before $todayYmd, and assigned to this rep. Returns
 * the task row, or null (→ the caller creates a new call task).
 *
 * $tasks is the GET leads/{id}/tasks array. The type lives in
 * agencyTodo.taskType (the top-level row has no type). Oldest = earliest
 * dueDate, then taskDateTime, then id. A null $assigneeId (lookup failed)
 * matches nothing, so we never close a teammate's task by accident.
 */
function az_pick_task(array $tasks, ?int $assigneeId, string $todayYmd): ?array {
  if ($assigneeId === null) return null;
  $candidates = [];
  foreach ($tasks as $t) {
    if (!is_array($t)) continue;
    if ((int)($t['status'] ?? -1) !== 0) continue;
    $type = $t['agencyTodo']['taskType'] ?? $t['taskType'] ?? null;
    if ($type !== 'call') continue;
    $due = substr((string)($t['dueDate'] ?? ''), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || strcmp($due, $todayYmd) > 0) continue;
    $mine = false;
    foreach (($t['assignees'] ?? []) as $a) {
      if (is_array($a) && (int)($a['id'] ?? 0) === $assigneeId) { $mine = true; break; }
    }
    if (!$mine || empty($t['id'])) continue;
    $candidates[] = $t;
  }
  if (!$candidates) return null;
  usort($candidates, function ($a, $b) {
    return [substr((string)$a['dueDate'], 0, 10), (string)($a['taskDateTime'] ?? ''), (int)$a['id']]
       <=> [substr((string)$b['dueDate'], 0, 10), (string)($b['taskDateTime'] ?? ''), (int)$b['id']];
  });
  return $candidates[0];
}

/**
 * Whether calls may close the rep's existing call tasks (the per-rep setting on
 * the popup's AgencyZoom Settings card, saved as `close_tasks` in the token
 * file by save_settings.php). Absent = true, the original behavior. Off = every
 * call creates its own completed "Call" task and leaves scheduled ones alone,
 * for reps who plan several call tasks per lead per day and close them by hand.
 */
function az_close_tasks_enabled(?array $tokens): bool {
  return !is_array($tokens) || !array_key_exists('close_tasks', $tokens) || $tokens['close_tasks'] !== false;
}

/**
 * The rep's "today" for task due dates. PhoneBurner's call_done start_time is in
 * the rep's own local time ("2026-06-18 10:51:04"), which is exactly the clock
 * AgencyZoom due dates are set in, so prefer it. Fallback: US Pacific, the
 * latest US day, so we never treat a task due "tomorrow" as due.
 */
function az_today_ymd(string $pbStartTime = ''): string {
  if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $pbStartTime, $m)) return $m[1];
  return (new DateTimeImmutable('now', new DateTimeZone('America/Los_Angeles')))->format('Y-m-d');
}

// ---------------------------------------------------------------------------
// HTML blocks (pure)
// ---------------------------------------------------------------------------

function az_h(string $s): string {
  return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Escape text and turn its line breaks into <br/> (AgencyZoom keeps raw newlines as-is). */
function az_lines_to_html(string $s): string {
  return str_replace(["\r\n", "\n", "\r"], '<br/>', az_h($s));
}

/** "45s", "4m 05s", "1h 02m 09s". */
function az_format_duration(int $seconds): string {
  $seconds = max(0, $seconds);
  $h = intdiv($seconds, 3600);
  $m = intdiv($seconds % 3600, 60);
  $s = $seconds % 60;
  if ($h > 0) return sprintf('%dh %02dm %02ds', $h, $m, $s);
  if ($m > 0) return sprintf('%dm %02ds', $m, $s);
  return $s . 's';
}

/** PB start_time ("2026-12-04 10:42:13", rep-local) → "Dec 4, 2026 10:42 AM"; '' if unparsable. */
function az_format_call_time(string $pbStartTime): string {
  $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', trim($pbStartTime));
  return $dt ? $dt->format('M j, Y g:i A') : '';
}

/**
 * The HTML block one call adds to a task's comments. Everything is escaped;
 * the recording link is only included for an https URL.
 *
 * @param array $c ['status','duration'(sec),'start_time','recording_url','notes'(string[])]
 */
function az_build_call_block(array $c): string {
  $status = trim((string)($c['status'] ?? ''));
  $parts  = ['<strong>PhoneBurner call</strong>', az_h($status !== '' ? $status : 'Call completed')];
  $parts[] = az_h(az_format_duration((int)($c['duration'] ?? 0)));
  $html = '<p>' . implode(' &middot; ', $parts);

  $when = az_format_call_time((string)($c['start_time'] ?? ''));
  if ($when !== '') $html .= '<br/>' . az_h($when);

  $rec = trim((string)($c['recording_url'] ?? ''));
  if ($rec !== '' && strpos($rec, 'http://') === 0) $rec = 'https://' . substr($rec, 7);
  if ($rec !== '' && strpos($rec, 'https://') === 0 && filter_var($rec, FILTER_VALIDATE_URL)) {
    $html .= '<br/><a href="' . az_h($rec) . '" target="_blank" rel="noopener">Listen to recording</a>';
  }

  $notes = array_values(array_filter(array_map('trim', (array)($c['notes'] ?? [])), 'strlen'));
  if ($notes) {
    $html .= '<br/><em>Notes:</em> ' . implode('<br/>', array_map('az_h', $notes));
  }
  return $html . '</p>';
}

/**
 * The HTML block a transcript adds, right under its call's block. Returns null
 * when there's nothing to add. The transcript is capped at 20 KB (mb_strcut never
 * splits a UTF-8 sequence, so json_encode can't fail on the result).
 *
 * @param array<int,array<string,mixed>> $segments
 */
function az_build_transcript_block(string $summary, array $segments): ?string {
  list($s, $t) = az_build_transcript_parts($summary, $segments);
  return ($s === '' && $t === '') ? null : $s . $t;
}

/**
 * The two halves of a transcript block: [summaryHtml, transcriptHtml], each ''
 * when absent. Kept apart in the task doc so a re-delivery that carries only
 * one half (PB re-sends a transcript once its AI summary arrives, usually
 * without segments) keeps the other half from the earlier delivery.
 *
 * @param array<int,array<string,mixed>> $segments
 */
function az_build_transcript_parts(string $summary, array $segments): array {
  $summary = trim($summary);
  $lines = [];
  foreach ($segments as $seg) {
    if (!is_array($seg)) continue;
    $text = trim((string)($seg['text'] ?? ''));
    if ($text === '') continue;
    $speaker = ((string)($seg['speaker'] ?? '') === 'member') ? 'Agent' : 'Contact';
    $lines[] = $speaker . ': ' . $text;
  }
  $summaryHtml = $summary === '' ? ''
    : '<p><strong>AI summary</strong><br/>' . az_lines_to_html($summary) . '</p>';
  $transcriptHtml = '';
  if ($lines) {
    $text = implode("\n", $lines);
    $cut  = strlen($text) > 20000;
    if ($cut) $text = mb_strcut($text, 0, 20000);
    $transcriptHtml = '<p><strong>Transcript</strong><br/>' . az_lines_to_html($text)
           . ($cut ? '<br/>… (transcript truncated)' : '') . '</p>';
  }
  return [$summaryHtml, $transcriptHtml];
}

// ---------------------------------------------------------------------------
// Task doc — our own copy of everything we've written to one task (pure +
// storage). Lives in the transcript store (0600, outside the webroot), so the
// same 7-day sweep that covers transcript targets covers these.
//   { lead_id, task_id, task_source: existing|created, original_html,
//     blocks: [ {key, html, summary?, transcript_html?}, ... ] }
// ---------------------------------------------------------------------------

/** The comments HTML to PUT: AgencyZoom's original text, then our blocks in order. */
function az_render_task_comments(array $doc): string {
  $html = (string)($doc['original_html'] ?? '');
  foreach (($doc['blocks'] ?? []) as $b) {
    if (is_array($b)) $html .= (string)($b['html'] ?? '');
  }
  return $html;
}

/**
 * Insert or replace the block with $key. A new block goes right after
 * $afterKey's block when that exists (a transcript sits under its call), else at
 * the end.
 */
function az_doc_upsert_block(array $doc, array $block, ?string $afterKey = null): array {
  $blocks = is_array($doc['blocks'] ?? null) ? array_values($doc['blocks']) : [];
  foreach ($blocks as $i => $b) {
    if (is_array($b) && ($b['key'] ?? null) === $block['key']) {
      $blocks[$i] = $block;
      $doc['blocks'] = $blocks;
      return $doc;
    }
  }
  $at = count($blocks);
  if ($afterKey !== null) {
    foreach ($blocks as $i => $b) {
      if (is_array($b) && ($b['key'] ?? null) === $afterKey) { $at = $i + 1; break; }
    }
  }
  array_splice($blocks, $at, 0, [$block]);
  $doc['blocks'] = $blocks;
  return $doc;
}

function az_doc_find_block(array $doc, string $key): ?array {
  foreach (($doc['blocks'] ?? []) as $b) {
    if (is_array($b) && ($b['key'] ?? null) === $key) return $b;
  }
  return null;
}

/**
 * One task doc per (dial session, lead): the "one closed task per lead per
 * session" rule. Bound to the session token's hash like transcript targets, so
 * another session can never address it.
 */
function az_task_doc_key(string $sessionToken, string $leadId): string {
  return 'az' . substr(hash('sha256', 'agencyzoom|' . hash('sha256', $sessionToken) . '|' . $leadId), 0, 40);
}

function az_task_doc_path(string $key): ?string {
  if (!preg_match('/^az[a-f0-9]{40}$/', $key)) return null;
  return safe_file_path(transcripts_dir(), $key . '.json');
}

function az_task_doc_load(string $key): ?array {
  $path = az_task_doc_path($key);
  if ($path === null || !is_file($path)) return null;
  $doc = json_decode((string)@file_get_contents($path), true);
  return is_array($doc) ? $doc : null;
}

function az_task_doc_save(string $key, array $doc): bool {
  $path = az_task_doc_path($key);
  if ($path === null) return false;
  $doc['updated_at'] = time();
  try {
    atomic_write_json($path, $doc);
    return true;
  } catch (\Throwable $e) {
    _pb_write_api_log('agencyzoom_task_doc.save_failed', ['message' => $e->getMessage()]);
    return false;
  }
}

/**
 * Run $fn holding the exclusive lock for one (AgencyZoom connection, lead).
 * Scoped to the LEAD, not the session, so every write that can pick, close or
 * re-render a task on this lead is serialized: a call on the lead's second
 * number, its transcript, a retry, and even a second dial session holding the
 * same lead. The lock file is lock_azl<hash>.json so the transcript store's
 * 7-day sweep removes it too.
 */
function az_with_lead_lock(string $client_id, string $leadId, callable $fn) {
  // Current id, so an old-id retry and a new-id call on one lead still serialize.
  $name = 'lock_azl' . substr(hash('sha256', 'agencyzoom|' . client_id_current($client_id) . '|' . $leadId), 0, 40) . '.json';
  $path = safe_file_path(transcripts_dir(), $name);
  $fh = $path === null ? false : @fopen($path, 'c');
  if ($fh === false) return $fn();
  try {
    flock($fh, LOCK_EX);
    // Fresh mtime on every use, so the transcript store's 7-day sweep (which
    // deletes by mtime) can never unlink a lock that's in use.
    @touch($path);
    return $fn();
  } finally {
    flock($fh, LOCK_UN);
    fclose($fh);
  }
}

/**
 * Comparable form of task comments: AgencyZoom's GET tasks/{id} returns them
 * with tags stripped and entities like &middot; left as-is, and it is
 * inconsistent about whitespace (<br/> becomes a space, but adjacent <p>s are
 * glued together: "5:20 PMPhoneBurner call", verified live 2026-12-04). So both
 * sides are reduced to entity-decoded text with ALL whitespace removed.
 */
function az_comparable_text(string $html): string {
  $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  return (string)preg_replace('/\s+/u', '', $text);
}

/**
 * Did someone change this task's comments in AgencyZoom since our last write?
 * (e.g. the rep typed follow-up notes on the task after the call.) Re-rendering
 * over it would erase their text, so callers fall back to a lead note instead.
 * Returns null when it can't tell (read failed); az_write_task then fails the
 * write so it's retried, rather than risk overwriting.
 */
function az_task_changed_since(string $jwt, int $taskId, string $lastRenderedHtml): ?bool {
  list($code, $json, $raw, $info) = az_http('GET', 'tasks/' . $taskId, null, $jwt);
  if ($code !== 200 || !is_array($json) || !array_key_exists('comments', $json)) {
    az_log_failure('agencyzoom_task_read.error', $info, $json, ['task_id' => $taskId]);
    return null;
  }
  return az_comparable_text((string)$json['comments']) !== az_comparable_text($lastRenderedHtml);
}

/** POST a note on the lead (fallback when a task's comments were edited by hand). */
function az_post_lead_note(string $jwt, string $leadId, string $html, array $logCtx = []): bool {
  list($code, $json, $raw, $info) = az_http('POST', 'leads/' . $leadId . '/notes', ['note' => $html], $jwt);
  $ok = $code >= 200 && $code < 300 && is_array($json) && !empty($json['result']);
  if (!$ok) az_log_failure('agencyzoom_lead_note.error', $info, $json, $logCtx);
  return $ok;
}

/**
 * Write our blocks onto the task: re-render and PUT, unless the comments were
 * edited in AgencyZoom since our last write, in which case post $newHtml as a
 * lead note and stop re-rendering this task for good (doc 'diverged'). Mutates
 * $doc (last_render / diverged). Returns true when the content landed somewhere.
 */
function az_write_task(string $jwt, array &$doc, string $newHtml, array $logCtx = []): bool {
  $taskId = (int)$doc['task_id'];
  // last_render is what AgencyZoom should hold right now: our last write, or
  // for a picked task the original comments we read when we checkpointed it.
  if (empty($doc['diverged']) && array_key_exists('last_render', $doc)) {
    $changed = az_task_changed_since($jwt, $taskId, (string)$doc['last_render']);
    if ($changed === null) return false; // can't tell → retry later, never overwrite blind
    if ($changed) {
      $doc['diverged'] = true;
      _pb_write_api_log('agencyzoom_task.edited_in_agencyzoom', $logCtx + ['task_id' => $taskId]);
    }
  }
  if (!empty($doc['diverged'])) {
    return az_post_lead_note($jwt, (string)$doc['lead_id'], $newHtml, $logCtx);
  }
  $render = az_render_task_comments($doc);
  if (!az_put_task_comments($jwt, $taskId, $render, $logCtx)) return false;
  $doc['last_render'] = $render;
  return true;
}

/** PUT the rendered comments onto the task. Returns true on 2xx. */
function az_put_task_comments(string $jwt, int $taskId, string $html, array $logCtx = []): bool {
  list($code, $json, $raw, $info) = az_http('PUT', 'tasks/' . $taskId, ['comments' => $html], $jwt);
  $ok = $code >= 200 && $code < 300 && is_array($json) && !empty($json['result']);
  if (!$ok) az_log_failure('agencyzoom_task_update.error', $info, $json, $logCtx + ['task_id' => $taskId]);
  return $ok;
}

// ---------------------------------------------------------------------------
// Launch: enrich scanned leads from the API (both phones + address)
// ---------------------------------------------------------------------------

// POST leads/list caps pageSize at 100 (verified live 2026-12-05; the spec's
// 200 is for tasks/list). customerPhoneList matches phones in any format.
const AZ_LEADS_PAGE_SIZE   = 100;
const AZ_PHONES_PER_SEARCH = 50;
const AZ_MAX_SEARCH_PAGES  = 5;

/**
 * Fetch the selected leads in bulk: one leads/list search per 50 phones (the
 * phones the page already showed), paging until every wanted id is found.
 * A phone can match several leads (shared household numbers), so results are
 * filtered to $wantIds. Returns [leadId => lead row]; never throws, and a
 * failed search just leaves those leads to the caller's scanned fallback.
 * 120 calls/min limit: a 50-lead launch is 1-2 calls instead of 50.
 *
 * @param string[] $phones  as scanned (any format)
 * @param string[] $wantIds numeric lead ids
 */
function az_fetch_leads_by_phones(string $jwt, array $phones, array $wantIds, array &$diag = []): array {
  $want  = array_fill_keys(array_map('strval', $wantIds), true);
  $found = [];
  $diag['az_calls'] = 0;
  $phones = array_values(array_unique(array_filter(array_map('trim', $phones), 'strlen')));
  foreach (array_chunk($phones, AZ_PHONES_PER_SEARCH) as $chunk) {
    for ($page = 0; $page < AZ_MAX_SEARCH_PAGES; $page++) {
      list($code, $json, $raw, $info) = az_http('POST', 'leads/list', [
        'pageSize' => AZ_LEADS_PAGE_SIZE, 'page' => $page, 'customerPhoneList' => $chunk,
      ], $jwt);
      $diag['az_calls']++;
      if ($code !== 200 || !is_array($json) || !is_array($json['leads'] ?? null)) {
        az_log_failure('agencyzoom_selection.leads_search_error', $info, $json, ['page' => $page]);
        break;
      }
      foreach ($json['leads'] as $lead) {
        $id = is_array($lead) ? (string)($lead['id'] ?? '') : '';
        if ($id !== '' && isset($want[$id])) $found[$id] = $lead;
      }
      $total = (int)($json['totalCount'] ?? 0);
      if (count($found) >= count($want) || ($page + 1) * AZ_LEADS_PAGE_SIZE >= $total) break;
    }
    if (count($found) >= count($want)) break;
  }
  return $found;
}

/**
 * Build one PhoneBurner contact from an AgencyZoom lead row (may be null if
 * the search didn't return it) and the scanned row as fallback. Pure.
 * Returns ['pb' => contact, 'map' => contacts_map entry, 'address' => the
 * lead's address in pb_address_fields() shape] or null when there's no phone.
 * The launch file merges the address itself (the convention every L3 launch
 * follows; tests/ProviderAddressTest guards it).
 * external_id = lead id: agencyzoom_resolve_called_lead() matches call_done on
 * contact.external_id (call_done carries no external_crm_data).
 */
function az_build_pb_contact(string $leadId, ?array $lead, array $scanned): ?array {
  $primary = trim((string)($lead['phone'] ?? '')) ?: trim((string)($scanned['phone'] ?? ''));
  if ($primary === '') return null;

  $first = trim((string)($lead['firstname'] ?? ''));
  $last  = trim((string)($lead['lastname'] ?? ''));
  if ($first === '' && $last === '') {
    $parts = preg_split('/\s+/', trim((string)($scanned['name'] ?? '')), 2);
    $first = $parts[0] ?? '';
    $last  = $parts[1] ?? '';
  }
  $email = trim((string)($lead['email'] ?? '')) ?: trim((string)($scanned['email'] ?? ''));

  $pb = [
    'first_name'        => $first,
    'last_name'         => $last,
    'phone'             => $primary,
    'email'             => $email !== '' ? $email : null,
    'external_id'       => $leadId,
    'external_crm_data' => [['crm_id' => $leadId, 'crm_name' => 'agencyzoom']],
  ];

  // Secondary phone → PB additional_phone (objects; PB drops bare strings).
  // Compare as 10-digit US numbers so "+1 202…" and "(202)…" count as one.
  $digits = function ($p) {
    $d = preg_replace('/\D/', '', (string)$p);
    return (strlen($d) === 11 && $d[0] === '1') ? substr($d, 1) : $d;
  };
  $secondary = trim((string)($lead['secondaryPhone'] ?? ''));
  if ($secondary !== '' && $digits($secondary) !== $digits($primary)) {
    $pb['additional_phone'] = [['number' => $secondary, 'phone_type' => '1', 'phone_label' => 'Secondary']];
  }

  // Address: only keys the lead row actually has (pb_address_fields presence
  // rule). No lead row → no address, so PB data is never wiped.
  $addr = [];
  if (is_array($lead)) {
    foreach (['streetAddress' => 'address1', 'city' => 'city', 'state' => 'state', 'zip' => 'zip', 'country' => 'country'] as $from => $to) {
      if (array_key_exists($from, $lead)) $addr[$to] = $lead[$from];
    }
  }

  $name = trim($first . ' ' . $last);
  $map = [
    'name'           => $name,
    'first_name'     => $first,
    'last_name'      => $last,
    'phone'          => $primary,
    'email'          => $email,
    'source_url'     => $scanned['source_url'] ?? null,
    'source_label'   => $scanned['source_label'] ?? null,
    'crm_name'       => 'agencyzoom',
    'crm_identifier' => $leadId,
    'record_url'     => 'https://app.agencyzoom.com/lead/index?id=' . $leadId,
  ];
  return ['pb' => $pb, 'map' => $map, 'address' => $addr];
}
