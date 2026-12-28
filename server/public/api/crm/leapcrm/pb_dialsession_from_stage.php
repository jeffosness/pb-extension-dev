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
// Returns (dry run): { ok, dry_run: true, stage_codes, stage_names, total_in_stages, pages_read, stopped_early, selected, counts }
// Returns (launch):  { ok, session_token, temp_code, dialsession_url, launch_url, contacts_sent, skipped, counts, stage_names, stopped_early, pb_ms }
// stopped_early: null, or why we dialed fewer than 500 before reaching the end of the stage
//   ('time_budget' | 'page_limit' | 'leap_error').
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
$dryRun    = !empty($data['dry_run']);
// Each call can read up to ~25 Leap pages against Leap's 60/minute budget for
// the customer's key, so previews get their own, lower limit.
rate_limit_or_fail($dryRun ? 'preview:' . $client_id : $client_id, $dryRun ? 6 : 10);
$member_user_id = resolve_member_user_id_for_client($client_id);
$cidHash   = substr(hash('sha256', (string)$client_id), 0, 12);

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
  if ($code === 403) {
    api_error('Your Leap API key isn\'t allowed to read your ' . $what . '. Generate the key from a Leap admin account and reconnect.', 'forbidden', 403);
  }
  if ($code === 429) {
    api_error('Leap is rate-limiting requests right now. Wait a minute and launch again.', 'rate_limited', 429);
  }
  api_error('Could not read your ' . $what . ' from Leap. Please try again.', 'upstream_error', 502, ['provider_msg' => $fail['message']]);
};

// -----------------------------------------------------------------------------
// Settings: this user's saved Leap preferences, checked against the account's
// real stages and flags (every page of each).
// -----------------------------------------------------------------------------
[$sCode, $stageItems, $sJson, $sInfo] = leapcrm_api_get_all($apiKey, 'workflow/stages');
if ($stageItems === null) $leapFail('stages', $sCode, $sJson, $sInfo);
[$fCode, $flagItems, $fJson, $fInfo] = leapcrm_api_get_all($apiKey, 'flags?flag_for=customer');
if ($flagItems === null) $leapFail('flags', $fCode, $fJson, $fInfo);

$stages = leapcrm_stage_options($stageItems);
$flags  = leapcrm_flag_options($flagItems);

$settings = $member_user_id ? load_user_settings($member_user_id) : null;
$saved    = is_array($settings) ? ($settings['crm_preferences']['leapcrm'] ?? []) : [];
if (!is_array($saved)) $saved = [];
// Stages picked on the launch screen win over the saved ones.
if (is_array($data['stage_codes'] ?? null) && $data['stage_codes']) {
  $saved['stage_codes'] = $data['stage_codes'];
}
$prefs = leapcrm_prefs_normalize($saved, $stages, $flags);

// A chosen stage or excluded flag that no longer exists must never quietly
// turn into "dial a different list" or "stop excluding DNC".
if ($prefs['missing_stage_codes']) {
  api_log('leapcrm_stage_launch.stage_missing', ['client_id_hash' => $cidHash, 'missing' => count($prefs['missing_stage_codes'])]);
  api_error('A Leap stage you chose no longer exists. Pick the stage again in the Leap settings.', 'stage_missing', 409);
}
if ($prefs['missing_flag_ids']) {
  api_log('leapcrm_stage_launch.flag_missing', ['client_id_hash' => $cidHash, 'missing' => count($prefs['missing_flag_ids'])]);
  api_error('A Leap flag you exclude (like DNC) no longer exists in Leap. Check your excluded flags in the Leap settings before dialing.', 'flag_missing', 409);
}
if (!$prefs['stage_codes']) {
  api_error('Your Leap account has no workflow stages to dial from.', 'bad_request', 400);
}

$onlyFlagId = is_scalar($data['only_flag_id'] ?? null) ? (int)$data['only_flag_id'] : 0;
if ($onlyFlagId > 0 && !in_array($onlyFlagId, array_column($flags, 'id'), true)) {
  api_error('That Leap flag no longer exists. Pick another one.', 'bad_request', 400);
}

$filters = [
  // The Do Not Call flag is always excluded, even if it isn't ticked in the
  // excluded-flags list (someone marked Do Not Call must never be dialed).
  'exclude_flag_ids' => array_values(array_unique(array_merge($prefs['exclude_flag_ids'], $prefs['dnc_flag_id'] > 0 ? [$prefs['dnc_flag_id']] : []))),
  'only_flag_id'     => $onlyFlagId,
  'cooldown_seconds' => leapcrm_cooldown_seconds($prefs['cooldown_value'], $prefs['cooldown_unit']),
  'max_attempts'     => $prefs['max_attempts'],
];

$owner = leapcrm_calls_owner($member_user_id, (string)$client_id);
$calls = leapcrm_calls_load($owner);
if ($calls === null) {
  // A broken history file must not read as "never called" (that would
  // silently switch the cooldown and attempts cap off).
  api_log('leapcrm_stage_launch.calls_unreadable', ['client_id_hash' => $cidHash, 'owner_type' => $owner[0]]);
  api_error('Could not read your Leap call history, so we can\'t tell who was called recently. Please contact PhoneBurner support.', 'server_error', 500);
}

// How many leads this session gets: the launch screen's choice, else the
// user's saved one (both limited to LEAPCRM_LEAD_LIMITS).
$maxLeads = leapcrm_lead_limit($data['max_leads'] ?? $prefs['lead_limit']);

$stageQuery = implode('&', array_map(fn($c) => 'stages[]=' . rawurlencode($c), $prefs['stage_codes']));

$state = [];
$now   = time();
$total = null;
$pagesRead = 0;
$stoppedEarly = null;   // null | 'time_budget' | 'page_limit' | 'leap_error'
$reachedEnd   = false;
$t0 = microtime(true);

/** One page failed: stop on page 1 (nothing to dial), else dial what we have. */
$pageFailed = function (int $page, int $code, $json, array $info) use ($leapFail, $cidHash, &$stoppedEarly): void {
  if ($page === 1) $leapFail('leads', $code, $json, $info);
  $fail = describe_api_failure($info, $json);
  api_log('leapcrm_stage_launch.stopped_early', [
    'client_id_hash' => $cidHash, 'page' => $page, 'status' => $fail['status'],
    'provider_msg' => $fail['message'], 'curl_error' => $fail['curl_error'],
  ]);
  $stoppedEarly = 'leap_error';
};

if ($onlyFlagId > 0) {
  // ---------------------------------------------------------------------------
  // "Only leads with flag X": Leap's /jobs can't filter by a CUSTOMER flag, but
  // /customers can filter by flag AND stage and include each customer's jobs.
  // One or two requests instead of reading up to 2,000 jobs (pilot, 2026-12-08:
  // the job scan took 30-40s for a flag few leads have). Gather every page,
  // then order by the job's creation time (newest first) before selecting.
  // ---------------------------------------------------------------------------
  $include = 'includes[]=jobs&includes[]=phones&includes[]=flags&includes[]=address';
  $customers = [];
  for ($page = 1; $page <= LEAPCRM_FLAG_MAX_PAGES; $page++) {
    if ($page > 1 && (microtime(true) - $t0) > LEAPCRM_SCAN_BUDGET_S) { $stoppedEarly = 'time_budget'; break; }
    [$cCode, $cJson, , $cInfo] = leapcrm_api_get_json_retry($apiKey, "customers?{$stageQuery}&flag_ids[]={$onlyFlagId}&{$include}&limit=100&page={$page}", 20);
    if ($cCode < 200 || $cCode >= 300 || !is_array($cJson['data'] ?? null)) { $pageFailed($page, $cCode, $cJson, $cInfo); break; }
    $pagesRead++;
    $pg = $cJson['meta']['pagination'] ?? [];
    if ($total === null) $total = isset($pg['total']) ? (int)$pg['total'] : null;
    foreach ($cJson['data'] as $cust) $customers[] = $cust;
    $lastPage = (int)($pg['total_pages'] ?? 0);
    if (!$cJson['data'] || ($lastPage > 0 && $page >= $lastPage)) { $reachedEnd = true; break; }
  }
  // Drop lost jobs (the customer search includes them; /jobs doesn't), BEFORE
  // picking each customer's newest job in the stage. Ask newest jobs first so a
  // cut-off keeps the newest leads. A customer with any job Leap didn't get to
  // confirm is left out (not dialed, not counted as lost).
  $stageJobs = [];   // job id => created_at
  foreach ($customers as $cust) {
    $ids = leapcrm_customer_stage_job_ids($cust, $prefs['stage_codes']);
    foreach (($cust['jobs']['data'] ?? $cust['jobs'] ?? []) as $j) {
      if (is_array($j) && in_array((string)($j['id'] ?? ''), $ids, true)) $stageJobs[(string)$j['id']] = (string)($j['created_at'] ?? '');
    }
  }
  arsort($stageJobs, SORT_STRING);
  $check = leapcrm_active_job_ids(
    fn(string $p) => leapcrm_api_get_json_retry($apiKey, $p, 20),
    array_keys($stageJobs),
    $t0 + LEAPCRM_SCAN_BUDGET_S + LEAPCRM_ACTIVE_CHECK_EXTRA_S
  );
  if ($check['stopped'] !== null) {
    $fail = $check['fail'] ? describe_api_failure($check['fail'][2], $check['fail'][1]) : null;
    api_log('leapcrm_stage_launch.active_check_stopped', [
      'client_id_hash' => $cidHash, 'reason' => $check['stopped'],
      'jobs' => count($stageJobs), 'checked' => count($check['checked']),
      'status' => $fail['status'] ?? null, 'provider_msg' => $fail['message'] ?? null, 'curl_error' => $fail['curl_error'] ?? null,
    ]);
    if (!$check['checked']) {
      // Nothing confirmed: dial nobody rather than possibly-lost leads.
      api_error('Could not confirm with Leap which of these leads are still active (not lost). Please try again in a minute.', 'upstream_error', 502);
    }
    $stoppedEarly = $check['stopped'];
  }
  $rows = [];
  $lostSkipped = 0;   // customers whose only jobs in the stage are lost
  foreach ($customers as $cust) {
    $ids = leapcrm_customer_stage_job_ids($cust, $prefs['stage_codes']);
    if (array_diff($ids, array_keys($check['checked']))) continue;   // not confirmed
    $row = leapcrm_customer_job_row($cust, $prefs['stage_codes'], $check['active']);
    if ($row !== null) { $rows[] = $row; continue; }
    if ($ids) $lostSkipped++;
  }
  usort($rows, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
  leapcrm_select_jobs($rows, $filters, $calls, $now, $state, $maxLeads);
  $state['counts']['lost_job'] = $lostSkipped;
  $state['counts']['scanned'] = ($state['counts']['scanned'] ?? 0) + $lostSkipped;   // lost ones were read too
  if ($stoppedEarly === null && !$reachedEnd) $stoppedEarly = 'page_limit';
} else {
  // ---------------------------------------------------------------------------
  // Read jobs newest first (Leap ignores sort params; newest-created is its
  // only order), page by page, until $maxLeads are selected, the stage runs
  // out, or the time budget is spent.
  // ---------------------------------------------------------------------------
  $include = 'includes[]=customer.flags&includes[]=customer.phones&includes[]=address';
  for ($page = 1; $page <= LEAPCRM_MAX_PAGES; $page++) {
    if ($page > 1 && (microtime(true) - $t0) > LEAPCRM_SCAN_BUDGET_S) { $stoppedEarly = 'time_budget'; break; }
    [$jCode, $jJson, , $jInfo] = leapcrm_api_get_json_retry($apiKey, "jobs?{$stageQuery}&{$include}&limit=100&page={$page}", 20);
    if ($jCode < 200 || $jCode >= 300 || !is_array($jJson['data'] ?? null)) { $pageFailed($page, $jCode, $jJson, $jInfo); break; }
    $pagesRead++;
    $pg = $jJson['meta']['pagination'] ?? [];
    if ($total === null) $total = isset($pg['total']) ? (int)$pg['total'] : null;

    leapcrm_select_jobs($jJson['data'], $filters, $calls, $now, $state, $maxLeads);

    if (count($state['selected'] ?? []) >= $maxLeads) break;
    $lastPage = (int)($pg['total_pages'] ?? 0);
    if (!$jJson['data'] || ($lastPage > 0 && $page >= $lastPage)) { $reachedEnd = true; break; }
  }
  if ($stoppedEarly === null && !$reachedEnd && count($state['selected'] ?? []) < $maxLeads) {
    $stoppedEarly = 'page_limit';
  }
}
$selected = $state['selected'] ?? [];
if (count($selected) >= $maxLeads && $stoppedEarly === 'page_limit') $stoppedEarly = null;

$counts = $state['counts'] ?? [];
$counts['selected'] = count($selected);

$stageNames = [];
foreach ($stages as $s) {
  if (in_array($s['code'], $prefs['stage_codes'], true)) $stageNames[] = $s['name'];
}

api_log('leapcrm_stage_launch.selected', [
  'client_id_hash'  => $cidHash,
  'dry_run'         => $dryRun,
  'stages'          => count($prefs['stage_codes']),
  'total_in_stages' => $total,
  'pages_read'      => $pagesRead,
  'stopped_early'   => $stoppedEarly,
  'fetch_ms'        => (int) round((microtime(true) - $t0) * 1000),
  'counts'          => $counts,
  'only_flag'       => $onlyFlagId > 0,
  'max_leads'       => $maxLeads,
  'excluded_flags'  => count($filters['exclude_flag_ids']),
  'cooldown_s'      => $filters['cooldown_seconds'],
  'max_attempts'    => $filters['max_attempts'],
  'owner_type'      => $owner[0],
]);

if ($dryRun) {
  api_ok_flat([
    'dry_run'         => true,
    'stage_codes'     => $prefs['stage_codes'],
    'stage_names'     => $stageNames,
    'total_in_stages' => $total,
    'pages_read'      => $pagesRead,
    'stopped_early'   => $stoppedEarly,
    'selected'        => $counts['selected'],
    'counts'          => $counts,
  ]);
}

if (!$selected) {
  // Nobody found, but we didn't read the whole stage: say so, rather than
  // claiming the stage has no one to call.
  if ($stoppedEarly === 'leap_error' || $stoppedEarly === 'time_budget') {
    api_error('Leap stopped answering before we found any leads to dial. Please try again in a minute.', 'incomplete_scan', 503, [
      'counts' => $counts, 'stopped_early' => $stoppedEarly,
    ]);
  }
  if ($stoppedEarly === 'page_limit') {
    api_error('The newest ' . ($pagesRead * 100) . ' leads in that stage were all excluded (flags, no phone, or called recently). ' . leapcrm_empty_reason($counts), 'bad_request', 400, [
      'counts' => $counts, 'stopped_early' => $stoppedEarly,
    ]);
  }
  api_error(leapcrm_empty_reason($counts), 'bad_request', 400, [
    'counts' => $counts,
  ]);
}

// -----------------------------------------------------------------------------
// Normalize into PhoneBurner dialsession payload
// -----------------------------------------------------------------------------
$session_token = bin2hex(random_bytes(16));
$context     = is_array($data['context'] ?? null) ? $data['context'] : [];
$sourceUrl   = (string)($context['url'] ?? '');
// Follow-me opens jobs on the Leap address the rep launched from.
$appBase     = leapcrm_app_base($sourceUrl);
$sourceLabel = (string)($context['title'] ?? '');

$pbContacts   = [];
$contacts_map = [];

foreach ($selected as $c) {
  $jobId     = $c['job_id'];
  $recordUrl = leapcrm_record_url($c['customer_id'], $jobId, $appBase);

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
  $pbContact += pb_address_fields($c['address'] ?? null);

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

$payload = [
  'name'        => 'Leap – ' . (implode(', ', $stageNames) ?: 'stage') . ' – ' . gmdate('c'),
  'contacts'    => $pbContacts,
  'preset_id'   => null,
  'custom_data' => [
    'client_id_hash' => substr(hash('sha256', (string)$client_id), 0, 12),
    'source'    => 'leapcrm-stage',
    'crm_name'  => 'leapcrm',
  ],
  'callbacks'    => $callbacks,
  'webhook_meta' => [
    'session_token' => $session_token,
    'client_id_hash'     => substr(hash('sha256', (string)$client_id), 0, 12),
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
  // What each call result does in Leap, resolved now against the account's
  // stages and flags so the call logger needs no extra Leap calls.
  'leapcrm_rules'   => leapcrm_result_rules_normalize($saved['result_rules'] ?? null, $stages, $flags),
  'leapcrm_task_user_id' => $prefs['task_user_id'],
  'leapcrm_dnc_flag_id'  => $prefs['dnc_flag_id'],
  // Flag names, for the "please add it by hand" note if a flag write fails.
  'leapcrm_flag_titles'  => array_column($flags, 'title', 'id'),
];

save_session_state($session_token, $sessionState);

$tempCode = temp_code_store($session_token, 300);

// Leads read but not dialed, for any reason (not counting repeats of a job
// we'd already seen on an earlier page).
$skipped = 0;
foreach (['duplicate_customer', 'flags_unknown', 'excluded_flag', 'not_test_flag', 'no_phone', 'called_recently', 'attempts_reached', 'marked_dnc', 'lost_job'] as $k) {
  $skipped += (int)($counts[$k] ?? 0);
}

api_ok_flat([
  'session_token'   => $session_token,
  'temp_code'       => $tempCode,
  'dialsession_url' => $launch_url,
  'launch_url'      => $launch_url . (strpos($launch_url, '?') !== false ? '&' : '?') . 'code=' . urlencode($tempCode),
  'contacts_sent'   => count($pbContacts),
  'skipped'         => $skipped,
  'counts'          => $counts,
  'stage_names'     => $stageNames,
  'stopped_early'   => $stoppedEarly,
  'pb_ms'           => $pb_ms,
]);
