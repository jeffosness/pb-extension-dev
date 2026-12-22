<?php
// server/public/api/crm/cinc/cinc_helpers.php
//
// Shared CINC API helpers (GH #307). Used by the OAuth endpoints, state,
// disconnect and the token keep-alive cron. Everything here is webhook-safe:
// no api_error()/exit — callers decide how to fail.
//
// CINC facts (public docs + CINC's integrations team, Dec 2026):
//   - OAuth2 authorization code. Authorize: GET {CINC_AUTH_BASE}authorize,
//     token: POST {CINC_AUTH_BASE}token (form-encoded). A custom `domain`
//     query param on authorize pre-fills the CINC site on CINC's login form.
//   - Access token 15 min. Refresh with grant_type=refresh_token (+ the same
//     redirect_uri and scope). The response MAY carry a new refresh token,
//     which replaces the stored one. A refresh token expires 30 days after its
//     last use, so the daily cron (scripts/cron/cinc_token_refresh.php) keeps
//     idle sites connected.
//   - Only a broker / admin / site owner can authorize, and the token covers
//     the whole site. So there is ONE connection per site (utils.php
//     save_cinc_site_tokens), shared by the site's agents. Several requests can
//     hit it at once, so every refresh/connect/disconnect runs under
//     cinc_with_site_lock().
//   - API base https://public.cincapi.com/v2/. Requests carry
//     `Authorization: <access-token>` (CINC's own example shows the bare token).
//   - GET site/me returns the authorizing agent, whose info.url is
//     "<site host>/dashboard/spa#settings/..." — that host identifies the site.

require_once __DIR__ . '/../../../utils.php';

if (!defined('CINC_AUTH_BASE')) define('CINC_AUTH_BASE', 'https://authv2.cincapi.com/integrator/');
if (!defined('CINC_API_BASE'))  define('CINC_API_BASE', 'https://public.cincapi.com/v2/');
// Ask for everything up front: a token only has the scopes on its authorize
// URL, and adding one later means every broker reconnects. api:event is for
// webhooks (not used yet).
if (!defined('CINC_SCOPES')) define('CINC_SCOPES', 'api:read api:create api:update api:event');
// The cron refreshes a site whose token hasn't been refreshed for this long,
// well inside CINC's 30-day idle expiry.
if (!defined('CINC_CRON_REFRESH_AFTER')) define('CINC_CRON_REFRESH_AFTER', 7 * 86400);

function cinc_redirect_uri(): ?string {
  $base = cfg()['BASE_URL'] ?? null;
  return $base ? rtrim($base, '/') . '/api/crm/cinc/oauth_cinc_finish.php' : null;
}

/**
 * One CINC API call. Returns [$httpCode, $decodedJson|null, $rawBody, $info].
 * $info carries raw_body (and curl_error on a transport failure) so
 * describe_api_failure() can log CINC's own error text.
 */
function cinc_http(string $method, string $path, string $accessToken, ?array $body = null, int $timeoutSec = 20): array {
  $ch = curl_init(CINC_API_BASE . ltrim($path, '/'));
  $headers = ['Accept: application/json', 'Authorization: ' . $accessToken];
  if ($body !== null) {
    $headers[] = 'Content-Type: application/json';
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
  }
  curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_HTTPHEADER     => $headers,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => $timeoutSec,
  ]);
  $raw  = curl_exec($ch);
  $err  = curl_error($ch);
  $info = curl_getinfo($ch);
  curl_close($ch);
  if ($err) {
    return [0, null, '', ['curl_error' => $err, 'http_code' => 0, 'raw_body' => '']];
  }
  $raw = is_string($raw) ? $raw : '';
  $info['raw_body'] = $raw;
  $json = json_decode($raw, true);
  return [(int)($info['http_code'] ?? 0), is_array($json) ? $json : null, $raw, $info];
}

/** Log a failed CINC call with CINC's own error text (never just the code). */
function cinc_log_failure(string $event, ?array $info, $json, array $extra = []): void {
  $f = describe_api_failure($info, $json);
  _pb_write_api_log($event, $extra + [
    'status'       => $f['status'],
    'provider_msg' => $f['message'],
    'response'     => $f['response'],
    'body_snippet' => $f['body_snippet'],
    'curl_error'   => $f['curl_error'],
  ]);
}

/**
 * Normalize a token-endpoint response (authorization_code or refresh_token
 * grant). Returns null unless it carries an access token. refresh_token is
 * only present when CINC issued one (on refresh it may not rotate).
 */
function cinc_tokens_from_response($json, int $now): ?array {
  if (!is_array($json) || empty($json['access_token']) || !is_string($json['access_token'])) return null;
  $expiresIn = isset($json['expires_in']) ? (int)$json['expires_in'] : 900;
  $out = [
    'access_token' => $json['access_token'],
    // Refresh a minute early so a token never expires mid-request.
    'expires_at'   => $now + max(60, $expiresIn) - 60,
    'refreshed_at' => $now,
  ];
  if (!empty($json['refresh_token']) && is_string($json['refresh_token'])) {
    $out['refresh_token'] = $json['refresh_token'];
  }
  if (!empty($json['scope']) && is_string($json['scope'])) {
    $out['scope'] = $json['scope'];
  }
  return $out;
}

/** The agent object from a GET site/me response (bare or wrapped in "agent"). */
function cinc_me_agent($json): ?array {
  if (!is_array($json)) return null;
  if (isset($json['agent']) && is_array($json['agent'])) return $json['agent'];
  return isset($json['id']) ? $json : null;
}

/** Canonical site host from the authorizing agent's info.url, or null. */
function cinc_site_host_from_agent(?array $agent): ?string {
  $url = $agent['info']['url'] ?? null;
  return cinc_normalize_host($url);
}

/**
 * The agent's roles as a list of lowercase strings. CINC documents roles
 * (agent, broker, listing_agent, partner, owner, team_lead) but not the exact
 * shape, so accept a list of strings, a map of role => bool, or a single string.
 */
function cinc_agent_roles(?array $agent): array {
  $r = $agent['roles'] ?? null;
  $out = [];
  if (is_string($r)) $r = [$r];
  if (is_array($r)) {
    foreach ($r as $k => $v) {
      if (is_string($k) && $v) $out[] = strtolower($k);
      elseif (is_string($v)) $out[] = strtolower($v);
    }
  }
  return array_values(array_unique($out));
}

/**
 * Run $fn while holding this site's exclusive token lock. Every write to the
 * site's token file (connect, refresh, disconnect) goes through here, so two
 * agents can never spend the same refresh token and a refresh can never
 * resurrect a connection that was just disconnected.
 */
function cinc_with_site_lock(string $siteKey, callable $fn) {
  $path = cinc_site_token_path($siteKey) . '.lock';
  $old  = umask(0077);
  $fh   = @fopen($path, 'c');
  umask($old);
  if ($fh === false) {
    _pb_write_api_log('cinc_token_lock.unavailable', ['site_key' => substr($siteKey, 0, 12)]);
    return $fn();
  }
  try {
    flock($fh, LOCK_EX);
    return $fn();
  } finally {
    flock($fh, LOCK_UN);
    fclose($fh);
  }
}

/**
 * A usable access token for this site, refreshing under the lock when it's
 * near expiry (or always with $force — the cron's keep-alive). Returns null
 * with $failReason one of: not_connected | needs_reconnect | misconfigured |
 * refresh_rejected | refresh_failed.
 *
 * refresh_rejected (CINC answers 401 or invalid_grant: the refresh token
 * expired or was revoked) marks the site needs_reconnect so the popup asks a broker to
 * connect again. A transport error or 5xx is transient and doesn't.
 */
function cinc_get_access_token(string $siteKey, ?string &$failReason = null, bool $force = false): ?string {
  $tokens = load_cinc_site_tokens($siteKey);
  if (!is_array($tokens) || empty($tokens['refresh_token'])) { $failReason = 'not_connected'; return null; }
  if (!empty($tokens['needs_reconnect'])) { $failReason = 'needs_reconnect'; return null; }
  if (!$force && !empty($tokens['access_token']) && time() < (int)($tokens['expires_at'] ?? 0)) {
    return (string)$tokens['access_token'];
  }

  return cinc_with_site_lock($siteKey, function () use ($siteKey, $force, &$failReason) {
    // Re-read under the lock: another request may have refreshed already
    // (possibly rotating the refresh token we read above) or a broker may
    // have disconnected.
    $tokens = load_cinc_site_tokens($siteKey);
    if (!is_array($tokens) || empty($tokens['refresh_token'])) { $failReason = 'not_connected'; return null; }
    if (!empty($tokens['needs_reconnect'])) { $failReason = 'needs_reconnect'; return null; }
    $fresh = !empty($tokens['access_token']) && time() < (int)($tokens['expires_at'] ?? 0);
    if ($fresh && (!$force || time() - (int)($tokens['refreshed_at'] ?? 0) < 3600)) {
      return (string)$tokens['access_token'];
    }

    $cfg = cfg();
    $clientId = $cfg['CINC_CLIENT_ID'] ?? null;
    $secret   = $cfg['CINC_CLIENT_SECRET'] ?? null;
    $redirect = cinc_redirect_uri();
    if (!$clientId || !$secret || !$redirect) { $failReason = 'misconfigured'; return null; }

    list($info, $json) = http_post_form_info(CINC_AUTH_BASE . 'token', [
      'client_id'     => $clientId,
      'client_secret' => $secret,
      'grant_type'    => 'refresh_token',
      'refresh_token' => (string)$tokens['refresh_token'],
      'redirect_uri'  => $redirect,
      'scope'         => (string)($tokens['scope'] ?? CINC_SCOPES),
    ]);
    $code = (int)($info['http_code'] ?? 0);
    $new  = ($code >= 200 && $code < 300) ? cinc_tokens_from_response($json, time()) : null;
    if ($new === null) {
      cinc_log_failure('cinc_token_refresh.error', $info, $json, [
        'site_key'             => substr($siteKey, 0, 12),
        // A transport failure after CINC rotated the token leaves us holding a
        // spent refresh token; the next refresh is rejected and asks for a
        // reconnect. Flag it so support can tell the two apart.
        'possible_spent_token' => $code === 0,
      ]);
      // Only CINC saying the refresh token itself is no good (401, or the
      // OAuth2 invalid_grant error) forces a reconnect. Any other 400 is more
      // likely a bug on our side, which reconnecting wouldn't fix.
      $rejected = $code === 401
        || ($code === 400 && is_array($json) && ($json['error'] ?? '') === 'invalid_grant');
      if ($rejected) {
        $tokens['needs_reconnect'] = true;
        save_cinc_site_tokens($siteKey, $tokens);
        $failReason = 'refresh_rejected';
      } else {
        $failReason = 'refresh_failed';
      }
      return null;
    }
    // Keep what the refresh response doesn't carry (site_host, connected_by,
    // and the refresh token itself when CINC didn't rotate it).
    save_cinc_site_tokens($siteKey, array_merge($tokens, $new));
    _pb_write_api_log('cinc_token_refresh.ok', [
      'site_key' => substr($siteKey, 0, 12),
      'forced'   => $force,
      'rotated'  => isset($new['refresh_token']),
    ]);
    return $new['access_token'];
  });
}
