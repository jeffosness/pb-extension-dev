<?php
// server/public/api/crm/cinc/pb_dialsession_selection.php
//
// Creates a PhoneBurner dial session from CINC lead ids the rep selected on
// their CINC leads page (GH #307). Body:
//   { client_id, host, lead_ids: [...], context: { url, title } }
//
// The CINC connection belongs to the SITE (a broker connected it once), so
// this reads that site's shared token. Who may launch (Jeff, 2026-12-28):
// the PhoneBurner user who connected the site, or one whose PhoneBurner login
// email is on the site's own domain (cinc_email_on_site). Reps are told to use
// their brokerage email. There is deliberately NO endpoint that lists a site's
// leads, so this can't be used to browse a brokerage; a PhoneBurner-account
// check is the planned next step before a second brokerage connects (#307).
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
  return cinc_is_lead_id($id) ? $id : '';
}, $leadIds))));
if (!$leadIds) {
  api_error('No leads selected. Check the leads you want to call.', 'bad_request', 400);
}
$truncated = count($leadIds) > CINC_LAUNCH_MAX;
if ($truncated) $leadIds = array_slice($leadIds, 0, CINC_LAUNCH_MAX);

// The whole site shares one CINC token (and CINC's rate limit for it), so cap
// launches per SITE too: one caller sending made-up ids can't drown out the
// brokerage's real agents.
rate_limit_or_fail('cinc_site_' . $siteKey, 30);

// -----------------------------------------------------------------------------
// The site's shared CINC token
// -----------------------------------------------------------------------------
$site = load_cinc_site_tokens($siteKey);

// Same-team check (see header).
if (is_array($site)) {
  $connector = (string)($site['connected_by']['member_user_id'] ?? '');
  // Ask PhoneBurner for the CURRENT email (the saved profile only refreshes
  // when a PAT is saved, so it can be stale in either direction).
  [$meInfo, $meBody] = pb_api_call($pat, 'GET', '/members/me');
  $me = ($meInfo && ($meInfo['http_code'] ?? 0) === 200) ? ($meBody['members']['members'] ?? null) : null;
  if (is_array($me)) {
    $pbEmail = (string)($me['email_address'] ?? '');
    $freshMember = (string)($me['member_user_id'] ?? $me['user_id'] ?? '');
    if ($freshMember !== '') {
      $member_user_id = $freshMember;
      save_user_profile($client_id, $freshMember, $me);
    }
  } else {
    // PhoneBurner didn't answer: fall back to the saved profile.
    $fail = describe_api_failure($meInfo, $meBody);
    api_log('cinc_launch.members_me_failed', ['client_id_hash' => $cidHash, 'status' => $fail['status'], 'provider_msg' => $fail['message']]);
    $pbEmail = $member_user_id ? (string)(load_user_settings($member_user_id)['profile']['email_address'] ?? '') : '';
  }
  $siteHost = (string)($site['site_host'] ?? $host);
  $allowed = ($member_user_id && $connector !== '' && (string)$member_user_id === $connector)
    || cinc_email_on_site($pbEmail, $siteHost);
  if (!$allowed) {
    api_log('cinc_launch.reject.not_on_site', [
      'client_id_hash' => $cidHash,
      'site_key'       => substr($siteKey, 0, 12),
      'has_email'      => $pbEmail !== '',
    ]);
    $domain = cinc_normalize_host($siteHost) ?? $host;
    api_error(
      "To dial this site's CINC leads, your PhoneBurner login needs your @{$domain} email address. "
      . "Ask your PhoneBurner admin to update your login email, then try again. If you have a separate "
      . "PhoneBurner login on that address, connect its Personal Access Token in Settings instead.",
      'cinc_not_on_site', 403
    );
  }
}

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

// Every lead 401: the access token was revoked before it expired. Refresh once
// and retry, rather than telling the rep to "try again" forever.
$all401 = true;
foreach ($fetched as [$code]) { if ($code !== 401) { $all401 = false; break; } }
if ($all401 && $fetched) {
  $token2 = cinc_get_access_token($siteKey, $why, true, false, 0);
  api_log('cinc_launch.retry_after_401', ['site_key' => substr($siteKey, 0, 12), 'refreshed' => $token2 !== null, 'reason' => $why]);
  if ($token2 !== null) $fetched = cinc_get_json_multi($token2, array_values($paths), $authStyle);
}
$fetchMs = (int)round((microtime(true) - $t0) * 1000);

$counts = ['selected' => count($leadIds), 'fetched' => 0, 'fetch_failed' => 0, 'not_found' => 0,
           'dnc' => 0, 'dnc_unknown' => 0, 'no_phone' => 0, 'trash' => 0, 'bad_lead' => 0,
           'automation_not_allowed' => 0];
$leads = [];
$captured = false;
$loggedFailure = false;
foreach ($leadIds as $id) {
  list($code, $json, $info) = $fetched[$paths[$id]] ?? [0, null, ['curl_error' => 'not_fetched']];
  if ($code !== 200) {
    $counts[$code === 404 ? 'not_found' : 'fetch_failed']++;
    if (!$loggedFailure) { // first failure only: no log spam during an outage
      cinc_log_failure('cinc_launch.lead_fetch_failed', $info, $json, ['client_id_hash' => $cidHash, 'site_key' => substr($siteKey, 0, 12)]);
      $loggedFailure = true;
    }
    continue;
  }
  $counts['fetched']++;
  $leadObj = cinc_lead_from_response($json);
  if (!$captured) {
    // Dev only: the single-lead shape, plus the label NAMES unmasked (broker-
    // defined tags, not lead data) so the do-not-call match can be checked
    // against what CINC really sends.
    pb_dev_payload_capture('cinc_site_lead', $json);
    if (cinc_is_dev_install() && is_array($leadObj)) {
      $names = [];
      foreach ((is_array($leadObj['labels'] ?? null) ? $leadObj['labels'] : []) as $lb) {
        $names[] = is_array($lb) ? ($lb['name'] ?? '?') : (is_string($lb) ? $lb : '?');
      }
      api_log('cinc_launch.dev_label_shape', [
        'has_labels_key' => array_key_exists('labels', $leadObj),
        'label_names'    => array_slice($names, 0, 20),
        'lead_keys'      => array_slice(array_keys($leadObj), 0, 30),
      ]);
    }
    $captured = true;
  }
  $n = cinc_normalize_lead($leadObj);
  if (isset($n['skip'])) { $counts[$n['skip']]++; continue; }
  if ($n['ok']['automation_allowed'] === false) $counts['automation_not_allowed']++;
  $leads[] = $n['ok'];
}

api_log('cinc_launch.fetched', [
  'client_id_hash' => $cidHash,
  'site_key'       => substr($siteKey, 0, 12),
  'counts'         => $counts,
  'truncated'      => $truncated,
  'fetch_ms'       => $fetchMs,
]);
// Mostly made-up ids: someone probing, not a rep who just checked rows.
if ($counts['not_found'] > 0 && $counts['not_found'] * 2 > $counts['selected']) {
  api_log('cinc_launch.suspicious_ids', ['client_id_hash' => $cidHash, 'site_key' => substr($siteKey, 0, 12), 'not_found' => $counts['not_found'], 'selected' => $counts['selected']]);
}

if (!$leads) {
  $failed = $counts['fetch_failed'] + $counts['not_found'];
  if ($failed === $counts['selected']) {
    api_error('PhoneBurner couldn\'t read these leads from CINC. Try again in a moment.', 'cinc_unavailable', 502, ['counts' => $counts]);
  }
  $reasons = [];
  if ($counts['dnc']) $reasons[] = $counts['dnc'] . ' marked do not call';
  if ($counts['dnc_unknown']) $reasons[] = $counts['dnc_unknown'] . ' whose do-not-call status couldn\'t be checked';
  if ($counts['no_phone']) $reasons[] = $counts['no_phone'] . ' with no phone number';
  if ($counts['trash']) $reasons[] = $counts['trash'] . ' in the trash';
  if ($failed) $reasons[] = $failed . ' CINC couldn\'t load';
  if ($counts['bad_lead']) $reasons[] = $counts['bad_lead'] . ' CINC returned in an unexpected format';
  api_error('None of the selected leads can be dialed: ' . implode(', ', $reasons) . '.', 'bad_request', 400, ['counts' => $counts]);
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
foreach ($leads as $c) {
  $pbContact = [
    'first_name'        => $c['first_name'],
    'last_name'         => $c['last_name'],
    'phone'             => $c['phone'],
    'email'             => $c['email'] !== '' ? $c['email'] : null,
    'external_id'       => $c['id'],
    'external_crm_data' => [['crm_id' => $c['id'], 'crm_name' => 'cinc']],
  ];
  if ($c['additional']) $pbContact['additional_phone'] = $c['additional']; // objects (see cinc_normalize_lead)
  // Address: only the fields the CRM returned — see pb_address_fields() in utils.php.
  $pbContact += pb_address_fields($c['address'] ?? null);
  $pbContacts[] = $pbContact;

  // contacts_map key MUST equal the crm_id sent to PhoneBurner.
  $contacts_map[$c['id']] = [
    'name'           => trim($c['first_name'] . ' ' . $c['last_name']),
    'first_name'     => $c['first_name'],
    'last_name'      => $c['last_name'],
    'phone'          => $c['phone'],
    'email'          => $c['email'],
    'source_url'     => $sourceUrl !== '' ? $sourceUrl : null,
    'source_label'   => (string)($data['context']['title'] ?? '') ?: null,
    'crm_name'       => 'cinc',
    'crm_identifier' => $c['id'],
    'record_url'     => 'https://' . $navHost . '/dashboard/spa#leads/details/' . rawurlencode($c['id']) . '/',
  ];
}

$base = rtrim(cfg()['BASE_URL'] ?? '', '/');
if ($base === '') api_error('Missing BASE_URL in config', 'server_error', 500);

$payload = [
  'name'        => 'CINC – ' . gmdate('c'),
  'contacts'    => $pbContacts,
  'preset_id'   => null,
  'custom_data' => ['client_id_hash' => substr(hash('sha256', (string)$client_id), 0, 12), 'source' => 'cinc-selection', 'crm_name' => 'cinc'],
  'callbacks'   => [
    ['callback_type' => 'api_contact_displayed', 'callback' => $base . '/webhooks/contact_displayed.php?s=' . urlencode($session_token)],
    ['callback_type' => 'api_calldone',          'callback' => $base . '/webhooks/call_done.php?s=' . urlencode($session_token)],
  ],
  'webhook_meta' => ['session_token' => $session_token, 'client_id_hash' => substr(hash('sha256', (string)$client_id), 0, 12), 'crm_name' => 'cinc'],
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
