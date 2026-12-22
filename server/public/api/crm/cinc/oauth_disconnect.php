<?php
// server/public/api/crm/cinc/oauth_disconnect.php
//
// Disconnects a CINC SITE (GH #307). Body: { client_id, host }.
// The connection is shared by every agent on the site, so only the PhoneBurner
// user who connected it may remove it. (Another broker can still replace it by
// connecting again, which CINC itself authorizes.) Runs under the site lock so
// an in-flight refresh can't write the tokens back.
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/cinc_helpers.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 30);
rate_limit_or_fail(rate_limit_ip_key(), 30);

$cidHash = substr(hash('sha256', (string)$client_id), 0, 12);
$host    = cinc_normalize_host($data['host'] ?? null);
if ($host === null) {
    api_error('Open your CINC site, then disconnect from there.', 'bad_request', 400);
}

// PAT check first: it's a single file read, and it stops a random client_id
// from triggering the member resolver's user_settings scan.
if (!load_pb_token($client_id)) {
    api_error('Connect PhoneBurner first.', 'pb_not_connected', 400);
}
$memberUserId = resolve_member_user_id_for_client($client_id);
if (!$memberUserId) {
    api_error('Connect PhoneBurner first.', 'pb_not_connected', 400);
}

$siteKey = cinc_site_key($host);
try {
  $result = cinc_with_site_lock($siteKey, function () use ($siteKey, $memberUserId) {
    $tokens = load_cinc_site_tokens($siteKey);
    if (!is_array($tokens)) return 'not_connected';
    if ((string)($tokens['connected_by']['member_user_id'] ?? '') !== (string)$memberUserId) {
        return 'not_owner';
    }
    clear_cinc_site_tokens($siteKey);
    return 'ok';
  });
} catch (\RuntimeException $e) {
    $result = 'lock_unavailable';
}

api_log('cinc_disconnect.' . $result, [
    'client_id_hash' => $cidHash,
    'site_key'       => substr($siteKey, 0, 12),
]);

if ($result === 'lock_unavailable') {
    api_error('CINC is busy for this site. Please try again in a moment.', 'busy', 503);
}
if ($result === 'not_owner') {
    api_error('Only the person who connected CINC for this site can disconnect it.', 'forbidden', 403);
}

api_ok_flat([
    'provider'     => 'cinc',
    'disconnected' => $result === 'ok',
]);
