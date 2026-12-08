<?php
// server/public/api/crm/leapcrm/leapcrm_options.php
//
// What the Leap settings + launch screen needs (GH #292): the account's
// workflow stages and customer flags (every page), and this user's saved Leap
// settings with defaults filled in (see leapcrm_prefs_normalize). Settings are
// SAVED through the shared api/core/user_settings_save.php
// (crm_preferences.leapcrm), like the other providers' preferences.
//
// prefs.missing_stage_codes / prefs.missing_flag_ids list saved choices that
// no longer exist in Leap, so the screen can ask the user to fix them (the
// launch refuses until they do).
//
// Accepts: { client_id }
// Returns: { ok, stages: [...], flags: [...], users: [...], prefs: {...} }
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/leapcrm_helpers.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 20);
$cidHash   = substr(hash('sha256', (string)$client_id), 0, 12);

$leapTokens = load_leapcrm_tokens($client_id);
$apiKey     = is_array($leapTokens) ? (string)($leapTokens['api_key'] ?? '') : '';
if ($apiKey === '') {
  api_error('Leap is not connected. Paste your Leap API key first.', 'unauthorized', 401);
}

$t0 = microtime(true);
$lists = [
  'stages' => leapcrm_api_get_all($apiKey, 'workflow/stages'),
  'flags'  => leapcrm_api_get_all($apiKey, 'flags?flag_for=customer'),
  'users'  => leapcrm_api_get_all($apiKey, 'company/users'),
];
$ms = (int) round((microtime(true) - $t0) * 1000);

foreach ($lists as $what => [$code, $items, $json, $info]) {
  if ($items !== null) continue;
  $fail = describe_api_failure($info, $json);
  api_log('leapcrm_options.error', [
    'client_id_hash' => $cidHash,
    'what'           => $what,
    'status'         => $fail['status'],
    'ms'             => $ms,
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
    api_error('Leap is rate-limiting requests right now. Wait a minute and try again.', 'rate_limited', 429);
  }
  api_error('Could not load your Leap ' . $what . '. Please try again.', 'upstream_error', 502, ['provider_msg' => $fail['message']]);
}

$stages = leapcrm_stage_options($lists['stages'][1]);
$flags  = leapcrm_flag_options($lists['flags'][1]);
$users  = leapcrm_user_options($lists['users'][1]);

$member_user_id = resolve_member_user_id_for_client($client_id);
$settings = $member_user_id ? load_user_settings($member_user_id) : null;
$saved    = is_array($settings) ? ($settings['crm_preferences']['leapcrm'] ?? []) : [];
$prefs    = leapcrm_prefs_normalize($saved, $stages, $flags);
if ($prefs['task_user_id'] && !in_array($prefs['task_user_id'], array_column($users, 'id'), true)) {
  $prefs['task_user_missing'] = true;   // saved assignee left the company
}
// What each call result does, with defaults filled in, for the settings screen.
$prefs['result_rules'] = leapcrm_result_rules_normalize($saved['result_rules'] ?? null, $stages, $flags);

api_log('leapcrm_options.ok', [
  'client_id_hash' => $cidHash,
  'stages'         => count($stages),
  'flags'          => count($flags),
  'missing_saved'  => count($prefs['missing_stage_codes']) + count($prefs['missing_flag_ids']),
  'ms'             => $ms,
]);

api_ok_flat([
  'stages' => $stages,
  'flags'  => $flags,
  'users'  => $users,
  'prefs'  => $prefs,
  // "How many leads" choices (server-driven: change here, no release needed).
  'lead_limits' => LEAPCRM_LEAD_LIMITS,
]);
