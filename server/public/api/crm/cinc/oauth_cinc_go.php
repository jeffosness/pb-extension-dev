<?php
// server/public/api/crm/cinc/oauth_cinc_go.php
//
// Hand-off page between the extension and CINC's sign-in (GH #307).
//
// Why it exists: when the extension opened CINC's authorize URL directly
// (chrome.tabs.create), CINC's consent page answered 400 after Allow every
// time; the SAME URL opened by the user (pasted, or clicked from another app)
// worked every time (sandbox, 2026-12-22). So the extension opens this page
// instead, and the broker's own click on our button starts CINC's sign-in like
// any "Sign in with ..." link on a website.
//
// Not an open redirect: it only ever links to CINC's authorize endpoint, built
// here from our own client id and redirect URI. The only inputs are the
// one-time state (must be a live, unused CINC state; redeemed for real at
// finish) and the `domain` pre-fill (canonical host or nothing). The page
// names the PhoneBurner account that started the connect (masked), so a
// broker who was sent someone else's link can tell.
//
// GET ?state=<32 hex>&domain=<host>   HTML page, no JSON.

define('PB_BOOTSTRAP_NO_JSON', true);
require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/cinc_helpers.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");

rate_limit_or_fail(rate_limit_ip_key(), 30);

$state  = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
$domain = cinc_normalize_host($_GET['domain'] ?? null);
list($cincClientId) = cinc_client_credentials();
$redirect = cinc_redirect_uri();

function cinc_go_page(string $title, string $bodyHtml, int $status = 200): void {
    http_response_code($status);
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title></head>'
        . '<body style="font-family:system-ui,sans-serif;max-width:560px;margin:48px auto;padding:0 16px;line-height:1.5;">'
        . '<h3>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h3>' . $bodyHtml . '</body></html>';
    exit;
}

/**
 * Look at (never consume) a CINC OAuth state: is it a live, unused CINC state?
 * Returns the client_id it was issued to, or null. finish still redeems it for
 * real (oauth_state_consume); this only keeps the page from rendering a
 * convincing "Connect CINC" screen for a made-up or expired code.
 */
function cinc_go_peek_state(string $state): ?string {
    if (!preg_match('/^[a-f0-9]{32}$/', $state)) return null;
    $raw = @file_get_contents(temp_code_file_path($state));
    $data = $raw ? json_decode($raw, true) : null;
    if (!is_array($data) || ($data['purpose'] ?? '') !== 'oauth:cinc') return null;
    if ((int)($data['expires_at'] ?? 0) < time()) return null;
    $cid = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($data['client_id'] ?? ''));
    return $cid !== '' ? $cid : null;
}

/** "j***@brokerage.com" for the PhoneBurner account that started the connect. */
function cinc_go_masked_pb_email(string $clientId): ?string {
    $member = resolve_member_user_id_for_client($clientId);
    if (!$member) return null;
    $e = load_user_settings($member)['profile']['email_address'] ?? null;
    if (!is_string($e) || strpos($e, '@') === false) return null;
    list($local, $dom) = explode('@', strtolower(trim($e)), 2);
    return substr($local, 0, 1) . '***@' . $dom;
}

$startedBy = cinc_go_peek_state($state);
if ($startedBy === null || !$cincClientId || !$redirect) {
    api_log('cinc_oauth_go.reject', [
        'state_ok'    => $startedBy !== null,
        'configured'  => (bool)($cincClientId && $redirect),
    ]);
    cinc_go_page('CINC connection link expired',
        '<p>Close this tab, then click "Connect CINC" in the PhoneBurner extension again.</p>', 400);
}

$params = [
    'client_id'     => $cincClientId,
    'response_type' => 'code',
    'redirect_uri'  => $redirect,
    'scope'         => CINC_SCOPES,
    'state'         => $state,
];
if ($domain !== null) $params['domain'] = $domain;
$authUrl = CINC_AUTH_BASE . 'authorize?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

api_log('cinc_oauth_go.shown', ['has_domain' => $domain !== null]);

$site = $domain !== null ? ' for <strong>' . htmlspecialchars($domain, ENT_QUOTES, 'UTF-8') . '</strong>' : '';
$masked = cinc_go_masked_pb_email($startedBy);
$who = $masked !== null
    ? '<p>This connects CINC to the PhoneBurner account <strong>' . htmlspecialchars($masked, ENT_QUOTES, 'UTF-8') . '</strong>. '
      . 'If that isn\'t you or your team, close this tab.</p>'
    : '';
cinc_go_page('Connect CINC to PhoneBurner',
    '<p>Sign in to CINC' . $site . ' as a broker or the site owner and approve PhoneBurner. '
    . 'You connect once; every agent on your CINC site can then dial from it.</p>'
    . $who
    . '<p><a href="' . htmlspecialchars($authUrl, ENT_QUOTES, 'UTF-8') . '" '
    . 'style="display:inline-block;background:#1f4b7a;color:#fff;padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:600;">'
    . 'Continue to CINC sign-in</a></p>'
    . '<p style="color:#666;font-size:14px;">This link only works for a few minutes. If it expires, click "Connect CINC" in the extension again.</p>');
