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
// Pages of 100 jobs we're willing to read per launch. 20 pages = 2,000 jobs,
// about 20 requests against Leap's 60/minute default.
if (!defined('LEAPCRM_MAX_PAGES')) define('LEAPCRM_MAX_PAGES', 20);

/**
 * GET with one retry after a 429 (Leap's default limit is 60/minute).
 */
function leapcrm_api_get_json_retry(string $apiKey, string $path, int $timeout = 20): array {
  $res = leapcrm_api_get_json($apiKey, $path, $timeout);
  if ($res[0] === 429) {
    sleep(3);
    $res = leapcrm_api_get_json($apiKey, $path, $timeout);
  }
  return $res;
}

/**
 * The job's page in the Leap web app (hash-routed). Follow-me navigates here.
 */
function leapcrm_record_url($customerId, $jobId): string {
  return LEAPCRM_APP_BASE . '#/customer-jobs/' . rawurlencode((string)$customerId)
    . '/job/' . rawurlencode((string)$jobId) . '/overview';
}

/** Cooldown setting → seconds. Unknown units count as hours. */
function leapcrm_cooldown_seconds($value, $unit): int {
  $value = max(0, (int)$value);
  $mult = ['minutes' => 60, 'hours' => 3600, 'days' => 86400][(string)$unit] ?? 3600;
  return $value * $mult;
}

/**
 * Trim GET /workflow/stages and GET /flags?flag_for=customer responses to what
 * the settings screen needs.
 */
function leapcrm_stage_options($json): array {
  $out = [];
  foreach ((is_array($json) && is_array($json['data'] ?? null)) ? $json['data'] : [] as $s) {
    if (!is_array($s) || (string)($s['code'] ?? '') === '') continue;
    $out[] = [
      'code'        => (string)$s['code'],
      'name'        => (string)($s['name'] ?? ''),
      'workflow_id' => isset($s['workflow_id']) ? (int)$s['workflow_id'] : null,
      'position'    => (int)($s['position'] ?? 0),
      'jobs_count'  => isset($s['jobs_count']) ? (int)$s['jobs_count'] : null,
    ];
  }
  return $out;
}

function leapcrm_flag_options($json): array {
  $out = [];
  foreach ((is_array($json) && is_array($json['data'] ?? null)) ? $json['data'] : [] as $f) {
    if (!is_array($f) || empty($f['id'])) continue;
    if (($f['for'] ?? 'customer') !== 'customer') continue;
    $out[] = ['id' => (int)$f['id'], 'title' => (string)($f['title'] ?? '')];
  }
  return $out;
}

/**
 * Saved preferences (user_settings crm_preferences.leapcrm) → the settings we
 * launch with. Every value is checked against the account's real stages and
 * flags, and anything missing gets a default:
 *   stage_codes       → the stage named "Lead", else the first stage
 *   exclude_flag_ids  → the customer flag named "DNC" (only when never saved;
 *                       saving an empty list means "exclude nothing")
 *   cooldown          → 0 (off), unit hours
 *   max_attempts      → 0 (off)
 */
function leapcrm_prefs_normalize($saved, array $stages, array $flags): array {
  $saved = is_array($saved) ? $saved : [];

  $stageCodes = array_column($stages, 'code');
  $codes = array_values(array_intersect(
    array_map('strval', is_array($saved['stage_codes'] ?? null) ? $saved['stage_codes'] : []),
    $stageCodes
  ));
  if (!$codes && $stages) {
    $lead = null;
    foreach ($stages as $s) {
      if (strcasecmp(trim($s['name']), 'Lead') === 0) { $lead = $s['code']; break; }
    }
    $codes = [$lead ?? $stages[0]['code']];
  }

  $flagIds = array_column($flags, 'id');
  if (array_key_exists('exclude_flag_ids', $saved) && is_array($saved['exclude_flag_ids'])) {
    $exclude = array_values(array_intersect(array_map('intval', $saved['exclude_flag_ids']), $flagIds));
  } else {
    $exclude = [];
    foreach ($flags as $f) {
      if (strcasecmp(trim($f['title']), 'DNC') === 0) $exclude[] = $f['id'];
    }
  }

  $unit = (string)($saved['cooldown_unit'] ?? 'hours');
  if (!in_array($unit, ['minutes', 'hours', 'days'], true)) $unit = 'hours';

  return [
    'stage_codes'      => array_values(array_unique($codes)),
    'exclude_flag_ids' => array_values(array_unique($exclude)),
    'cooldown_value'   => max(0, (int)($saved['cooldown_value'] ?? 0)),
    'cooldown_unit'    => $unit,
    'max_attempts'     => max(0, (int)($saved['max_attempts'] ?? 0)),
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

  $flagIds = [];
  foreach (is_array($c['flags']['data'] ?? null) ? $c['flags']['data'] : [] as $f) {
    if (!empty($f['id'])) $flagIds[] = (int)$f['id'];
  }

  $a = is_array($job['address'] ?? null) ? $job['address'] : null;
  $address = null;
  if ($a) {
    $address = [
      'address1' => $a['address'] ?? null,
      'address2' => $a['address_line_1'] ?? null,
      'city'     => $a['city'] ?? null,
      'state'    => is_array($a['state'] ?? null) ? ($a['state']['code'] ?? null) : null,
      'zip'      => $a['zip'] ?? null,
      'country'  => is_array($a['country'] ?? null) ? ($a['country']['code'] ?? null) : null,
    ];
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
    'address'     => $address,
  ];
}

/**
 * Decide which jobs from one page go into the session. Pure: no I/O.
 *
 * $filters: exclude_flag_ids (int[]), only_flag_id (int, 0 = any),
 *           cooldown_seconds (int, 0 = off), max_attempts (int, 0 = off)
 * $calls:   this user's call history, job_id => ['last' => unix ts, 'n' => attempts]
 * $state:   carried across pages: ['selected' => contact[], 'customers' => [id => true],
 *           'counts' => [...]]
 * Jobs arrive newest first; one job per customer (the newest); stop at $cap.
 */
function leapcrm_select_jobs(array $jobs, array $filters, array $calls, int $now, array &$state, int $cap = LEAPCRM_SESSION_CAP): void {
  $state += ['selected' => [], 'customers' => [], 'counts' => []];
  $state['counts'] += [
    'scanned' => 0, 'excluded_flag' => 0, 'not_test_flag' => 0, 'no_phone' => 0,
    'duplicate_customer' => 0, 'called_recently' => 0, 'attempts_reached' => 0,
  ];
  $exclude  = array_map('intval', $filters['exclude_flag_ids'] ?? []);
  $only     = (int)($filters['only_flag_id'] ?? 0);
  $cooldown = (int)($filters['cooldown_seconds'] ?? 0);
  $maxTries = (int)($filters['max_attempts'] ?? 0);

  foreach ($jobs as $job) {
    if (count($state['selected']) >= $cap) return;
    $contact = leapcrm_job_contact($job);
    if ($contact === null) continue;
    $state['counts']['scanned']++;

    if (array_intersect($contact['flag_ids'], $exclude)) { $state['counts']['excluded_flag']++; continue; }
    if ($only > 0 && !in_array($only, $contact['flag_ids'], true)) { $state['counts']['not_test_flag']++; continue; }
    if (!$contact['phones']) { $state['counts']['no_phone']++; continue; }

    $hist = $calls[$contact['job_id']] ?? null;
    if (is_array($hist) && $cooldown > 0 && ($now - (int)($hist['last'] ?? 0)) < $cooldown) {
      $state['counts']['called_recently']++; continue;
    }
    if (is_array($hist) && $maxTries > 0 && (int)($hist['n'] ?? 0) >= $maxTries) {
      $state['counts']['attempts_reached']++; continue;
    }

    if ($contact['customer_id'] !== '' && isset($state['customers'][$contact['customer_id']])) {
      $state['counts']['duplicate_customer']++; continue;
    }
    if ($contact['customer_id'] !== '') $state['customers'][$contact['customer_id']] = true;
    $state['selected'][] = $contact;
  }
}

// -----------------------------------------------------------------------------
// Per-user call history: job_id => ['last' => unix ts, 'n' => attempts].
// Written by the call logger (PR 3), read at launch for the cooldown and the
// attempts cap. Per PB user, not per Leap company (Jeff, 2026-12-07: "we
// shouldn't be their CRM"). Holds job ids and timestamps only, no PII.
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

function leapcrm_calls_load(string $owner): array {
  $path = leapcrm_calls_path($owner);
  if (!is_file($path)) return [];
  $data = json_decode((string)@file_get_contents($path), true);
  return is_array($data['jobs'] ?? null) ? $data['jobs'] : [];
}
