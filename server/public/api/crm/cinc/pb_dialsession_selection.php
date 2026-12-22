<?php
// server/public/api/crm/cinc/pb_dialsession_selection.php
//
// Creates a PhoneBurner dial session from CINC lead ids the rep selected on
// their CINC leads page (GH #307). Body:
//   { client_id, host, lead_ids: [...], context: { url, title } }
//
// The CINC connection belongs to the SITE (a broker connected it once), so
// this reads that site's shared token. Who may launch (Jeff, 2026-12-22):
// any PhoneBurner user, for the lead ids they send. Lead ids are long random
// values a rep only gets by seeing them in CINC, and there is deliberately NO
// endpoint that lists a site's leads, so this cannot be used to browse a
// brokerage. A PhoneBurner-team check is a planned backstop (#307).
//
// Each lead is read from CINC (GET site/leads/{id}): names, phones, email,
// address and labels. Leads with a do-not-call label, no phone, or in the
// trash are skipped and counted. crm_name = 'cinc' (permanent); the
// contacts_map key is the CINC lead id, the same crm_id sent to PhoneBurner.

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/cinc_helpers.php';

const CINC_LAUNCH_MAX = 100;

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 20);
rate_limit_or_fail(rate_limit_ip_key(), 40);
$cidHash = substr(hash('sha256', (string)$client_id), 0, 12);

$pat = load_pb_token($client_id);
if (!$pat) {
  api_error('Connect PhoneBurner first (Settings).', 'unauthorized', 401);
}
$member_user_id = resolve_member_user_id_for_client($client_id);

$host = cinc_normalize_host($data['host'] ?? null);
if ($host === null) {
  api_error('Open your CINC leads page, then launch.', 'bad_request', 400);
}
$siteKey = cinc_site_key($host);

$leadIds = $data['lead_ids'] ?? [];
if (!is_array($leadIds)) $leadIds = [];
$leadIds = array_values(array_unique(array_filter(array_map(function ($id) {
  $id = trim((string)$id);
  return preg_match('/^[A-Za-z0-9]{6,64}$/', $id) ? $id : '';
}, $leadIds))));
if (!$leadIds) {
  api_error('No leads selected. Check the leads you want to call.', 'bad_request', 400);
}
$truncated = count($leadIds) > CINC_LAUNCH_MAX;
if ($truncated) $leadIds = array_slice($leadIds, 0, CINC_LAUNCH_MAX);

// -----------------------------------------------------------------------------
// The site's shared CINC token
// -----------------------------------------------------------------------------
$site = load_cinc_site_tokens($siteKey);
$why  = null;
$token = cinc_get_access_token($siteKey, $why);
if ($token === null) {
  api_log('cinc_launch.reject.no_token', ['client_id_hash' => $cidHash, 'site_key' => substr($siteKey, 0, 12), 'reason' => $why]);
  $msg = [
    'not_connected'    => 'CINC isn\'t connected for this site yet. A broker or the site owner connects it once from the extension.',
    'needs_reconnect'  => 'CINC needs to be reconnected for this site. A broker or the site owner can reconnect it from the extension.',
    'refresh_rejected' => 'CINC needs to be reconnected for this site. A broker or the site owner can reconnect it from the extension.',
  ][$why] ?? 'PhoneBurner is having trouble reaching CINC right now. Try again in a few minutes.';
  api_error($msg, 'cinc_unavailable', in_array($why, ['not_connected', 'needs_reconnect', 'refresh_rejected'], true) ? 409 : 503);
}
$authStyle = is_array($site) && ($site['auth_style'] ?? '') === 'bearer' ? 'bearer' : 'bare';

// -----------------------------------------------------------------------------
// Read each lead from CINC
// -----------------------------------------------------------------------------
$paths = [];
foreach ($leadIds as $id) $paths[$id] = 'site/leads/' . $id;
$t0 = microtime(true);
$fetched = cinc_get_json_multi($token, array_values($paths), $authStyle);
$fetchMs = (int)round((microtime(true) - $t0) * 1000);

$counts = ['selected' => count($leadIds), 'fetched' => 0, 'fetch_failed' => 0,
           'dnc' => 0, 'no_phone' => 0, 'trash' => 0, 'bad_lead' => 0];
$leads = [];
$captured = false;
$loggedFailure = false;
foreach ($leadIds as $id) {
  list($code, $json, $info) = $fetched[$paths[$id]] ?? [0, null, ['curl_error' => 'not_fetched']];
  if ($code !== 200) {
    $counts['fetch_failed']++;
    if (!$loggedFailure) { // first failure only: no log spam during an outage
      cinc_log_failure('cinc_launch.lead_fetch_failed', $info, $json, ['client_id_hash' => $cidHash, 'site_key' => substr($siteKey, 0, 12)]);
      $loggedFailure = true;
    }
    continue;
  }
  $counts['fetched']++;
  if (!$captured) { pb_dev_payload_capture('cinc_site_lead', $json); $captured = true; }
  $n = cinc_normalize_lead(cinc_lead_from_response($json));
  if (isset($n['skip'])) { $counts[$n['skip']]++; continue; }
  $leads[] = $n['ok'];
}

api_log('cinc_launch.fetched', [
  'client_id_hash' => $cidHash,
  'site_key'       => substr($siteKey, 0, 12),
  'counts'         => $counts,
  'truncated'      => $truncated,
  'fetch_ms'       => $fetchMs,
]);

if (!$leads) {
  $why = $counts['fetch_failed'] === $counts['selected']
    ? 'PhoneBurner couldn\'t read these leads from CINC. Try again in a moment.'
    : 'None of the selected leads can be dialed (do-not-call, no phone number, or in the trash).';
  api_error($why, 'bad_request', 400, ['counts' => $counts]);
}

// -----------------------------------------------------------------------------
// Build the PhoneBurner session
// -----------------------------------------------------------------------------
// Follow-me opens each lead on the rep's own CINC host (www. or not), but only
// if that host IS this connected site; otherwise the site host CINC reported.
$siteHost = is_array($site) && is_string($site['site_host'] ?? null) ? $site['site_host'] : $host;
$sourceUrl = (string)($data['context']['url'] ?? '');
$pageHost = strtolower((string)(parse_url($sourceUrl, PHP_URL_HOST) ?? ''));
$navHost = ($pageHost !== '' && cinc_normalize_host($pageHost) === $siteHost) ? $pageHost : $siteHost;

$session_token = bin2hex(random_bytes(16));
$pbContacts = [];
$contacts_map = [];
foreach ($leads as $l) {
  $pbContact = [
    'first_name'        => $l['first_name'],
    'last_name'         => $l['last_name'],
    'phone'             => $l['phone'],
    'email'             => $l['email'] !== '' ? $l['email'] : null,
    'external_id'       => $l['id'],
    'external_crm_data' => [['crm_id' => $l['id'], 'crm_name' => 'cinc']],
  ];
  if ($l['additional']) $pbContact['additional_phone'] = $l['additional'];
  $pbContact += pb_address_fields($l['address']);
  $pbContacts[] = $pbContact;

  // contacts_map key MUST equal the crm_id sent to PhoneBurner.
  $contacts_map[$l['id']] = [
    'name'           => trim($l['first_name'] . ' ' . $l['last_name']),
    'first_name'     => $l['first_name'],
    'last_name'      => $l['last_name'],
    'phone'          => $l['phone'],
    'email'          => $l['email'],
    'source_url'     => $sourceUrl !== '' ? $sourceUrl : null,
    'source_label'   => (string)($data['context']['title'] ?? '') ?: null,
    'crm_name'       => 'cinc',
    'crm_identifier' => $l['id'],
    'record_url'     => 'https://' . $navHost . '/dashboard/spa#leads/details/' . rawurlencode($l['id']) . '/',
  ];
}

$base = rtrim(cfg()['BASE_URL'] ?? '', '/');
if ($base === '') api_error('Missing BASE_URL in config', 'server_error', 500);

$payload = [
  'name'        => 'CINC – ' . gmdate('c'),
  'contacts'    => $pbContacts,
  'preset_id'   => null,
  'custom_data' => ['client_id' => $client_id, 'source' => 'cinc-selection', 'crm_name' => 'cinc'],
  'callbacks'   => [
    ['callback_type' => 'api_contact_displayed', 'callback' => $base . '/webhooks/contact_displayed.php?s=' . urlencode($session_token)],
    ['callback_type' => 'api_calldone',          'callback' => $base . '/webhooks/call_done.php?s=' . urlencode($session_token)],
  ],
  'webhook_meta' => ['session_token' => $session_token, 'client_id' => $client_id, 'crm_name' => 'cinc'],
];

$pbResult = pb_dialsession_or_fail($pat, $payload, 'cinc_selection', [
  'client_id_hash' => $cidHash,
  'contact_count'  => count($pbContacts),
  'addr_sent'      => pb_count_contacts_with_addr($pbContacts),
]);
$resp = $pbResult['response'];

$launch_url = $resp['dialsessions']['redirect_url']
  ?? $resp['dialsession']['redirect_url']
  ?? $resp['dialsession']['launch_url']
  ?? $resp['redirect_url']
  ?? $resp['launch_url']
  ?? $resp['dialsession_url']
  ?? null;
if (!$launch_url) {
  api_log('cinc_launch.error.no_launch_url', [
    'client_id_hash' => $cidHash,
    'pb_http'        => $pbResult['pb_http'],
    'resp_keys'      => is_array($resp) ? array_slice(array_keys($resp), 0, 30) : null,
  ]);
  api_error('PhoneBurner response missing launch URL', 'pb_error', 502);
}

save_session_state($session_token, [
  'session_token'   => $session_token,
  'dialsession_id'  => $resp['dialsessions']['id'] ?? null,
  'dialsession_url' => $launch_url,
  'client_id'       => $client_id,
  'member_user_id'  => $member_user_id,
  'created_at'      => date('c'),
  'current'         => null,
  'last_call'       => null,
  'stats'           => ['total_calls' => 0, 'connected' => 0, 'appointments' => 0],
  'contacts_map'    => $contacts_map,
  'crm_name'        => 'cinc',
  'cinc_site_key'   => $siteKey,
]);

$tempCode = temp_code_store($session_token, 300);

api_ok_flat([
  'session_token'   => $session_token,
  'temp_code'       => $tempCode,
  'dialsession_url' => $launch_url,
  'launch_url'      => $launch_url . (strpos($launch_url, '?') !== false ? '&' : '?') . 'code=' . urlencode($tempCode),
  'contacts_sent'   => count($pbContacts),
  'skipped'         => $counts['selected'] - count($pbContacts),
  'counts'          => $counts,
  'truncated'       => $truncated,
  'pb_ms'           => $pbResult['pb_ms'],
]);
