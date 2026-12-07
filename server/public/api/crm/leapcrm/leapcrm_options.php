<?php
// server/public/api/crm/leapcrm/leapcrm_options.php
//
// What the Leap settings + launch screen needs (GH #292): the account's
// workflow stages and customer flags, and this user's saved Leap settings
// with defaults filled in (see leapcrm_prefs_normalize). Settings are SAVED
// through the shared api/core/user_settings_save.php
// (crm_preferences.leapcrm), like the other providers' preferences.
//
// Accepts: { client_id }
// Returns: { ok, stages: [...], flags: [...], prefs: {...} }
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/leapcrm_helpers.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 30);

$leapTokens = load_leapcrm_tokens($client_id);
$apiKey     = is_array($leapTokens) ? (string)($leapTokens['api_key'] ?? '') : '';
if ($apiKey === '') {
  api_error('Leap is not connected. Paste your Leap API key first.', 'unauthorized', 401);
}

$t0 = microtime(true);
[$sCode, $sJson, , $sInfo] = leapcrm_api_get_json_retry($apiKey, 'workflow/stages?limit=100');
[$fCode, $fJson, , $fInfo] = leapcrm_api_get_json_retry($apiKey, 'flags?flag_for=customer&limit=100');
$ms = (int) round((microtime(true) - $t0) * 1000);

foreach ([['stages', $sCode, $sJson, $sInfo], ['flags', $fCode, $fJson, $fInfo]] as [$what, $code, $json, $info]) {
  if ($code >= 200 && $code < 300 && is_array($json['data'] ?? null)) continue;
  $fail = describe_api_failure($info, $json);
  api_log('leapcrm_options.error', [
    'client_id_hash' => substr(hash('sha256', (string)$client_id), 0, 12),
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
  api_error('Could not load your Leap ' . $what . '. Please try again.', 'upstream_error', 502, ['provider_msg' => $fail['message']]);
}

$stages = leapcrm_stage_options($sJson);
usort($stages, fn($a, $b) => [$a['workflow_id'], $a['position']] <=> [$b['workflow_id'], $b['position']]);
$flags = leapcrm_flag_options($fJson);

$member_user_id = resolve_member_user_id_for_client($client_id);
$settings = $member_user_id ? load_user_settings($member_user_id) : null;
$saved    = is_array($settings) ? ($settings['crm_preferences']['leapcrm'] ?? []) : [];

api_log('leapcrm_options.ok', [
  'client_id_hash' => substr(hash('sha256', (string)$client_id), 0, 12),
  'stages'         => count($stages),
  'flags'          => count($flags),
  'ms'             => $ms,
]);

api_ok_flat([
  'stages' => $stages,
  'flags'  => $flags,
  'prefs'  => leapcrm_prefs_normalize($saved, $stages, $flags),
]);
