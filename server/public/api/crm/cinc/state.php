<?php
// server/public/api/crm/cinc/state.php
//
// Is the CINC site the popup is on connected? (GH #307)
// Body: { client_id, host }. A CINC connection belongs to the SITE (a broker
// connects once for all its agents), so this answers for the host, plus
// whether this PhoneBurner user is the one who connected it (who may
// disconnect). Never returns tokens.
//
// Only answers for a browser with PhoneBurner connected, and is rate limited
// per IP. Any PhoneBurner account can still ask about any host, so it says
// nothing beyond connected / not (no who, no when). Launch and logging (later
// PRs) must check the caller is an agent ON the site before using its token.
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/cinc_helpers.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 60);
rate_limit_or_fail(rate_limit_ip_key(), 120);

$pbReady = (bool)load_pb_token($client_id);
$host    = cinc_normalize_host($data['host'] ?? null);

$out = [
    'pb_ready'         => $pbReady,
    'cinc_ready'       => false,
    'needs_reconnect'  => false,
    'connected_by_you' => false,
    'site_host'        => null,
    // Connected, but the last refresh failed (CINC down, or our config):
    // agents can't dial until it recovers. Shown, not hidden.
    'refresh_failing'  => false,
];

if ($pbReady && $host !== null) {
    $tokens = load_cinc_site_tokens(cinc_site_key($host));
    if (is_array($tokens) && !empty($tokens['refresh_token'])) {
        $memberUserId = resolve_member_user_id_for_client($client_id);
        $out['needs_reconnect']  = !empty($tokens['needs_reconnect']);
        $out['cinc_ready']       = !$out['needs_reconnect'];
        $out['connected_by_you'] = $memberUserId !== null
            && (string)$memberUserId === (string)($tokens['connected_by']['member_user_id'] ?? '');
        $out['site_host']        = $tokens['site_host'] ?? $host;
        $out['refresh_failing']  = !empty($tokens['last_refresh_error']);
    }
}

api_log('cinc_state.ok', [
    'client_id_hash'  => substr(hash('sha256', (string)$client_id), 0, 12),
    'pb_ready'        => $pbReady,
    'has_host'        => $host !== null,
    'site_key'        => $host !== null ? substr(cinc_site_key($host), 0, 12) : null,
    'cinc_ready'      => $out['cinc_ready'],
    'needs_reconnect' => $out['needs_reconnect'],
    'refresh_failing' => $out['refresh_failing'],
]);

api_ok_flat($out);
