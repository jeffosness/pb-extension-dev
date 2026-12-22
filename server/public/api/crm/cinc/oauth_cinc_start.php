<?php
// server/public/api/crm/cinc/oauth_cinc_start.php
//
// Builds the CINC authorize URL for the extension (GH #307). The extension
// opens auth_url in a new tab; a broker / site owner signs in and approves.
// The OAuth "state" is a one-time code that maps to the extension client_id
// server-side (oauth_state_create in utils.php), never the client_id itself.
//
// Body: { client_id, host? }  host = the CINC site the popup is on. It's only
// a convenience: it pre-fills CINC's login form (`domain`). Which site the
// connection belongs to is decided at finish from CINC's own site/me.
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/cinc_helpers.php';

$data = json_input();

$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 30);
// client_id is caller-chosen: also limit per IP, so rotating client_ids can't
// write unlimited OAuth state files.
rate_limit_or_fail(rate_limit_ip_key(), 20);

list($cincClientId) = cinc_client_credentials();
$redirect = cinc_redirect_uri();
if (!$cincClientId || !$redirect) {
    api_log('cinc_oauth_start.error.misconfigured', [
        'has_cinc_client_id' => (bool)$cincClientId,
        'has_base_url'       => (bool)$redirect,
    ]);
    api_error('CINC is not configured on the server', 'server_misconfig', 500);
}

// The connection is shared by the whole site, so record who made it: that
// needs a PhoneBurner login on this browser first.
if (!load_pb_token($client_id) || !resolve_member_user_id_for_client($client_id)) {
    api_error('Connect PhoneBurner first, then connect CINC.', 'pb_not_connected', 400);
}

try {
    $oauthState = oauth_state_create($client_id, 'cinc');
} catch (\InvalidArgumentException $e) {
    api_log('cinc_oauth_start.reject.bad_client_id', []);
    api_error('Invalid client_id', 'bad_request', 400);
} catch (\Throwable $e) {
    api_log('cinc_oauth_start.error.state_store', ['exception' => get_class($e)]);
    api_error('Unable to start CINC connect. Please try again.', 'server_error', 500);
}

$domain = cinc_normalize_host($data['host'] ?? null);

// The extension opens OUR hand-off page, not CINC directly: CINC's consent
// page rejects (400 after Allow) sign-ins in a tab the extension opened
// itself, but accepts the same URL reached by the user's own click. See
// oauth_cinc_go.php. It rebuilds the same authorize URL from these values.
$goQuery = ['state' => $oauthState];
if ($domain !== null) $goQuery['domain'] = $domain;
$url = rtrim((string)(cfg()['BASE_URL'] ?? ''), '/') . '/api/crm/cinc/oauth_cinc_go.php?'
    . http_build_query($goQuery, '', '&', PHP_QUERY_RFC3986);

api_log('cinc_oauth_start.ok', [
    'client_id_hash' => substr(hash('sha256', (string)$client_id), 0, 12),
    'has_domain'     => $domain !== null,
    // Same key finish logs for the site CINC reports, so a page-host vs
    // CINC-host mismatch shows up side by side.
    'domain_site_key' => $domain !== null ? substr(cinc_site_key($domain), 0, 12) : null,
]);

api_ok_flat([
    'auth_url' => $url,
]);
