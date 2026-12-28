<?php
// server/public/api/crm/agencyzoom/pb_dialsession_selection.php
//
// Launches a PhoneBurner dial session for a CONNECTED AgencyZoom rep (GH #277)
// from the leads the extension scanned on the Tasks list or Leads list. Same
// request shape as generic/dialsession_from_scan.php ({contacts[], context}),
// so background.js just picks this endpoint for AgencyZoom.
//
// What it adds over the scan: each lead's SECONDARY phone and address, fetched
// in bulk from the AgencyZoom API (az_fetch_leads_by_phones: one search per 50
// phones, not one call per lead; 120 calls/min limit). A lead the search
// doesn't return still dials from its scanned data, so the extra fetch can
// never make a launch fail.
//
// Not connected / needs reconnect → 409 agencyzoom_not_connected, and the
// extension falls back to the generic scan launch.
//
// The session matches what agencyzoom_call_logger.php needs: crm_name
// 'agencyzoom', contacts_map keyed by lead id, external_id = lead id, and the
// api_transcript callback.

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/agencyzoom_helpers.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 30);
$member_user_id = resolve_member_user_id_for_client($client_id);
$clientHash = substr(hash('sha256', (string)$client_id), 0, 12);

$reason = null;
$jwt = az_get_access_token((string)$client_id, $reason);
if ($jwt === null) {
  api_log('agencyzoom_selection.not_connected', ['client_id_hash' => $clientHash, 'reason' => $reason]);
  api_error('AgencyZoom is not connected', 'agencyzoom_not_connected', 409);
}

$pat = load_pb_token($client_id);
if (!$pat) {
  api_error('No PhoneBurner PAT saved for this client_id', 'unauthorized', 401);
}

$contactsIn = is_array($data['contacts'] ?? null) ? $data['contacts'] : [];
$context    = is_array($data['context'] ?? null) ? $data['context'] : [];

// Scanned rows keyed by lead id, in on-page order (dial order = page order).
$scanned = [];
foreach ($contactsIn as $c) {
  if (!is_array($c)) continue;
  $id = trim((string)($c['crm_identifier'] ?? ''));
  if (!ctype_digit($id) || isset($scanned[$id])) continue;
  $scanned[$id] = $c;
  if (count($scanned) >= 500) break; // parity with other providers
}
if (!$scanned) {
  api_error('No AgencyZoom leads found on this page', 'bad_request', 400);
}

$t0 = microtime(true);
$diag = [];
$leads = az_fetch_leads_by_phones($jwt, array_column(array_values($scanned), 'phone'), array_keys($scanned), $diag);
$fetchMs = (int)round((microtime(true) - $t0) * 1000);

$pbContacts = [];
$contacts_map = [];
$skipped = 0;
$withSecondary = 0;
foreach ($scanned as $leadId => $row) {
  $c = az_build_pb_contact((string)$leadId, $leads[(string)$leadId] ?? null, $row);
  if ($c === null) { $skipped++; continue; }
  $pbContact = $c['pb'];
  // Address: only the fields the CRM returned — see pb_address_fields() in utils.php.
  $pbContact += pb_address_fields($c['address'] ?? null);
  if (!empty($pbContact['additional_phone'])) $withSecondary++;
  $pbContacts[] = $pbContact;
  $contacts_map[(string)$leadId] = $c['map'];
}

api_log('agencyzoom_selection.fetched', [
  'client_id_hash' => $clientHash,
  'selected'       => count($scanned),
  'found_in_api'   => count($leads),
  'with_secondary' => $withSecondary,
  'az_calls'       => $diag['az_calls'] ?? 0,
  'fetch_ms'       => $fetchMs,
]);

if (!$pbContacts) {
  api_error('No dialable leads (no phone numbers)', 'bad_request', 400, ['skipped' => $skipped]);
}

$base = rtrim(cfg()['BASE_URL'] ?? '', '/');
if ($base === '') {
  api_error('Missing BASE_URL in config', 'server_error', 500);
}
$session_token = bin2hex(random_bytes(16));

$payload = [
  'name'        => 'AgencyZoom – ' . gmdate('c'),
  'contacts'    => $pbContacts,
  'preset_id'   => null,
  'custom_data' => [
    'client_id_hash' => substr(hash('sha256', (string)$client_id), 0, 12),
    'source'    => 'agencyzoom-selection',
    'crm_name'  => 'agencyzoom',
  ],
  'callbacks' => [
    ['callback_type' => 'api_contact_displayed', 'callback' => $base . '/webhooks/contact_displayed.php?s=' . urlencode($session_token)],
    ['callback_type' => 'api_calldone',          'callback' => $base . '/webhooks/call_done.php?s=' . urlencode($session_token)],
    // AI summary + transcript onto the logged task (agencyzoom_transcript_logger).
    ['callback_type' => 'api_transcript',        'callback' => $base . '/webhooks/transcript_done.php?s=' . urlencode($session_token)],
  ],
  'webhook_meta' => [
    'session_token' => $session_token,
    'client_id_hash'     => substr(hash('sha256', (string)$client_id), 0, 12),
    'crm_name'      => 'agencyzoom',
  ],
];

$pbResult = pb_dialsession_or_fail($pat, $payload, 'agencyzoom_selection', [
  'client_id_hash' => $clientHash,
  'contact_count'  => count($pbContacts),
  'addr_sent'      => pb_count_contacts_with_addr($pbContacts),
]);
$resp  = $pbResult['response'];
$pb_ms = $pbResult['pb_ms'];

$launch_url = $resp['dialsessions']['redirect_url'] ?? null;
if (!$launch_url) {
  api_log('agencyzoom_selection.error.no_launch_url', [
    'client_id_hash' => $clientHash,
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
  'crm_name'        => 'agencyzoom',
]);

$tempCode = temp_code_store($session_token, 300);

api_ok_flat([
  'session_token'   => $session_token,
  'temp_code'       => $tempCode,
  'dialsession_url' => $launch_url,
  'launch_url'      => $launch_url . (strpos($launch_url, '?') !== false ? '&' : '?') . 'code=' . urlencode($tempCode),
  'contacts_sent'   => count($pbContacts),
  'with_secondary'  => $withSecondary,
  'skipped'         => $skipped,
  'pb_ms'           => $pb_ms,
]);
