<?php
// server/public/api/crm/cinc/state.php
//
// Is the CINC site the popup is on connected? (GH #307)
// Body: { client_id, host }. A CINC connection belongs to the SITE (a broker
// connects once for all its agents), so this answers for the host, plus
// whether this PhoneBurner user is the one who connected it (who may
// disconnect). Never returns tokens.
//
// Only answers for a browser with PhoneBurner connected, so it can't be used
// to probe which brokerages use the extension.
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/cinc_helpers.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 60);

$pbReady = (bool)load_pb_token($client_id);
$host    = cinc_normalize_host($data['host'] ?? null);

$out = [
    'pb_ready'         => $pbReady,
    'cinc_ready'       => false,
    'needs_reconnect'  => false,
    'connected_by_you' => false,
    'site_host'        => null,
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
    }
}

api_log('cinc_state.ok', [
    'client_id_hash'  => substr(hash('sha256', (string)$client_id), 0, 12),
    'pb_ready'        => $pbReady,
    'has_host'        => $host !== null,
    'cinc_ready'      => $out['cinc_ready'],
    'needs_reconnect' => $out['needs_reconnect'],
]);

api_ok_flat($out);
