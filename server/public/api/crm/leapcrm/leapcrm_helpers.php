<?php
// server/public/api/crm/leapcrm/leapcrm_helpers.php
//
// Shared Leap CRM API helpers (GH #292). Used by:
//   - save_credentials.php  (validate + store the pasted API key)
//
// Leap API base: https://api.jobprogress.com/api/v3/ (Leap was JobProgress;
// the API and web app still live on jobprogress.com).
// Auth: long-lived bearer token an admin generates in Leap under
//       Settings > Developer, sent as `Authorization: Bearer <token>`.
// Docs: https://docs.api.jobprogress.com/
// Limits: 60 requests/minute by default (plan-dependent, 429 beyond),
//         max 100 items per page.
// Errors: {"message":"Unauthenticated."} on a bad token (401), otherwise
//         {"error":{"status_code":N,"message":"..."}}. describe_api_failure()
//         reads both shapes.
//
// NOTE: loaded by bootstrap-context endpoints (api_log / api_error available).
// A future call logger must not use the *_or_fail helpers here: api_error()
// would exit non-200 and make PhoneBurner retry the webhook (see
// forth_helpers.php for the same rule).

if (!defined('LEAPCRM_API_BASE')) {
  define('LEAPCRM_API_BASE', 'https://api.jobprogress.com/api/v3/');
}

/**
 * GET request to the Leap API with bearer auth.
 * Returns [$httpCode, $jsonArray, $rawBody, $info] where $info is
 * describe_api_failure-ready (http_code, raw_body, curl_error), matching
 * forth_api_get_json's tuple.
 */
function leapcrm_api_get_json(string $apiKey, string $path, int $timeout = 20): array {
  $ch = curl_init(LEAPCRM_API_BASE . ltrim($path, '/'));
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
      'Authorization: Bearer ' . $apiKey,
      'Accept: application/json',
    ],
    CURLOPT_TIMEOUT => $timeout,
  ]);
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
 * True when a pasted key has the shape of a Leap token: non-empty, no
 * whitespace or control characters (it goes into an HTTP header), and only
 * the characters a bearer token / JWT uses.
 */
function leapcrm_api_key_shape_ok(string $apiKey): bool {
  return $apiKey !== '' && strlen($apiKey) <= 4096
    && (bool)preg_match('#^[A-Za-z0-9._~+/=-]+$#', $apiKey);
}

/**
 * Decide what a key-check response means. The check calls
 * GET /workflow/stages?limit=1 — every key that can launch a session must be
 * able to read stages, so a 2xx with a `data` list proves the key works.
 *
 * Returns null when the key is good, otherwise the error to show the user:
 *   ['http' => int, 'code' => string, 'message' => string, 'transient' => bool]
 */
function leapcrm_key_check_outcome(int $httpCode, $json): ?array {
  if ($httpCode >= 200 && $httpCode < 300) {
    if (is_array($json) && isset($json['data']) && is_array($json['data'])) {
      return null;
    }
    // Leap answered "OK" with a body we don't recognize: don't save a key we
    // can't confirm, and don't tell the user to retry something that won't
    // change. Distinct code so it's findable in the logs.
    return [
      'http' => 502, 'code' => 'unexpected_response', 'transient' => false,
      'message' => 'Leap accepted the key but answered in a way we don\'t recognize. Please contact PhoneBurner support.',
    ];
  }
  if ($httpCode === 401) {
    return [
      'http' => 401, 'code' => 'unauthorized', 'transient' => false,
      'message' => 'Leap rejected this API key. Generate a new one in Leap under Settings > Developer (admin users only) and paste it again.',
    ];
  }
  if ($httpCode === 403) {
    return [
      'http' => 403, 'code' => 'forbidden', 'transient' => false,
      'message' => 'Leap accepted this key but won\'t let it read your pipeline stages. Generate the key from a Leap admin account and paste it again.',
    ];
  }
  if ($httpCode === 429) {
    return [
      'http' => 429, 'code' => 'rate_limited', 'transient' => true,
      'message' => 'Leap is rate-limiting requests right now. Wait a minute and try again.',
    ];
  }
  // 0 (couldn't connect / timeout), 5xx, anything else.
  return [
    'http' => 502, 'code' => 'upstream_error', 'transient' => true,
    'message' => 'Could not reach Leap to verify the key. Please try again in a minute.',
  ];
}

/**
 * Check a pasted API key against Leap. On failure: logs Leap's own error text
 * and api_error()s with a message the popup can show. Bootstrap context only.
 */
function leapcrm_validate_key_or_fail(string $client_id, string $apiKey): void {
  $t0 = microtime(true);
  [$code, $json, , $info] = leapcrm_api_get_json($apiKey, 'workflow/stages?limit=1');
  $ms = (int) round((microtime(true) - $t0) * 1000);

  $outcome = leapcrm_key_check_outcome($code, $json);

  if ($outcome !== null) {
    $fail = describe_api_failure($info, $json);
    api_log('leapcrm_validate_key.error', [
      'client_id_hash' => substr(hash('sha256', $client_id), 0, 12),
      'outcome'        => $outcome['code'],
      'status'         => $fail['status'],
      'ms'             => $ms,
      'provider_msg'   => $fail['message'],
      'response'       => $fail['response'],
      'body_snippet'   => $fail['body_snippet'],
      'curl_error'     => $fail['curl_error'],
    ]);
    api_error($outcome['message'], $outcome['code'], $outcome['http'], ['provider_msg' => $fail['message']]);
  }

  api_log('leapcrm_validate_key.ok', [
    'client_id_hash' => substr(hash('sha256', $client_id), 0, 12),
    'ms'             => $ms,
  ]);
}

// =============================================================================
// Launch from a stage (GH #292 PR 2)
// =============================================================================

if (!defined('LEAPCRM_APP_BASE')) {
  define('LEAPCRM_APP_BASE', 'https://app.jobprogress.com/');
}
// PhoneBurner's per-session cap (parity with every other provider).
if (!defined('LEAPCRM_SESSION_CAP')) define('LEAPCRM_SESSION_CAP', 500);
// "How many leads" choices offered on the launch screen. Sent to the popup by
// leapcrm_options.php, so changing them is a server deploy, not a release.
if (!defined('LEAPCRM_LEAD_LIMITS')) define('LEAPCRM_LEAD_LIMITS', [25, 50, 100, 250, 500]);
if (!defined('LEAPCRM_DEFAULT_LEAD_LIMIT')) define('LEAPCRM_DEFAULT_LEAD_LIMIT', 100);
// Pages of 100 customers read when launching "only leads with flag X".
if (!defined('LEAPCRM_FLAG_MAX_PAGES')) define('LEAPCRM_FLAG_MAX_PAGES', 10);
// Pages of 100 jobs we're willing to read per launch. 20 pages = 2,000 jobs.
if (!defined('LEAPCRM_MAX_PAGES')) define('LEAPCRM_MAX_PAGES', 20);
// Stop reading jobs after this long and dial what we have (newest first), so
// a slow Leap can't hold the request (and an Apache worker) indefinitely.
if (!defined('LEAPCRM_SCAN_BUDGET_S')) define('LEAPCRM_SCAN_BUDGET_S', 40);
// Extra time for the flag path's active-job check (one request per 100 jobs) after the scan.
if (!defined('LEAPCRM_ACTIVE_CHECK_EXTRA_S')) define('LEAPCRM_ACTIVE_CHECK_EXTRA_S', 15);
// Pages of 100 read for stages / flags. Real accounts have far fewer than 100
// of either; this only guards against an unexpectedly long list.
if (!defined('LEAPCRM_MAX_LIST_PAGES')) define('LEAPCRM_MAX_LIST_PAGES', 5);
// Longest cooldown we accept (a year), so a crafted setting can't overflow.
if (!defined('LEAPCRM_MAX_COOLDOWN_S')) define('LEAPCRM_MAX_COOLDOWN_S', 365 * 86400);

/**
 * GET with one short retry after a 429 (Leap's default limit is 60/minute).
 * Honors Retry-After only when it's short; otherwise returns the 429 so the
 * caller can stop early instead of sleeping through a per-minute window.
 */
function leapcrm_api_get_json_retry(string $apiKey, string $path, int $timeout = 20): array {
  $res = leapcrm_api_get_json($apiKey, $path, $timeout);
  if ($res[0] === 429) {
    sleep(2);
    $res = leapcrm_api_get_json($apiKey, $path, $timeout);
  }
  return $res;
}

/**
 * GET every page of a list endpoint (stages, flags) up to $maxPages.
 * Returns [$httpCode, $allItems|null, $lastJson, $lastInfo]: on any page
 * failing, the failing page's code/json/info and null items, so callers
 * treat a partial list as a failure (a missing flag must never pass silently).
 */
function leapcrm_api_get_all(string $apiKey, string $path, int $maxPages = LEAPCRM_MAX_LIST_PAGES): array {
  $items = [];
  $sep = strpos($path, '?') === false ? '?' : '&';
  for ($page = 1; $page <= $maxPages; $page++) {
    [$code, $json, , $info] = leapcrm_api_get_json_retry($apiKey, $path . $sep . 'limit=100&page=' . $page);
    if ($code < 200 || $code >= 300 || !is_array($json['data'] ?? null)) {
      return [$code, null, $json, $info];
    }
    array_push($items, ...$json['data']);
    $last = (int)($json['meta']['pagination']['total_pages'] ?? 1);
    if ($page >= $last || !$json['data']) {
      return [$code, $items, $json, $info];
    }
  }
  // More pages than we're willing to read: refuse rather than use a partial list.
  return [0, null, ['message' => 'list longer than ' . ($maxPages * 100) . ' items'], ['http_code' => 0, 'raw_body' => '']];
}

/**
 * The Leap web app address the rep launched from, so follow-me stays on the
 * site they're signed into. Leap serves the same app at app.jobprogress.com/
 * and (www.)jobprogress.com/app/, with separate logins (pilot, 2026-12-08:
 * follow-me sent a jobprogress.com/app user to app.jobprogress.com, which
 * asked her to sign in again). Only *.jobprogress.com is accepted, since the
 * browser navigates to it; anything else falls back to app.jobprogress.com.
 */
function leapcrm_app_base(string $launchUrl): string {
  $p = parse_url($launchUrl);
  $host = strtolower((string)($p['host'] ?? ''));
  if (($p['scheme'] ?? '') !== 'https' || !preg_match('/(^|\.)jobprogress\.com$/', $host)) {
    return LEAPCRM_APP_BASE;
  }
  $path = (string)($p['path'] ?? '/');
  $prefix = preg_match('#^/app(/|$)#', $path) ? '/app/' : '/';
  return 'https://' . $host . $prefix;
}

/**
 * The job's page in the Leap web app (hash-routed). Follow-me navigates here.
 */
function leapcrm_record_url($customerId, $jobId, string $base = LEAPCRM_APP_BASE): string {
  return $base . '#/customer-jobs/' . rawurlencode((string)$customerId)
    . '/job/' . rawurlencode((string)$jobId) . '/overview';
}

/**
 * Which of these job ids Leap still lists as active. The customer search the
 * flag filter uses returns LOST jobs too, looking exactly like active ones
 * (no lost marker; verified 2026-12-11), while GET /jobs leaves lost jobs out
 * by default. So ask /jobs?job_ids[]=... (100 per request), in the order
 * given (pass newest first, so a cut-off keeps the newest leads).
 * $get(path): [code, json, raw, info]. $deadline (microtime): no new request
 * starts after it, except the first.
 * Returns ['active' => set, 'checked' => set, 'stopped' => null|'time_budget'|'leap_error',
 * 'fail' => [code, json, info] when a request failed]. Jobs not in 'checked'
 * are unknown: the caller must not dial them or count them as lost.
 */
function leapcrm_active_job_ids(callable $get, array $jobIds, ?float $deadline = null): array {
  $ids = [];
  foreach ($jobIds as $id) if ((string)$id !== '') $ids[(string)$id] = true;
  $out = ['active' => [], 'checked' => [], 'stopped' => null, 'fail' => null];
  foreach (array_chunk(array_keys($ids), 100) as $n => $chunk) {
    if ($n > 0 && $deadline !== null && microtime(true) > $deadline) { $out['stopped'] = 'time_budget'; break; }
    $q = implode('&', array_map(fn($i) => 'job_ids[]=' . rawurlencode((string)$i), $chunk));
    $res = $get('jobs?' . $q . '&limit=100');
    $code = (int)($res[0] ?? 0);
    $json = $res[1] ?? null;
    if ($code < 200 || $code >= 300 || !is_array($json['data'] ?? null)) {
      $out['stopped'] = 'leap_error';
      $out['fail'] = [$code, $json, is_array($res[3] ?? null) ? $res[3] : []];
      break;
    }
    foreach ($json['data'] as $j) if (is_array($j) && !empty($j['id'])) $out['active'][(string)$j['id']] = true;
    foreach ($chunk as $i) $out['checked'][(string)$i] = true;
  }
  return $out;
}

/** Job ids in $stageCodes from a customer-search row's jobs include. */
function leapcrm_customer_stage_job_ids($customer, array $stageCodes): array {
  $jobs = is_array($customer) ? ($customer['jobs'] ?? null) : null;
  $jobs = is_array($jobs) && isset($jobs['data']) ? $jobs['data'] : $jobs;
  $ids = [];
  foreach (is_array($jobs) ? $jobs : [] as $j) {
    if (is_array($j) && !empty($j['id']) && in_array((string)($j['current_stage']['code'] ?? ''), $stageCodes, true)) $ids[] = (string)$j['id'];
  }
  return $ids;
}

/** A "how many leads" value, limited to the offered choices. */
function leapcrm_lead_limit($value): int {
  $v = is_numeric($value) ? (int)$value : 0;
  return in_array($v, LEAPCRM_LEAD_LIMITS, true) ? $v : LEAPCRM_DEFAULT_LEAD_LIMIT;
}

/**
 * One customer from GET /customers?stages[]&flag_ids[]&includes[]=jobs,phones,
 * flags,address → a row shaped like a GET /jobs row (what leapcrm_select_jobs
 * reads), for the customer's newest job in one of $stageCodes. Null if none.
 * The job's own address isn't in this include, so the customer's is used.
 * With $activeIds, lost jobs are skipped BEFORE picking the newest, so a
 * customer whose newest job is lost still gets their newest active one.
 */
function leapcrm_customer_job_row($customer, array $stageCodes, ?array $activeIds = null): ?array {
  if (!is_array($customer) || empty($customer['id'])) return null;
  $jobs = $customer['jobs'] ?? null;
  $jobs = is_array($jobs) && isset($jobs['data']) ? $jobs['data'] : $jobs;
  if (!is_array($jobs)) return null;
  $best = null;
  foreach ($jobs as $j) {
    if (!is_array($j) || empty($j['id'])) continue;
    $code = (string)($j['current_stage']['code'] ?? '');
    if (!in_array($code, $stageCodes, true)) continue;
    // Only jobs Leap still lists as active (see leapcrm_active_job_ids).
    if ($activeIds !== null && !isset($activeIds[(string)$j['id']])) continue;
    if ($best === null || strcmp((string)($j['created_at'] ?? ''), (string)($best['created_at'] ?? '')) > 0) $best = $j;
  }
  if ($best === null) return null;
  $row = $best;
  $row['customer_id'] = $customer['id'];
  $row['address'] = is_array($customer['address'] ?? null) ? $customer['address'] : null;
  $c = $customer;
  unset($c['jobs'], $c['address']);
  $row['customer'] = $c;
  return $row;
}

/** Cooldown setting → seconds, capped at a year. Unknown units count as hours. */
function leapcrm_cooldown_seconds($value, $unit): int {
  $value = is_numeric($value) ? (float)$value : 0.0;
  $mult = ['minutes' => 60, 'hours' => 3600, 'days' => 86400][(string)$unit] ?? 3600;
  $secs = max(0.0, $value) * $mult;
  return (int)min($secs, (float)LEAPCRM_MAX_COOLDOWN_S);
}

/**
 * Stage items (from leapcrm_api_get_all on /workflow/stages) → what the
 * settings screen and the launch need, sorted by workflow then position. Both
 * endpoints use this, so the default stage is the same in both.
 */
function leapcrm_stage_options(array $items): array {
  $out = [];
  foreach ($items as $s) {
    if (!is_array($s) || !is_scalar($s['code'] ?? null) || (string)$s['code'] === '') continue;
    $out[] = [
      'code'        => (string)$s['code'],
      'name'        => (string)($s['name'] ?? ''),
      'workflow_id' => isset($s['workflow_id']) ? (int)$s['workflow_id'] : 0,
      'position'    => (int)($s['position'] ?? 0),
      'jobs_count'  => isset($s['jobs_count']) ? (int)$s['jobs_count'] : null,
    ];
  }
  usort($out, fn($a, $b) => [$a['workflow_id'], $a['position']] <=> [$b['workflow_id'], $b['position']]);
  return $out;
}

/** Customer-flag items (from /flags?flag_for=customer) → [{id, title}]. */
function leapcrm_flag_options(array $items): array {
  $out = [];
  foreach ($items as $f) {
    if (!is_array($f) || empty($f['id'])) continue;
    if (($f['for'] ?? 'customer') !== 'customer') continue;
    $out[] = ['id' => (int)$f['id'], 'title' => (string)($f['title'] ?? '')];
  }
  return $out;
}

/** Company-user items (from /company/users) → [{id, name}] for the task-assignee picker. Active users only. */
function leapcrm_user_options(array $items): array {
  $out = [];
  foreach ($items as $u) {
    if (!is_array($u) || empty($u['id']) || (isset($u['active']) && !$u['active'])) continue;
    $out[] = ['id' => (int)$u['id'], 'name' => trim(((string)($u['first_name'] ?? '')) . ' ' . ((string)($u['last_name'] ?? '')))];
  }
  return $out;
}

/** Scalar members of a saved list, as strings (drops nested arrays/objects). */
function leapcrm_scalar_list($v): array {
  if (!is_array($v)) return [];
  return array_values(array_map('strval', array_filter($v, 'is_scalar')));
}

/**
 * Saved preferences (user_settings crm_preferences.leapcrm) → the settings we
 * launch with, checked against the account's real stages and flags.
 *
 * Defaults apply ONLY when nothing was ever chosen:
 *   stage_codes       → the stage named "Lead", else the first stage
 *   exclude_flag_ids  → the customer flag named "DNC" (saving [] means
 *                       "exclude nothing")
 *   cooldown          → 0 (off), unit hours
 *   max_attempts      → 0 (off)
 *
 * A stage or excluded flag that was chosen but no longer exists is NOT
 * silently dropped or replaced: it's reported in 'missing_stage_codes' /
 * 'missing_flag_ids' so the launch can refuse (dialing a different list, or
 * no longer excluding DNC, must never happen quietly). Excluded flag ids are
 * kept even when missing: excluding a flag nobody has is harmless.
 */
function leapcrm_prefs_normalize($saved, array $stages, array $flags): array {
  $saved = is_array($saved) ? $saved : [];

  $stageCodes   = array_column($stages, 'code');
  $chosenStages = array_values(array_unique(leapcrm_scalar_list($saved['stage_codes'] ?? null)));
  $codes        = array_values(array_intersect($chosenStages, $stageCodes));
  $missingStages = array_values(array_diff($chosenStages, $stageCodes));
  if (!$chosenStages && $stages) {
    $lead = null;
    foreach ($stages as $s) {
      if (strcasecmp(trim($s['name']), 'Lead') === 0) { $lead = $s['code']; break; }
    }
    $codes = [$lead ?? $stages[0]['code']];
  }

  $flagIds = array_column($flags, 'id');
  if (array_key_exists('exclude_flag_ids', $saved) && is_array($saved['exclude_flag_ids'])) {
    $exclude = array_values(array_unique(array_filter(array_map('intval', leapcrm_scalar_list($saved['exclude_flag_ids'])), fn($i) => $i > 0)));
  } else {
    $exclude = [];
    foreach ($flags as $f) {
      if (strcasecmp(trim($f['title']), 'DNC') === 0) $exclude[] = $f['id'];
    }
  }
  $missingFlags = array_values(array_diff($exclude, $flagIds));

  if (array_key_exists('dnc_flag_id', $saved) && is_numeric($saved['dnc_flag_id'])) {
    $dncFlagId = in_array((int)$saved['dnc_flag_id'], $flagIds, true) ? (int)$saved['dnc_flag_id'] : 0;
  } else {
    $dncFlagId = 0;
    foreach ($flags as $f) {
      if (strcasecmp(trim($f['title']), 'DNC') === 0) { $dncFlagId = $f['id']; break; }
    }
  }

  $unit = is_scalar($saved['cooldown_unit'] ?? null) ? (string)$saved['cooldown_unit'] : 'hours';
  if (!in_array($unit, ['minutes', 'hours', 'days'], true)) $unit = 'hours';
  $value = is_numeric($saved['cooldown_value'] ?? null) ? (int)min(max(0, (float)$saved['cooldown_value']), 525600) : 0;

  return [
    'stage_codes'         => $codes,
    'exclude_flag_ids'    => $exclude,
    'cooldown_value'      => $value,
    'cooldown_unit'       => $unit,
    'max_attempts'        => is_numeric($saved['max_attempts'] ?? null) ? (int)min(max(0, (float)$saved['max_attempts']), 1000) : 0,
    // Leap user who gets follow-up tasks (0 = the customer's rep; Leap rejects
    // that when the customer has no rep, so the settings screen asks for one).
    'task_user_id'        => is_numeric($saved['task_user_id'] ?? null) ? max(0, (int)$saved['task_user_id']) : 0,
    'lead_limit'          => leapcrm_lead_limit($saved['lead_limit'] ?? null),
    // Flag added in Leap on a "Do Not Call" result. Default (never saved):
    // the customer flag named "DNC". Saved 0 = don't add one.
    'dnc_flag_id'         => $dncFlagId,
    'missing_stage_codes' => $missingStages,
    'missing_flag_ids'    => $missingFlags,
  ];
}

/**
 * Leap phone label → PhoneBurner additional_phone type + label (the same
 * types forth_helpers.php sends: 1 Home, 2 Work, 3 Cell).
 * Leap labels: cell, home, phone, office, fax, other.
 */
function leapcrm_pb_phone_type(string $leapLabel): array {
  switch (strtolower(trim($leapLabel))) {
    case 'cell':   return ['3', 'Cell'];
    case 'office': return ['2', 'Work'];
    case 'home':   return ['1', 'Home'];
    case 'fax':    return ['1', 'Fax'];
    case 'other':  return ['1', 'Other'];
    default:       return ['1', 'Phone'];
  }
}

/**
 * One job from GET /jobs (with customer.flags, customer.phones, address
 * included) → the fields we dial and display. Null when the job has no id or
 * customer. Phones: digits only, deduped, cell numbers first (like Forth: the
 * first cell is the primary), otherwise Leap's order. Each phone is
 * ['number' => digits, 'phone_type' => PB type, 'phone_label' => PB label].
 * 'flags_known' is false when Leap didn't return the customer's flags list,
 * so callers can fail closed instead of treating it as "no flags".
 */
function leapcrm_job_contact($job): ?array {
  if (!is_array($job) || empty($job['id']) || !is_array($job['customer'] ?? null)) return null;
  $c = $job['customer'];

  $cells = [];
  $others = [];
  $seen = [];
  foreach (is_array($c['phones']['data'] ?? null) ? $c['phones']['data'] : [] as $p) {
    if (!is_array($p)) continue;
    $n = preg_replace('/\D+/', '', (string)($p['number'] ?? ''));
    if ($n === '' || isset($seen[$n])) continue;
    $seen[$n] = true;
    [$type, $label] = leapcrm_pb_phone_type((string)($p['label'] ?? ''));
    $entry = ['number' => $n, 'phone_type' => $type, 'phone_label' => $label];
    if ($type === '3') $cells[] = $entry; else $others[] = $entry;
  }
  $phones = array_merge($cells, $others);

  $flagsKnown = is_array($c['flags']['data'] ?? null);
  $flagIds = [];
  foreach ($flagsKnown ? $c['flags']['data'] : [] as $f) {
    if (is_array($f) && !empty($f['id'])) $flagIds[] = (int)$f['id'];
  }

  // Address: only keys Leap actually gave us a value for (null → omitted), so
  // pb_address_fields never clears a PB field Leap didn't speak for. Leap's
  // state/country are objects, null when unknown.
  $address = null;
  $a = is_array($job['address'] ?? null) ? $job['address'] : null;
  if ($a) {
    $address = array_filter([
      'address1' => $a['address'] ?? null,
      'address2' => $a['address_line_1'] ?? null,
      'city'     => $a['city'] ?? null,
      'state'    => is_array($a['state'] ?? null) ? ($a['state']['code'] ?? null) : null,
      'zip'      => $a['zip'] ?? null,
      'country'  => is_array($a['country'] ?? null) ? ($a['country']['code'] ?? null) : null,
    ], fn($v) => $v !== null);
  }

  return [
    'job_id'      => (string)$job['id'],
    'customer_id' => (string)($c['id'] ?? ($job['customer_id'] ?? '')),
    'job_number'  => (string)($job['number'] ?? ''),
    'first_name'  => trim((string)($c['first_name'] ?? '')),
    'last_name'   => trim((string)($c['last_name'] ?? '')),
    'email'       => trim((string)($c['email'] ?? '')),
    'phones'      => $phones,
    'flag_ids'    => $flagIds,
    'flags_known' => $flagsKnown,
    'address'     => $address,
  ];
}

/**
 * Decide which jobs from one page go into the session. Pure: no I/O.
 *
 * We call PEOPLE, so everything that protects a person is per customer:
 *   - the customer's newest job in the scan decides for that customer; their
 *     older jobs are never dialed in the same session, even if the newest one
 *     was skipped (cooldown, attempts, missing phone)
 *   - cooldown and attempts read the call history by customer id
 *
 * $filters: exclude_flag_ids (int[]), only_flag_id (int, 0 = any),
 *           cooldown_seconds (int, 0 = off), max_attempts (int, 0 = off)
 * $calls:   this user's call history, customer_id => ['last' => unix ts, 'n' => attempts]
 * $state:   carried across pages: ['selected' => contact[], 'customers' => [id => true],
 *           'jobs' => [id => true], 'counts' => [...]]
 * Jobs arrive newest first; stop at $cap.
 */
function leapcrm_select_jobs(array $jobs, array $filters, array $calls, int $now, array &$state, int $cap = LEAPCRM_SESSION_CAP): void {
  $state += ['selected' => [], 'customers' => [], 'jobs' => [], 'counts' => []];
  $state['counts'] += [
    'scanned' => 0, 'unreadable' => 0, 'repeated_job' => 0, 'duplicate_customer' => 0,
    'flags_unknown' => 0, 'excluded_flag' => 0, 'not_test_flag' => 0, 'no_phone' => 0,
    'called_recently' => 0, 'attempts_reached' => 0, 'marked_dnc' => 0,
  ];
  $exclude  = array_map('intval', $filters['exclude_flag_ids'] ?? []);
  $only     = (int)($filters['only_flag_id'] ?? 0);
  $cooldown = (int)($filters['cooldown_seconds'] ?? 0);
  $maxTries = (int)($filters['max_attempts'] ?? 0);

  foreach ($jobs as $job) {
    if (count($state['selected']) >= $cap) return;
    $contact = leapcrm_job_contact($job);
    if ($contact === null) { $state['counts']['unreadable']++; continue; }

    // Newest-first pages can shift while we read them (new leads push rows
    // down), so the same job can show up twice: count it once.
    if (isset($state['jobs'][$contact['job_id']])) { $state['counts']['repeated_job']++; continue; }
    $state['jobs'][$contact['job_id']] = true;
    $state['counts']['scanned']++;

    // One decision per customer: the first (newest) job we see claims the
    // customer, whether or not it ends up dialed.
    $cid = $contact['customer_id'] !== '' ? $contact['customer_id'] : 'job:' . $contact['job_id'];
    if (isset($state['customers'][$cid])) { $state['counts']['duplicate_customer']++; continue; }
    $state['customers'][$cid] = true;

    // Fail closed: if we're filtering on flags and Leap didn't tell us this
    // customer's flags, don't dial them.
    if (($exclude || $only > 0) && !$contact['flags_known']) { $state['counts']['flags_unknown']++; continue; }
    if (array_intersect($contact['flag_ids'], $exclude)) { $state['counts']['excluded_flag']++; continue; }
    if ($only > 0 && !in_array($only, $contact['flag_ids'], true)) { $state['counts']['not_test_flag']++; continue; }
    if (!$contact['phones']) { $state['counts']['no_phone']++; continue; }

    $hist = $calls[$contact['customer_id']] ?? null;
    // Legacy (pilot only): Do Not Call used to be remembered here instead of
    // as a Leap flag. Still honored until those entries age out; never written.
    if (is_array($hist) && !empty($hist['dnc'])) { $state['counts']['marked_dnc']++; continue; }
    if (is_array($hist) && $cooldown > 0 && ($now - (int)($hist['last'] ?? 0)) < $cooldown) {
      $state['counts']['called_recently']++; continue;
    }
    if (is_array($hist) && $maxTries > 0 && (int)($hist['n'] ?? 0) >= $maxTries) {
      $state['counts']['attempts_reached']++; continue;
    }

    $state['selected'][] = $contact;
  }
}

/**
 * Why a launch found nobody to dial, in words, from the selection counts.
 */
function leapcrm_empty_reason(array $counts): string {
  $labels = [
    'excluded_flag'    => 'have an excluded flag (like DNC)',
    'not_test_flag'    => "don't have the test flag",
    'no_phone'         => 'have no phone number',
    'called_recently'  => 'were called recently',
    'attempts_reached' => 'reached the attempts limit',
    'flags_unknown'    => "came back from Leap without their flags",
    'marked_dnc'       => 'were marked Do Not Call earlier',
    'lost_job'         => 'are lost jobs',
  ];
  $parts = [];
  foreach ($labels as $k => $label) {
    if (!empty($counts[$k])) $parts[] = $counts[$k] . ' ' . $label;
  }
  if (empty($counts['scanned'])) return 'That stage has no leads right now.';
  return 'No leads to dial in that stage right now. Of ' . $counts['scanned'] . ' leads read: ' . implode(', ', $parts) . '.';
}

// -----------------------------------------------------------------------------
// Per-user call history: customer_id => ['last' => unix ts, 'n' => attempts].
// Written by the call logger (PR 3), read at launch for the cooldown and the
// attempts cap. Per PB user, not per Leap company (Jeff, 2026-12-07: "we
// shouldn't be their CRM"). Holds Leap ids and timestamps only, no PII.
// -----------------------------------------------------------------------------

/** Whose history: the PB member when we know it, else this browser's client_id. */
function leapcrm_calls_owner($member_user_id, string $client_id): string {
  $m = preg_replace('/[^0-9A-Za-z_-]/', '', (string)$member_user_id);
  return $m !== '' ? 'm' . $m : 'c' . preg_replace('/[^0-9A-Za-z_-]/', '', $client_id);
}

function leapcrm_calls_path(string $owner): string {
  $safe = preg_replace('/[^0-9A-Za-z_-]/', '', $owner);
  if ($safe === '' || $safe === 'm' || $safe === 'c') {
    throw new InvalidArgumentException('leapcrm_calls_path: empty owner');
  }
  $dir = tokens_base_dir() . '/leapcrm_calls';
  ensure_dir_secure($dir);
  return $dir . '/' . $safe . '.json';
}

/**
 * Load a user's call history. Returns [] when there is none yet, and NULL when
 * the file exists but can't be read or parsed: callers must not treat a broken
 * history as "never called" (that would silently switch the cooldown off).
 */
/**
 * The Leap writes already recorded as done for one call id (see
 * leapcrm_calls_mark_done). Null when the history can't be read: the caller
 * then can't tell what was done, so it must avoid anything that would repeat.
 */
function leapcrm_calls_done_ops(string $owner, string $callId): ?array {
  if ($callId === '') return [];
  $path = leapcrm_calls_path($owner);
  if (!is_file($path)) return [];
  $raw = @file_get_contents($path);
  $data = $raw === false ? null : json_decode($raw, true);
  if (!is_array($data)) return null;
  $ops = is_array($data['calls'][$callId] ?? null) ? $data['calls'][$callId] : [];
  return array_values(array_filter($ops, 'is_string'));
}

function leapcrm_calls_load(string $owner): ?array {
  $path = leapcrm_calls_path($owner);
  if (!is_file($path)) return [];
  $raw = @file_get_contents($path);
  if ($raw === false) return null;
  $data = json_decode($raw, true);
  if (!is_array($data) || !is_array($data['customers'] ?? null)) return null;
  return $data['customers'];
}

/**
 * Record one call to a customer in this user's call history (the cooldown and
 * attempts cap read it at launch), counting each PhoneBurner call id once.
 *
 * Returns ['status' => ..., 'done' => string[]]:
 *   'recorded' — counted now; 'done' is []
 *   'repeat'   — this call id was already counted (webhook retry or replay):
 *                not counted again; 'done' lists the Leap writes that already
 *                succeeded for it, so the caller retries only what failed
 *                (a temporary Leap outage doesn't lose the note for good)
 *   'error'    — not written. Includes a history file that exists but can't
 *                be read or parsed: it is left untouched (overwriting it would
 *                erase everyone's call times and silently switch the cooldown
 *                off; the next launch refuses until it's fixed).
 *
 * Locked read-modify-write. Customers untouched for 180 days are pruned; the
 * last 500 call ids are kept. (Do Not Call is NOT kept here: it's a flag in
 * Leap, which launches already exclude.)
 */
function leapcrm_calls_record(string $owner, string $customerId, string $callId, int $now): array {
  $err = ['status' => 'error', 'done' => []];
  if ($customerId === '' || !preg_match('/^[0-9A-Za-z_-]+$/', $customerId)) return $err;
  return leapcrm_calls_update($owner, function (array &$customers, array &$calls) use ($customerId, $callId, $now) {
    if ($callId !== '' && isset($calls[$callId])) {
      return ['status' => 'repeat', 'done' => array_values(array_filter((array)$calls[$callId], 'is_string'))];
    }
    $prev = is_array($customers[$customerId] ?? null) ? $customers[$customerId] : [];
    $customers[$customerId] = ['last' => $now, 'n' => (int)($prev['n'] ?? 0) + 1];
    $cutoff = $now - 180 * 86400;
    $customers = array_filter($customers, fn($c) => is_array($c) && (int)($c['last'] ?? 0) >= $cutoff);
    if ($callId !== '') $calls[$callId] = [];
    return ['status' => 'recorded', 'done' => []];
  }, $now) ?? $err;
}

/**
 * Remember which Leap writes succeeded for a call ('note', 'stage', 'task'),
 * so a repeat of the same call only retries the ones that didn't.
 */
function leapcrm_calls_mark_done(string $owner, string $callId, array $ops, int $now): bool {
  if ($callId === '' || !$ops) return true;
  return leapcrm_calls_update($owner, function (array &$customers, array &$calls) use ($callId, $ops) {
    $calls[$callId] = array_values(array_unique(array_merge((array)($calls[$callId] ?? []), $ops)));
    return true;
  }, $now) !== null;
}

/**
 * Locked read-modify-write of a user's history file. $fn(&$customers, &$calls)
 * returns the result. Returns null (and writes nothing) if the file can't be
 * locked, read or parsed.
 */
function leapcrm_calls_update(string $owner, callable $fn, int $now) {
  $path = leapcrm_calls_path($owner);
  $lock = @fopen($path . '.lock', 'c');
  if ($lock === false || !@flock($lock, LOCK_EX)) {
    if ($lock !== false) fclose($lock);
    return null;
  }
  @chmod($path . '.lock', 0600);
  try {
    $customers = [];
    $calls     = [];
    if (is_file($path)) {
      $raw  = @file_get_contents($path);
      $data = $raw === false ? null : json_decode($raw, true);
      if (!is_array($data) || !is_array($data['customers'] ?? null)) return null;
      $customers = $data['customers'];
      $calls     = is_array($data['calls'] ?? null) ? $data['calls'] : [];
    }
    $result = $fn($customers, $calls);
    $calls = array_slice($calls, -500, null, true);
    atomic_write_json($path, ['customers' => $customers, 'calls' => $calls, 'updated_at' => date('c', $now)]);
    return $result;
  } catch (\Throwable $e) {
    return null;
  } finally {
    @flock($lock, LOCK_UN);
    fclose($lock);
  }
}

// =============================================================================
// Call results back to Leap (GH #292 PR 3)
// =============================================================================

/**
 * POST/PUT to the Leap API. $fields are sent form-encoded (Leap accepts
 * application/x-www-form-urlencoded on every write we make; list values like
 * users[] are expanded by http_build_query). Same tuple as leapcrm_api_get_json.
 * Pure: never api_error()s, safe in webhook context.
 */
function leapcrm_api_send(string $apiKey, string $method, string $path, array $fields, int $timeout = 8): array {
  $res = leapcrm_api_send_once($apiKey, $method, $path, $fields, $timeout);
  if ($res[0] === 429) {
    // Leap's 60/minute budget is shared by every rep on the key: one short
    // retry rather than lose the note.
    sleep(2);
    $res = leapcrm_api_send_once($apiKey, $method, $path, $fields, $timeout);
  }
  return $res;
}

function leapcrm_api_send_once(string $apiKey, string $method, string $path, array $fields, int $timeout): array {
  $ch = curl_init(LEAPCRM_API_BASE . ltrim($path, '/'));
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST  => strtoupper($method),
    CURLOPT_POSTFIELDS     => http_build_query($fields),
    CURLOPT_HTTPHEADER     => [
      'Authorization: Bearer ' . $apiKey,
      'Accept: application/json',
      'Content-Type: application/x-www-form-urlencoded',
    ],
    CURLOPT_TIMEOUT => $timeout,
  ]);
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
 * The note we put on the Leap job after a call. Plain text. Starts with who
 * called (the Leap API key belongs to a hidden API user, so Leap itself would
 * not show the rep). Built from the real call_done payload
 * (docs/crm-payloads/phoneburner/call_done.json).
 */
function leapcrm_call_note(array $payload, string $status, int $durationSec): string {
  $agent = trim(((string)($payload['agent']['first_name'] ?? '')) . ' ' . ((string)($payload['agent']['last_name'] ?? '')));
  $who   = $agent !== '' ? $agent : 'PhoneBurner';
  $connected = (string)($payload['connected'] ?? '') === '1';

  $lines = [];
  $lines[] = 'PhoneBurner call by ' . $who . ': ' . ($status !== '' ? $status : 'No result');
  $dur = sprintf('%d:%02d', intdiv(max(0, $durationSec), 60), max(0, $durationSec) % 60);
  $lines[] = ($connected ? 'Connected' : 'Not connected') . ', ' . $dur;

  $notes = is_array($payload['call_notes'] ?? null) ? $payload['call_notes'] : [];
  foreach ($notes as $n) {
    if (is_scalar($n) && trim((string)$n) !== '') $lines[] = 'Notes: ' . trim((string)$n);
  }

  $rec = (string)($payload['recording_url_public'] ?? '');
  if ($connected && preg_match('#^https?://#i', $rec)) {
    $lines[] = 'Recording: ' . preg_replace('#^http://#i', 'https://', $rec);
  }
  return implode("\n", $lines);
}

/**
 * Saved "what each call result does in Leap" rules → a normalized list,
 * resolved against the account's stages (done once at launch and stored in the
 * session, so the call logger needs no extra Leap calls).
 *
 * Saved shape (crm_preferences.leapcrm.result_rules):
 *   [{ "statuses": ["set appointment"], "stage_code": "649809502",
 *      "create_task": false, "task_due_days": 1 }, ...]
 * ("status": "Set Appointment", a single name, is accepted too.)
 * Default, only when nothing was ever saved, and only if the account has it:
 *   "Set Appointment" → move to the stage named "Appointment"
 * Every call also gets a note. "Do Not Call" is a separate setting
 * (prefs.dnc_flag_id), so saved rules can never switch it off. Flags are
 * added with leapcrm_add_customer_flag_verified().
 */
function leapcrm_result_rules_normalize($saved, array $stages, array $flags): array {
  $stageCodes = array_column($stages, 'code');

  $flagIds = array_column($flags, 'id');

  if (!is_array($saved)) {
    $rules = [];
    foreach ($stages as $s) {
      if (strcasecmp(trim($s['name']), 'Appointment') === 0) {
        $rules[] = ['statuses' => ['set appointment'], 'stage_code' => $s['code'], 'add_flag_id' => 0, 'create_task' => false, 'task_due_days' => 1];
        break;
      }
    }
    return $rules;
  }

  $rules = [];
  foreach ($saved as $r) {
    if (!is_array($r)) continue;
    $names = [];
    if (is_array($r['statuses'] ?? null)) {
      foreach ($r['statuses'] as $n) if (is_scalar($n)) $names[] = strtolower(trim((string)$n));
    } elseif (is_scalar($r['status'] ?? null)) {
      $names[] = strtolower(trim((string)$r['status']));
    }
    $names = array_values(array_unique(array_filter($names, fn($n) => $n !== '')));
    if (!$names) continue;
    $stage = is_scalar($r['stage_code'] ?? null) ? (string)$r['stage_code'] : '';
    $rules[] = [
      'statuses'      => $names,
      'stage_code'    => in_array($stage, $stageCodes, true) ? $stage : '',
      'add_flag_id'   => (is_numeric($r['add_flag_id'] ?? null) && in_array((int)$r['add_flag_id'], $flagIds, true)) ? (int)$r['add_flag_id'] : 0,
      'create_task'   => !empty($r['create_task']),
      'task_due_days' => is_numeric($r['task_due_days'] ?? null) ? (int)min(max(0, (float)$r['task_due_days']), 365) : 1,
    ];
  }
  return $rules;
}

/**
 * Task due date: N calendar days after the date in PB's start_time (the rep's
 * local time, "Y-m-d H:i:s"). Calendar arithmetic, so daylight saving can't
 * move it. Falls back to the server's today when start_time is missing.
 */
function leapcrm_task_due_date(string $startTime, int $days): string {
  $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($startTime, 0, 10), new DateTimeZone('UTC'));
  if (!$d || $d->format('Y-m-d') !== substr($startTime, 0, 10)) {
    $d = new DateTimeImmutable('today', new DateTimeZone('UTC'));
  }
  return $d->modify('+' . max(0, $days) . ' days')->format('Y-m-d');
}

/** True when a PB result means "do not call" (the variants PB's own stats use). */
function leapcrm_status_is_dnc(string $status): bool {
  return in_array(strtolower(trim($status)), ['do not call', 'dnc', 'do not contact'], true);
}

/** The first rule whose status matches the PB result (case-insensitive), or null. */
function leapcrm_rule_for_status(string $status, array $rules): ?array {
  $s = strtolower(trim($status));
  if ($s === '') return null;
  foreach ($rules as $r) {
    if (in_array($s, $r['statuses'] ?? [], true)) return $r;
  }
  return null;
}

/**
 * Which contacts_map key (Leap job id) this call_done is about: the three-tier
 * lookup from CRMS.md Phase 3 rule 2 (copied from agencyzoom_resolve_called_lead).
 * Tier 3 calls PhoneBurner, so it's injectable for tests: $pbLookup($userId)
 * returns the PB contact record or null. Returns [$jobId|null, $via].
 */
function leapcrm_resolve_called_job(array $state, array $payload, ?callable $pbLookup = null): array {
  $contactsMap = is_array($state['contacts_map'] ?? null) ? $state['contacts_map'] : [];
  $pick = function ($ecd) use ($contactsMap): ?string {
    if (!is_array($ecd)) return null;
    foreach ($ecd as $row) {
      if (!is_array($row)) continue;
      $name = strtolower(trim((string)($row['crm_name'] ?? '')));
      if ($name !== '' && $name !== 'leapcrm') continue;
      $id = trim((string)($row['crm_id'] ?? ''));
      if ($id !== '' && isset($contactsMap[$id])) return $id;
    }
    return null;
  };

  foreach ([
    $payload['external_crm'] ?? null,
    $payload['external_crm_data'] ?? null,
    $payload['contact']['external_crm'] ?? null,
    $payload['contact']['external_crm_data'] ?? null,
  ] as $ecd) {
    $found = $pick($ecd);
    if ($found !== null) return [$found, 'payload_ecd'];
  }

  $ext = trim((string)($payload['contact']['external_id'] ?? $payload['external_id'] ?? ''));
  if ($ext !== '' && isset($contactsMap[$ext])) return [$ext, 'external_id'];

  $pbUserId = trim((string)($payload['contact']['user_id'] ?? $payload['user_id'] ?? ''));
  if ($pbUserId !== '' && $pbLookup !== null) {
    $rec = $pbLookup($pbUserId);
    if (is_array($rec)) {
      $found = $pick($rec['external_crm_data'] ?? $rec['external_crm'] ?? null);
      if ($found !== null) return [$found, 'pb_lookup'];
    }
  }
  return [null, 'not_found'];
}

// =============================================================================
// Adding a customer flag in Leap (e.g. DNC on a "Do Not Call" result)
//
// Leap has no API-key endpoint that adds ONE flag: its web app uses an
// internal PUT /api/v1/flags/apply that refuses API keys (403), and
// POST /flags doesn't exist. The only way is PUT /customers/{id}, which
// REPLACES the record: every field not sent is blanked (verified 2026-12-07).
// So we read the whole customer, send every field back with the flag added,
// then read it again and compare. If anything besides the flag changed, the
// original record is put straight back. See docs/crm-payloads/leapcrm/README.md.
// =============================================================================

/** Includes needed to read back everything PUT /customers can write. */
if (!defined('LEAPCRM_CUSTOMER_FULL_INCLUDES')) {
  define('LEAPCRM_CUSTOMER_FULL_INCLUDES', 'includes[]=phones&includes[]=address&includes[]=billing&includes[]=rep'
    . '&includes[]=canvasser&includes[]=call_center_rep&includes[]=referred_by&includes[]=custom_fields&includes[]=flags');
}

/** The data part of an included relation ({data: ...} or the object itself). */
function leapcrm_included($v) {
  if (is_array($v) && array_key_exists('data', $v) && count($v) <= 2) return $v['data'];
  return $v;
}

/**
 * Every field PUT /customers/{id} can write, re-sent from a full GET of the
 * customer, with $flagIds as the customer's flags. custom_fields is left OUT
 * on purpose: Leap documents that omitting it leaves stored values untouched,
 * while sending it replaces all of them (and dropdown/user fields can't be
 * re-sent faithfully).
 */
function leapcrm_customer_put_fields(array $c, array $flagIds): array {
  $str = fn($v) => $v === null ? '' : (string)$v;
  $f = [
    'first_name'           => $str($c['first_name'] ?? ''),
    'last_name'            => $str($c['last_name'] ?? ''),
    'email'                => $str($c['email'] ?? ''),
    'company_name'         => $str($c['company_name'] ?? ''),
    'is_commercial'        => (string)(int)($c['is_commercial'] ?? 0),
    'note'                 => $str($c['note'] ?? ''),
    'management_company'   => $str($c['management_company'] ?? ''),
    'property_name'        => $str($c['property_name'] ?? ''),
    'call_required'        => !empty($c['call_required']) ? '1' : '0',
    'appointment_required' => !empty($c['appointment_required']) ? '1' : '0',
    // Omitting flag_ids leaves the flags unchanged (verified), so "no flags"
    // has to be sent explicitly as flag_ids[0]= (verified: that clears them).
    'flag_ids'             => $flagIds ? array_values(array_map('strval', $flagIds)) : [''],
  ];
  $emails = is_array($c['additional_emails'] ?? null) ? $c['additional_emails'] : [];
  if ($emails) $f['additional_emails'] = array_values(array_map('strval', $emails));

  $phones = leapcrm_included($c['phones'] ?? []);
  $f['phones'] = [];
  foreach (is_array($phones) ? $phones : [] as $p) {
    if (!is_array($p)) continue;
    $phone = ['label' => $str($p['label'] ?? 'phone'), 'number' => $str($p['number'] ?? '')];
    // Extensions must be re-sent too (verified: PUT accepts phones[i][ext]),
    // or the write AND the restore would both drop them.
    if (($p['ext'] ?? null) !== null && $p['ext'] !== '') $phone['ext'] = $str($p['ext']);
    $f['phones'][] = $phone;
  }

  $addrKeys = ['address', 'address_line_1', 'city', 'state_id', 'country_id', 'zip', 'lat', 'long'];
  $a = leapcrm_included($c['address'] ?? null);
  if (is_array($a) && $a) {
    $f['address'] = [];
    foreach ($addrKeys as $k) if (($a[$k] ?? null) !== null && $a[$k] !== '') $f['address'][$k] = (string)$a[$k];
  }
  $b = leapcrm_included($c['billing'] ?? null);
  if (is_array($b) && $b) {
    // GET doesn't return same_as_customer_address: billing that shares the
    // address record IS "same as customer", otherwise it's separate.
    $same = is_array($a) && !empty($a['id']) && ($b['id'] ?? null) === $a['id'];
    $f['billing'] = ['same_as_customer_address' => $same ? '1' : '0'];
    if (!$same) {
      foreach ($addrKeys as $k) if (($b[$k] ?? null) !== null && $b[$k] !== '') $f['billing'][$k] = (string)$b[$k];
    }
  }

  foreach (['canvasser', 'call_center_rep'] as $who) {
    $type = $str($c[$who . '_type'] ?? '');
    if ($type === '') continue;
    $f[$who . '_type'] = $type;
    $whoVal = leapcrm_included($c[$who] ?? null);
    if ($type === 'user') {
      $id = is_array($whoVal) ? ($whoVal['id'] ?? null) : ($c[$who . '_id'] ?? null);
      if ($id) $f[$who . '_id'] = (string)$id;
    } else {
      $f[$who] = is_array($whoVal) ? $str($whoVal['name'] ?? '') : $str($whoVal);
    }
  }

  if (!empty($c['referred_by_type'])) {
    $f['referred_by_type'] = $str($c['referred_by_type']);
    if (!empty($c['referred_by_id'])) $f['referred_by_id'] = $str($c['referred_by_id']);
    $f['referred_by_note'] = $str($c['referred_by_note'] ?? '');
  }

  $rep = leapcrm_included($c['rep'] ?? null);
  if (is_array($rep) && !empty($rep['id'])) $f['rep_id'] = (string)$rep['id'];

  return $f;
}

/** Flatten nested arrays to "a.b[0].c" => scalar, for comparing two reads. */
function leapcrm_flatten($v, string $prefix = ''): array {
  if (!is_array($v)) return [$prefix => $v];
  $out = [];
  foreach ($v as $k => $x) $out += leapcrm_flatten($x, $prefix === '' ? (string)$k : $prefix . '.' . $k);
  return $out;
}

/**
 * Field paths that differ between two full reads of a customer, ignoring what
 * a flag write is expected to change: the flags, timestamps, and the address /
 * billing record ids (Leap recreates those on every save, content unchanged).
 */
function leapcrm_customer_changes(array $before, array $after): array {
  $ignore = function (string $path): bool {
    return $path === 'flags' || strpos($path, 'flags.') === 0
      || preg_match('/(^|\.)updated_at$/', $path)
      || in_array($path, ['address.id', 'billing.id', 'address.data.id', 'billing.data.id'], true);
  };
  $fb = leapcrm_flatten($before);
  $fa = leapcrm_flatten($after);
  $changed = [];
  foreach (array_unique(array_merge(array_keys($fb), array_keys($fa))) as $k) {
    if ($ignore($k)) continue;
    if (($fb[$k] ?? null) !== ($fa[$k] ?? null)) $changed[] = $k;
  }
  sort($changed);
  return $changed;
}

/** The customer's current flag ids from a full read. */
function leapcrm_customer_flag_ids(array $c): array {
  $ids = [];
  foreach ((array)leapcrm_included($c['flags'] ?? []) as $f) {
    if (is_array($f) && !empty($f['id'])) $ids[] = (int)$f['id'];
  }
  return $ids;
}

/**
 * Why a customer's record can't (yet) be safely re-sent in full, or null.
 * These shapes haven't been proven to round-trip through PUT /customers, so
 * we don't risk a write: the caller posts a "please add the flag" note.
 * Proven live (2026-12-08): address, separate billing, extra emails, note,
 * phones incl. ext, rep, referral source (type referral) and "other"
 * referral/canvasser/call-center rep, property/management company, a text
 * custom field (omitted = untouched).
 */
function leapcrm_customer_flag_write_blocker(array $c): ?string {
  if (!empty($c['is_commercial'])) return 'commercial_customer';
  foreach (['canvasser', 'call_center_rep'] as $who) {
    $t = (string)($c[$who . '_type'] ?? '');
    if ($t !== '' && $t !== 'other') return $who . '_type_' . $t;
  }
  $ref = (string)($c['referred_by_type'] ?? '');
  if ($ref !== '' && $ref !== 'other' && $ref !== 'referral') return 'referred_by_' . $ref;
  return null;
}

/**
 * Add one flag to a Leap customer without changing anything else, or leave
 * the customer exactly as it was. Pure apart from the injected calls
 * (webhook-safe: never api_error()s):
 *   $get(string $path): [code, json, raw, info]          (should retry a 429)
 *   $send(string $method, string $path, array $fields): [code, json, raw, info]
 *
 * Returns ['result' => 'added'|'already'|'skipped'|'failed'|'rolled_back'|'restore_incomplete',
 *          'step' => where/why, 'changed' => field paths that changed unexpectedly,
 *          'left' => field paths still different after the restore (restore_incomplete),
 *          'http' => Leap status of a failed call, 'provider_msg' => Leap's error text]
 * Field NAMES only, never values.
 */
function leapcrm_add_customer_flag_verified(callable $get, callable $send, string $customerId, int $flagId): array {
  $path = 'customers/' . rawurlencode($customerId);
  $out = fn(string $result, string $step, array $extra = []) => $extra + ['result' => $result, 'step' => $step, 'changed' => [], 'left' => [], 'http' => null, 'provider_msg' => null];
  $lastFail = null;
  $read = function () use ($get, $path, &$lastFail): ?array {
    $res = $get($path . '?' . LEAPCRM_CUSTOMER_FULL_INCLUDES);
    $code = (int)($res[0] ?? 0); $json = $res[1] ?? null; $info = $res[3] ?? null;
    if ($code >= 200 && $code < 300 && is_array($json['data'] ?? null)) return $json['data'];
    $f = function_exists('describe_api_failure') ? describe_api_failure(is_array($info) ? $info : ['http_code' => $code], $json) : ['status' => $code, 'message' => ''];
    $lastFail = ['http' => $f['status'] ?? $code, 'provider_msg' => $f['message'] ?? ''];
    return null;
  };
  $sortIds = function (array $ids): array { $ids = array_values(array_unique(array_map('intval', $ids))); sort($ids); return $ids; };

  $before = $read();
  if ($before === null) return $out('failed', 'read', $lastFail ?? []);
  $flags = leapcrm_customer_flag_ids($before);
  if (in_array($flagId, $flags, true)) return $out('already', '');
  $blocker = leapcrm_customer_flag_write_blocker($before);
  if ($blocker !== null) return $out('skipped', $blocker);

  $want = $sortIds(array_merge($flags, [$flagId]));
  $pRes = $send('PUT', $path, leapcrm_customer_put_fields($before, $want));
  $pCode = (int)($pRes[0] ?? 0); $pJson = $pRes[1] ?? null; $pInfo = $pRes[3] ?? null;
  // Even a failed or timed-out PUT may have been applied: always re-read.
  $after = $read();
  if ($after === null) $after = $read();   // one more try before giving up
  if ($after === null) {
    // We can't see what the write did. If Leap clearly rejected it (4xx),
    // nothing changed: don't write again (that could overwrite an edit made
    // in Leap meanwhile). Otherwise put the original record back (the last
    // state we know was right) and report it as possible damage.
    if ($pCode >= 400 && $pCode < 500) {
      return $out('failed', 'write_rejected_unverified', ($lastFail ?? []) + ['http' => $pCode]);
    }
    $send('PUT', $path, leapcrm_customer_put_fields($before, $flags));
    $restored = $read() ?? $read();
    if ($restored === null) {
      return $out('restore_incomplete', 'unverified', ($lastFail ?? []) + ['changed' => ['(could not re-read after write)'], 'left' => ['(could not re-read after restore)']]);
    }
    $left = leapcrm_customer_changes($before, $restored);
    if ($sortIds(leapcrm_customer_flag_ids($restored)) !== $sortIds($flags)) $left[] = 'flags';
    return $left
      ? $out('restore_incomplete', 'restore_after_unverified_write', ['changed' => ['(could not re-read after write)'], 'left' => $left])
      : $out('rolled_back', 'restored_after_unverified_write', ['changed' => ['(could not re-read after write)']]);
  }

  $changed = leapcrm_customer_changes($before, $after);
  $gotFlags = $sortIds(leapcrm_customer_flag_ids($after));
  $writeOk = $pCode >= 200 && $pCode < 300;
  if ($writeOk && !$changed && $gotFlags === $want) return $out('added', '');
  if (!$writeOk && !$changed && $gotFlags === $sortIds($flags)) {
    $f = function_exists('describe_api_failure') ? describe_api_failure(is_array($pInfo) ? $pInfo : ['http_code' => $pCode], $pJson) : ['status' => $pCode, 'message' => ''];
    return $out('failed', 'write', ['http' => $f['status'] ?? $pCode, 'provider_msg' => $f['message'] ?? '']);
  }
  if ($gotFlags !== $want) $changed[] = 'flags';

  // Anything else changed (or the flags aren't exactly before + the new one):
  // put the original record back, then check it really is back.
  $send('PUT', $path, leapcrm_customer_put_fields($before, $flags));
  $restored = $read() ?? $read();
  if ($restored === null) {
    return $out('restore_incomplete', 'restore_unverified', ['changed' => $changed, 'left' => ['(could not re-read after restore)']]);
  }
  $left = leapcrm_customer_changes($before, $restored);
  if ($sortIds(leapcrm_customer_flag_ids($restored)) !== $sortIds($flags)) $left[] = 'flags';
  if ($left) return $out('restore_incomplete', 'restore', ['changed' => $changed, 'left' => $left]);
  return $out('rolled_back', 'restored', ['changed' => $changed]);
}
