<?php
// server/public/api/crm/cinc/oauth_cinc_finish.php
//
// CINC OAuth callback page (GH #307). CINC redirects the broker here with
// ?code=...&state=...
// - state is a one-time code from oauth_cinc_start.php, redeemed for the
//   client_id (and so the PhoneBurner user) that started the connect
// - exchange code -> tokens at CINC's token endpoint
// - ask CINC which SITE this token is for: site/me (who signed in), then the
//   site's host from CINC's own dashboard links on the agent record or a lead
//   (cinc_discover_site_host). That, never anything the browser sent, decides
//   which site's connection this is.
// - the CINC login must belong to the same owner as the PhoneBurner user who
//   started: the same email, or both on the brokerage's own domain, i.e. the
//   CINC site's domain (cinc_emails_same_owner). Otherwise anyone could
//   start a connect and get another brokerage's broker to approve it, ending
//   up owning that site's connection.
// - save ONE connection for the site under the site lock. A working
//   connection made by someone else is never silently replaced: they
//   disconnect first (or it has already stopped working).
//
// IMPORTANT:
// - This is an HTML page (not a JSON endpoint).
// - Do NOT log code or token payloads.

define('PB_BOOTSTRAP_NO_JSON', true);
require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/cinc_helpers.php';

$code  = $_GET['code']  ?? '';
$state = $_GET['state'] ?? '';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

function cinc_finish_page(string $title, string $message, int $status = 200): void {
    http_response_code($status);
    echo '<!doctype html><html><head><meta charset="utf-8"><title>'
        . htmlspecialchars($title, ENT_QUOTES, 'UTF-8')
        . '</title></head><body style="font-family:system-ui,sans-serif;max-width:720px;margin:40px auto;">'
        . '<h3>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h3>'
        . '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p><a href="javascript:window.close()">Close this tab</a></p>'
        . '</body></html>';
    exit;
}

if (!is_string($code) || !is_string($state) || $code === '' || $state === '') {
    $desc = $_GET['error_description'] ?? null;
    api_log('cinc_oauth_finish.reject.missing_params', [
        'has_code'          => is_string($code) && $code !== '',
        'has_state'         => is_string($state) && $state !== '',
        // CINC sends ?error=access_denied when the user declines, and
        // invalid_scope etc. when it rejects the request itself.
        'oauth_error'       => is_string($_GET['error'] ?? null) ? substr($_GET['error'], 0, 60) : null,
        'error_description' => is_string($desc) ? _pb_scrub_tokens(substr($desc, 0, 200)) : null,
    ]);
    cinc_finish_page('CINC was not connected',
        'CINC did not send back an approval. Close this tab and click "Connect CINC" in the PhoneBurner extension to try again.', 400);
}

// Redeem the one-time state BEFORE the code exchange so a forged or expired
// state never reaches CINC.
$client_id = oauth_state_consume($state, 'cinc');
if ($client_id === null) {
    api_log('cinc_oauth_finish.reject.bad_state', [
        'state_len' => strlen($state),
    ]);
    cinc_finish_page('CINC connection link expired',
        'This connect link has expired or was already used. Close this tab, then click "Connect CINC" in the PhoneBurner extension again.', 400);
}
$cidHash = substr(hash('sha256', (string)$client_id), 0, 12);

$memberUserId = resolve_member_user_id_for_client($client_id);
$pbEmail = null;
if ($memberUserId) {
    $settings = load_user_settings($memberUserId);
    $e = $settings['profile']['email_address'] ?? null;
    $pbEmail = is_string($e) && $e !== '' ? strtolower(trim($e)) : null;
}
if (!$memberUserId || $pbEmail === null) {
    api_log('cinc_oauth_finish.reject.no_member', [
        'client_id_hash' => $cidHash,
        'has_member'     => (bool)$memberUserId,
        'has_pb_email'   => $pbEmail !== null,
    ]);
    cinc_finish_page('Connect PhoneBurner first',
        'Connect PhoneBurner in the extension first (Settings), then connect CINC.', 400);
}

list($cincClientId, $cincSecret) = cinc_client_credentials();
$redirect = cinc_redirect_uri();
if (!$cincClientId || !$cincSecret || !$redirect) {
    api_log('cinc_oauth_finish.error.misconfigured', [
        'client_id_hash'     => $cidHash,
        'has_cinc_client_id' => (bool)$cincClientId,
        'has_cinc_secret'    => (bool)$cincSecret,
        'has_base_url'       => (bool)$redirect,
    ]);
    cinc_finish_page('CINC connection error', 'The server is missing its CINC configuration.', 500);
}

// 1. Exchange the code for tokens. describe_api_failure keeps CINC's own
//    error text (invalid_grant, invalid_client, ...).
$t0 = microtime(true);
list($info, $resp) = cinc_token_post([
    'client_id'     => $cincClientId,
    'client_secret' => $cincSecret,
    'grant_type'    => 'authorization_code',
    'code'          => $code,
    'redirect_uri'  => $redirect,
]);
$status = (int)($info['http_code'] ?? 0);
$now    = time();
$tokens = ($status >= 200 && $status < 300) ? cinc_tokens_from_response($resp, $now) : null;

if ($tokens === null || empty($tokens['refresh_token'])) {
    cinc_log_failure('cinc_oauth_finish.error.token_exchange_failed', $info, $resp, [
        'client_id_hash'   => $cidHash,
        'ms'               => (int)round((microtime(true) - $t0) * 1000),
        'had_access_token' => $tokens !== null,
    ]);
    cinc_finish_page('CINC connection error',
        'CINC did not accept the sign-in. Close this tab and try "Connect CINC" again. Only a broker or the site owner can connect CINC.', 502);
}

// 2. Which site is this, and who signed in? Ask CINC with the new token.
//    CINC's example sends the bare token; fall back to "Bearer" on a 401 and
//    remember whichever works.
$authStyle = 'bare';
list($meCode, $meJson, , $meInfo) = cinc_http('GET', 'site/me', $tokens['access_token']);
if ($meCode === 401) {
    list($bCode, $bJson, , $bInfo) = cinc_http('GET', 'site/me', $tokens['access_token'], null, 20, 'bearer');
    cinc_log_failure('cinc_oauth_finish.site_me_bare_401', $meInfo, $meJson, [
        'client_id_hash' => $cidHash,
        'bearer_status'  => $bCode,
    ]);
    if ($bCode === 200) {
        $authStyle = 'bearer';
        list($meCode, $meJson, $meInfo) = [$bCode, $bJson, $bInfo];
    }
}
pb_dev_payload_capture('cinc_site_me', $meJson);
$agent = ($meCode === 200) ? cinc_me_agent($meJson) : null;
$siteHost = null;
$siteSource = 'none';
$siteDiag = [];
$agentRecord = null;
if ($agent !== null) {
    list($siteHost, $siteSource, $siteDiag, $agentRecord) = cinc_discover_site_host($tokens['access_token'], $agent, $authStyle);
}

if ($siteHost === null) {
    $extra = ['client_id_hash' => $cidHash, 'me_status' => $meCode, 'style' => $authStyle, 'has_agent' => $agent !== null] + $siteDiag;
    if ($meCode === 200) {
        // A 200 we couldn't read: log the SHAPE only (field names), never the
        // body, which is the broker's own profile.
        api_log('cinc_oauth_finish.error.site_me_shape', $extra + [
            'top_keys'   => is_array($meJson) ? array_slice(array_keys($meJson), 0, 30) : null,
            'agent_keys' => $agent ? array_slice(array_keys($agent), 0, 30) : null,
            'info_keys'  => is_array($agent['info'] ?? null) ? array_slice(array_keys($agent['info']), 0, 30) : null,
        ]);
    } else {
        cinc_log_failure('cinc_oauth_finish.error.site_me', $meInfo, $meJson, $extra);
    }
    cinc_finish_page('CINC connection error',
        'Signed in to CINC, but could not tell which CINC site this is. Please try again; if it keeps happening, contact PhoneBurner support.', 502);
}

$siteKey    = cinc_site_key($siteHost);
$roles      = cinc_agent_roles($agent);
$agentEmail = cinc_agent_email($agent) ?? cinc_agent_email($agentRecord);

// 3. The CINC login must belong to the PhoneBurner user who started this
//    connect: same email, or both on the brokerage's own (site) domain
//    (Jeff, 2026-12-22).
if ($agentEmail === null || !cinc_emails_same_owner($pbEmail, $agentEmail, $siteHost)) {
    api_log('cinc_oauth_finish.reject.email_mismatch', [
        'client_id_hash'  => $cidHash,
        'site_key'        => substr($siteKey, 0, 12),
        'has_agent_email' => $agentEmail !== null,
        'same_domain'     => $agentEmail !== null
            && substr((string)strrchr($agentEmail, '@'), 1) === substr((string)strrchr($pbEmail, '@'), 1),
    ]);
    cinc_finish_page('CINC was not connected',
        'The CINC login you used doesn\'t match the PhoneBurner account that started this connection. '
        . 'Use the same email in both, or emails on your brokerage\'s own website domain (both @' . $siteHost . '), '
        . 'then click "Connect CINC" in the extension again.', 403);
}

// 4. Save the site's connection under its lock (a refresh can't interleave).
try {
    $outcome = cinc_with_site_lock($siteKey, function () use ($siteKey, $siteHost, $tokens, $agent, $roles, $memberUserId, $cidHash, $now, $authStyle) {
        $old = load_cinc_site_tokens($siteKey);
        $oldMember = is_array($old) ? (string)($old['connected_by']['member_user_id'] ?? '') : null;
        // Never silently take over a WORKING connection someone else made.
        if (is_array($old) && $oldMember !== (string)$memberUserId && empty($old['needs_reconnect'])) {
            return 'owned_by_other';
        }
        save_cinc_site_tokens($siteKey, $tokens + [
            'scope'           => $tokens['scope'] ?? CINC_SCOPES,
            'auth_style'      => $authStyle,
            'site_host'       => $siteHost,
            'connected_by'    => [
                'member_user_id' => (string)$memberUserId,
                'client_id_hash' => $cidHash,
                'agent_id'       => isset($agent['id']) ? (string)$agent['id'] : null,
                'roles'          => $roles,
            ],
            'needs_reconnect' => false,
            'created_at'      => date('c', $now),
        ]);
        return $old === null ? 'new' : ($oldMember === (string)$memberUserId ? 'reconnected' : 'replaced_broken');
    });
} catch (\Throwable $e) {
    api_log('cinc_oauth_finish.error.save', [
        'client_id_hash' => $cidHash,
        'site_key'       => substr($siteKey, 0, 12),
        'exception'      => get_class($e),
    ]);
    cinc_finish_page('CINC connection error',
        'Signed in to CINC, but PhoneBurner could not save the connection. Please try again in a minute.', 500);
}

if ($outcome === 'owned_by_other') {
    api_log('cinc_oauth_finish.reject.owned_by_other', [
        'client_id_hash' => $cidHash,
        'site_key'       => substr($siteKey, 0, 12),
    ]);
    cinc_finish_page('CINC is already connected',
        'Someone else already connected CINC for ' . $siteHost . ', and it\'s working. Agents can already dial. '
        . 'To take it over, the person who connected it disconnects it first (CINC card in the extension).', 409);
}

api_log('cinc_oauth_finish.ok', [
    'client_id_hash' => $cidHash,
    'site_key'       => substr($siteKey, 0, 12),
    'site_host'      => $siteHost, // the brokerage's public website domain
    'outcome'        => $outcome,
    'email_match'    => hash_equals($pbEmail, $agentEmail) ? 'exact' : 'company_domain',
    'roles'          => $roles,
    'scope'          => $tokens['scope'] ?? null,
    // 'auth_style' would be redacted by the logger (key contains "auth").
    'header_style'   => $authStyle,
    'site_source'    => $siteSource,
    'expires_in'     => $tokens['access_expires_at'] - $now,
    'token_type'     => is_array($resp) && is_string($resp['token_type'] ?? null) ? substr($resp['token_type'], 0, 20) : null,
    'ms'             => (int)round((microtime(true) - $t0) * 1000),
]);

// Dev only: learn what the next PR needs from the live sandbox. Never affects
// the connect.
if (cinc_is_dev_install()) {
    //  a) the agents-list shape, for matching PhoneBurner users to CINC agents
    list($agCode, $agJson, , $agInfo) = cinc_http('GET', 'site/agents', $tokens['access_token'], null, 10, $authStyle);
    if ($agCode === 200) {
        pb_dev_payload_capture('cinc_site_agents', $agJson);
    } else {
        cinc_log_failure('cinc_oauth_finish.dev_agents_failed', $agInfo, $agJson, ['site_key' => substr($siteKey, 0, 12)]);
    }
    //  b) one real refresh, so refresh behavior (rotation, scope/redirect_uri
    //     handling) shows up in the log now instead of 7 days later.
    $why = null;
    $ok  = cinc_get_access_token($siteKey, $why, true, false, 0) !== null;
    api_log('cinc_oauth_finish.dev_refresh_probe', ['site_key' => substr($siteKey, 0, 12), 'ok' => $ok, 'reason' => $why]);
}

cinc_finish_page('CINC is connected',
    'CINC is connected for ' . $siteHost . '. Agents on this CINC site can now dial from it with PhoneBurner. You can close this tab and return to the extension.');
