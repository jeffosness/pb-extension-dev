<?php
// server/public/api/crm/leapcrm/pb_dialsession_from_stage.php
//
// Creates a PhoneBurner dial session from the leads (jobs) in one or more
// Leap workflow stages (GH #292). Reads jobs newest first, 100 per page, and
// leaves out:
//   - customers with an excluded flag (e.g. DNC; Leap has no DNC field)
//   - leads with no phone
//   - leads this user called within their cooldown, or has called max_attempts times
//   - a customer's older jobs (one job per customer per session)
// Stops at 500 leads or LEAPCRM_MAX_PAGES pages, whichever comes first.
//
// dry_run: true returns the counts without creating a session (the launch
// preview, and how list-building is tested without dialing anyone).
// only_flag_id: dial only customers with this flag (e.g. a "PB TEST" flag, so
// a test session can never reach real leads).
//
// crm_name = 'leapcrm', crm_id = the Leap job id (notes, stages and tasks all
// hang off the job). Mirrors forth/pb_dialsession_selection.php.
//
// Accepts: { client_id, stage_codes?: string[], only_flag_id?: int, dry_run?: bool, context? }
// Returns (dry run): { ok, dry_run: true, total_in_stages, pages_read, selected, counts }
// Returns (launch):  { ok, session_token, temp_code, dialsession_url, launch_url, contacts_sent, skipped, counts, pb_ms }
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/leapcrm_helpers.php';

// -----------------------------------------------------------------------------
// Input + tokens
// -----------------------------------------------------------------------------
$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 20);
$member_user_id = resolve_member_user_id_for_client($client_id);
$cidHash   = substr(hash('sha256', (string)$client_id), 0, 12);

$dryRun = !empty($data['dry_run']);

$pat = load_pb_token($client_id);
if (!$pat && !$dryRun) {
  api_error('No PhoneBurner PAT saved for this client_id', 'unauthorized', 401);
}

$leapTokens = load_leapcrm_tokens($client_id);
$apiKey     = is_array($leapTokens) ? (string)($leapTokens['api_key'] ?? '') : '';
if ($apiKey === '') {
  api_error('Leap is not connected. Paste your Leap API key first.', 'unauthorized', 401);
}

/** Leap call failed: log Leap's own text, tell the user what to do. */
$leapFail = function (string $what, int $code, $json, array $info) use ($cidHash) {
  $fail = describe_api_failure($info, $json);
  api_log('leapcrm_stage_launch.leap_error', [
    'client_id_hash' => $cidHash,
    'what'           => $what,
    'status'         => $fail['status'],
    'provider_msg'   => $fail['message'],
    'response'       => $fail['response'],
    'body_snippet'   => $fail['body_snippet'],
    'curl_error'     => $fail['curl_error'],
  ]);
  if ($code === 401) {
    api_error('Leap no longer accepts your saved API key. Reconnect Leap with a new key.', 'leapcrm_reconnect', 401);
  }
  if ($code === 429) {
    api_error('Leap is rate-limiting requests right now. Wait a minute and launch again.', 'rate_limited', 429);
  }
  api_error('Could not read your leads from Leap. Please try again.', 'upstream_error', 502, ['provider_msg' => $fail['message']]);
};

// -----------------------------------------------------------------------------
// Settings: this user's saved Leap preferences, checked against the account's
// real stages and flags (leapcrm_prefs_normalize fills the defaults).
// -----------------------------------------------------------------------------
[$sCode, $sJson, , $sInfo] = leapcrm_api_get_json_retry($apiKey, 'workflow/stages?limit=100');
if ($sCode < 200 || $sCode >= 300 || !is_array($sJson['data'] ?? null)) $leapFail('stages', $sCode, $sJson, $sInfo);
[$fCode, $fJson, , $fInfo] = leapcrm_api_get_json_retry($apiKey, 'flags?flag_for=customer&limit=100');
if ($fCode < 200 || $fCode >= 300 || !is_array($fJson['data'] ?? null)) $leapFail('flags', $fCode, $fJson, $fInfo);

$stages = leapcrm_stage_options($sJson);
$flags  = leapcrm_flag_options($fJson);

$settings = $member_user_id ? load_user_settings($member_user_id) : null;
$saved    = is_array($settings) ? ($settings['crm_preferences']['leapcrm'] ?? []) : [];
if (!is_array($saved)) $saved = [];
// Stages picked on the launch screen win over the saved ones.
if (is_array($data['stage_codes'] ?? null) && $data['stage_codes']) {
  $saved['stage_codes'] = $data['stage_codes'];
}
$prefs = leapcrm_prefs_normalize($saved, $stages, $flags);
if (!$prefs['stage_codes']) {
  api_error('Your Leap account has no workflow stages to dial from.', 'bad_request', 400);
}

$onlyFlagId = (int)($data['only_flag_id'] ?? 0);
if ($onlyFlagId > 0 && !in_array($onlyFlagId, array_column($flags, 'id'), true)) {
  api_error('That Leap flag no longer exists. Pick another one.', 'bad_request', 400);
}

$filters = [
  'exclude_flag_ids' => $prefs['exclude_flag_ids'],
  'only_flag_id'     => $onlyFlagId,
  'cooldown_seconds' => leapcrm_cooldown_seconds($prefs['cooldown_value'], $prefs['cooldown_unit']),
  'max_attempts'     => $prefs['max_attempts'],
];

$calls = leapcrm_calls_load(leapcrm_calls_owner($member_user_id, (string)$client_id));

// -----------------------------------------------------------------------------
// Read jobs newest first (Leap ignores sort params; newest-created is its only
// order), page by page, until 500 are selected or the stage runs out.
// -----------------------------------------------------------------------------
$stageQuery = implode('&', array_map(fn($c) => 'stages[]=' . rawurlencode($c), $prefs['stage_codes']));
$include    = 'includes[]=customer.flags&includes[]=customer.phones&includes[]=address';

$state = [];
$now   = time();
$total = null;
$pagesRead = 0;
$t0 = microtime(true);

for ($page = 1; $page <= LEAPCRM_MAX_PAGES; $page++) {
  [$jCode, $jJson, , $jInfo] = leapcrm_api_get_json_retry($apiKey, "jobs?{$stageQuery}&{$include}&limit=100&page={$page}", 30);
  if ($jCode < 200 || $jCode >= 300 || !is_array($jJson['data'] ?? null)) $leapFail('jobs', $jCode, $jJson, $jInfo);
  $pagesRead++;

  $pg = $jJson['meta']['pagination'] ?? [];
  if ($total === null) $total = isset($pg['total']) ? (int)$pg['total'] : null;

  leapcrm_select_jobs($jJson['data'], $filters, $calls, $now, $state);

  if (count($state['selected'] ?? []) >= LEAPCRM_SESSION_CAP) break;
  $lastPage = (int)($pg['total_pages'] ?? 0);
  if (!$jJson['data'] || ($lastPage > 0 && $page >= $lastPage)) break;
}

$selected = $state['selected'] ?? [];
$counts   = $state['counts'] ?? [];
$counts['selected'] = count($selected);

api_log('leapcrm_stage_launch.selected', [
  'client_id_hash'  => $cidHash,
  'dry_run'         => $dryRun,
  'stages'          => count($prefs['stage_codes']),
  'total_in_stages' => $total,
  'pages_read'      => $pagesRead,
  'fetch_ms'        => (int) round((microtime(true) - $t0) * 1000),
  'counts'          => $counts,
  'only_flag'       => $onlyFlagId > 0,
  'cooldown_s'      => $filters['cooldown_seconds'],
  'max_attempts'    => $filters['max_attempts'],
]);

if ($dryRun) {
  api_ok_flat([
    'dry_run'         => true,
    'total_in_stages' => $total,
    'pages_read'      => $pagesRead,
    'hit_page_limit'  => $pagesRead >= LEAPCRM_MAX_PAGES && $counts['selected'] < LEAPCRM_SESSION_CAP,
    'selected'        => $counts['selected'],
    'counts'          => $counts,
  ]);
}

if (!$selected) {
  api_error('No leads to dial in that stage right now: every lead was excluded by a flag, has no phone, or was called recently.', 'bad_request', 400, [
    'counts' => $counts,
  ]);
}

// -----------------------------------------------------------------------------
// Normalize into PhoneBurner dialsession payload
// -----------------------------------------------------------------------------
$session_token = bin2hex(random_bytes(16));
$context     = is_array($data['context'] ?? null) ? $data['context'] : [];
$sourceUrl   = (string)($context['url'] ?? '');
$sourceLabel = (string)($context['title'] ?? '');

$pbContacts   = [];
$contacts_map = [];

foreach ($selected as $c) {
  $jobId     = $c['job_id'];
  $recordUrl = leapcrm_record_url($c['customer_id'], $jobId);

  $pbContact = [
    'first_name'        => $c['first_name'],
    'last_name'         => $c['last_name'],
    'phone'             => $c['phones'][0]['number'],
    'email'             => $c['email'] !== '' ? $c['email'] : null,
    'external_id'       => $jobId,
    'external_crm_data' => [
      ['crm_id' => $jobId, 'crm_name' => 'leapcrm'],
    ],
  ];
  if (count($c['phones']) > 1) {
    $pbContact['additional_phone'] = array_slice($c['phones'], 1);
  }
  // Address: only the fields Leap returned — see pb_address_fields() in utils.php.
  $pbContact += pb_address_fields($c['address']);

  $pbContacts[] = $pbContact;

  // contacts_map key MUST equal the crm_id sent to PB (the Leap job id) so
  // the call_done webhook can find the called lead.
  $contacts_map[$jobId] = [
    'name'             => trim($c['first_name'] . ' ' . $c['last_name']),
    'first_name'       => $c['first_name'],
    'last_name'        => $c['last_name'],
    'phone'            => $c['phones'][0]['number'],
    'email'            => $c['email'],
    'source_url'       => $sourceUrl ?: null,
    'source_label'     => $sourceLabel ?: null,
    'crm_name'         => 'leapcrm',
    'crm_identifier'   => $jobId,
    'record_url'       => $recordUrl,
    'leap_customer_id' => $c['customer_id'],
    'leap_job_number'  => $c['job_number'],
  ];
}

// -----------------------------------------------------------------------------
// Create PhoneBurner dial session
// -----------------------------------------------------------------------------
$base = rtrim(cfg()['BASE_URL'] ?? '', '/');
if ($base === '') {
  api_error('Missing BASE_URL in config', 'server_error', 500);
}

// No transcript callback yet: transcript_done.php has no Leap logger (yet).
$callbacks = [
  [
    'callback_type' => 'api_contact_displayed',
    'callback'      => $base . '/webhooks/contact_displayed.php?s=' . urlencode($session_token),
  ],
  [
    'callback_type' => 'api_calldone',
    'callback'      => $base . '/webhooks/call_done.php?s=' . urlencode($session_token),
  ],
];

$stageNames = [];
foreach ($stages as $s) {
  if (in_array($s['code'], $prefs['stage_codes'], true)) $stageNames[] = $s['name'];
}

$payload = [
  'name'        => 'Leap – ' . (implode(', ', $stageNames) ?: 'stage') . ' – ' . gmdate('c'),
  'contacts'    => $pbContacts,
  'preset_id'   => null,
  'custom_data' => [
    'client_id' => $client_id,
    'source'    => 'leapcrm-stage',
    'crm_name'  => 'leapcrm',
  ],
  'callbacks'    => $callbacks,
  'webhook_meta' => [
    'session_token' => $session_token,
    'client_id'     => $client_id,
    'crm_name'      => 'leapcrm',
  ],
];

$pbResult = pb_dialsession_or_fail($pat, $payload, 'leapcrm_stage', [
  'client_id_hash' => $cidHash,
  'contact_count'  => count($pbContacts),
  'addr_sent'      => pb_count_contacts_with_addr($pbContacts),
]);
$resp    = $pbResult['response'];
$pb_ms   = $pbResult['pb_ms'];
$pb_http = $pbResult['pb_http'];

$launch_url = $resp['dialsessions']['redirect_url'] ?? null;
if (!$launch_url) {
  $launch_url =
    $resp['dialsession']['redirect_url'] ??
    $resp['dialsession']['launch_url'] ??
    $resp['redirect_url'] ??
    $resp['launch_url'] ??
    $resp['dialsession_url'] ??
    null;
}

if (!$launch_url) {
  api_log('leapcrm_stage_launch.error.no_launch_url', [
    'client_id_hash' => $cidHash,
    'pb_ms'          => $pb_ms,
    'pb_http'        => $pb_http,
    'resp_keys'      => is_array($resp) ? array_slice(array_keys($resp), 0, 30) : null,
  ]);
  api_error('PhoneBurner response missing launch URL', 'pb_error', 502);
}

$sessionState = [
  'session_token'   => $session_token,
  'dialsession_id'  => $resp['dialsessions']['id'] ?? null,
  'dialsession_url' => $launch_url,
  'client_id'       => $client_id,
  'member_user_id'  => $member_user_id,
  'created_at'      => date('c'),
  'current'         => null,
  'last_call'       => null,
  'stats'           => [
    'total_calls'  => 0,
    'connected'    => 0,
    'appointments' => 0,
  ],
  'contacts_map'    => $contacts_map,
  'crm_name'        => 'leapcrm',
];

save_session_state($session_token, $sessionState);

$tempCode = temp_code_store($session_token, 300);

$skipped = array_sum($counts) - $counts['selected'] - ($counts['scanned'] ?? 0);

api_ok_flat([
  'session_token'   => $session_token,
  'temp_code'       => $tempCode,
  'dialsession_url' => $launch_url,
  'launch_url'      => $launch_url . (strpos($launch_url, '?') !== false ? '&' : '?') . 'code=' . urlencode($tempCode),
  'contacts_sent'   => count($pbContacts),
  'skipped'         => $skipped,
  'counts'          => $counts,
  'pb_ms'           => $pb_ms,
]);
