<?php
// server/public/api/crm/cinc/cinc_helpers.php
//
// Shared CINC API helpers (GH #307). Used by the OAuth endpoints, state,
// disconnect, launch and the token keep-alive cron. Everything here is webhook-safe:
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
//     save_cinc_site_tokens), shared by the site's agents. Many requests can
//     hit it at once, so every refresh/connect/disconnect runs under
//     cinc_with_site_lock(), which FAILS CLOSED (never runs unlocked).
//   - API base https://public.cincapi.com/v2/. CINC's own example sends the
//     bare token as `Authorization: <token>`; finish falls back to
//     `Bearer <token>` on a 401 and stores whichever worked (auth_style).
//   - GET site/me returns only {agent: {username, id, roles}}: username is the
//     login email; there is NO url (sandbox capture, 2026-12-22). The site's
//     host comes from CINC dashboard deep links on the agent record or a lead
//     (cinc_discover_site_host).

require_once __DIR__ . '/../../../utils.php';

if (!defined('CINC_AUTH_BASE')) define('CINC_AUTH_BASE', 'https://authv2.cincapi.com/integrator/');
if (!defined('CINC_API_BASE'))  define('CINC_API_BASE', 'https://public.cincapi.com/v2/');
// A token only has the scopes on its authorize URL, and adding one later means
// every broker reconnects, so the goal is to ask for everything up front:
// 'api:read api:create api:update api:event' (event is for webhooks, unused).
// TEMPORARY (2026-12-22): our CINC app is registered for api:read only; any
// other scope makes CINC's consent page answer 400 after Allow (tested on the
// sandbox, one scope at a time). Asked CINC to enable create/update/event.
// Read is enough to connect and launch; call notes and labels need the rest.
// When CINC confirms, restore the full list and the broker reconnects once.
if (!defined('CINC_SCOPES')) define('CINC_SCOPES', 'api:read');
// The cron refreshes a site whose token hasn't been refreshed for this long,
// well inside CINC's 30-day idle expiry.
if (!defined('CINC_CRON_REFRESH_AFTER')) define('CINC_CRON_REFRESH_AFTER', 7 * 86400);
// After a failed refresh, other requests for that site don't call CINC again
// for this long (they use the old access token while it's still valid, or
// fail fast), so an outage can't queue a whole brokerage behind the lock.
if (!defined('CINC_REFRESH_BACKOFF')) define('CINC_REFRESH_BACKOFF', 60);
// Longest a request waits for another request's refresh before giving up.
if (!defined('CINC_LOCK_WAIT')) define('CINC_LOCK_WAIT', 25);

function cinc_redirect_uri(): ?string {
  $base = cfg()['BASE_URL'] ?? null;
  return $base ? rtrim($base, '/') . '/api/crm/cinc/oauth_cinc_finish.php' : null;
}

/** [client_id, client_secret] from config.php, or [null, null]. Tests can override. */
function cinc_client_credentials(): array {
  if (isset($GLOBALS['cinc_test_credentials']) && is_array($GLOBALS['cinc_test_credentials'])) {
    return $GLOBALS['cinc_test_credentials'];
  }
  $cfg = cfg();
  return [$cfg['CINC_CLIENT_ID'] ?? null, $cfg['CINC_CLIENT_SECRET'] ?? null];
}

/** True on the dev install (path-based, like pb_dev_payload_capture). */
function cinc_is_dev_install(): bool {
  return strpos(str_replace('\\', '/', __DIR__), 'pb-extension-dev/') !== false;
}

/**
 * POST to CINC's token endpoint. Returns [$info, $decoded] like
 * http_post_form_info. Tests replace it via $GLOBALS['cinc_token_post'].
 */
function cinc_token_post(array $fields): array {
  if (isset($GLOBALS['cinc_token_post']) && is_callable($GLOBALS['cinc_token_post'])) {
    return ($GLOBALS['cinc_token_post'])($fields);
  }
  return http_post_form_info(CINC_AUTH_BASE . 'token', $fields);
}

/**
 * One CINC API call. Returns [$httpCode, $decodedJson|null, $rawBody, $info].
 * $info carries raw_body (and curl_error on a transport failure) so
 * describe_api_failure() can log CINC's own error text, plus the
 * WWW-Authenticate and Content-Type response headers (a 401 for the wrong
 * auth style often only says why in WWW-Authenticate).
 */
function cinc_http(string $method, string $path, string $accessToken, ?array $body = null, int $timeoutSec = 20, string $authStyle = 'bare'): array {
  // Test seam (like cinc_token_post): tests replace CINC with a callable.
  if (isset($GLOBALS['cinc_http']) && is_callable($GLOBALS['cinc_http'])) {
    return ($GLOBALS['cinc_http'])($method, $path);
  }
  $ch = curl_init(CINC_API_BASE . ltrim($path, '/'));
  $auth = $authStyle === 'bearer' ? 'Bearer ' . $accessToken : $accessToken;
  $headers = ['Accept: application/json', 'Authorization: ' . $auth];
  if ($body !== null) {
    $headers[] = 'Content-Type: application/json';
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
  }
  $respHeaders = [];
  curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_HTTPHEADER     => $headers,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => $timeoutSec,
    CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$respHeaders) {
      $parts = explode(':', $line, 2);
      if (count($parts) === 2) {
        $name = strtolower(trim($parts[0]));
        if ($name === 'www-authenticate' || $name === 'content-type') {
          $respHeaders[$name] = substr(trim($parts[1]), 0, 200);
        }
      }
      return strlen($line);
    },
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
  $info['resp_headers'] = $respHeaders;
  $json = json_decode($raw, true);
  return [(int)($info['http_code'] ?? 0), is_array($json) ? $json : null, $raw, $info];
}

/**
 * Log a failed CINC call with CINC's own error text (never just the code).
 * body_snippet is redacted by api_log, so a non-JSON error body would vanish;
 * on DEV only, the first 300 chars (tokens scrubbed) go under dev_body_head.
 */
function cinc_log_failure(string $event, ?array $info, $json, array $extra = []): void {
  $f = describe_api_failure($info, $json);
  $fields = $extra + [
    'status'           => $f['status'],
    'provider_msg'     => $f['message'],
    'response'         => $f['response'],
    'body_snippet'     => $f['body_snippet'],
    'curl_error'       => $f['curl_error'],
    'www_authenticate' => $info['resp_headers']['www-authenticate'] ?? null,
    'content_type'     => $info['resp_headers']['content-type'] ?? null,
  ];
  if (cinc_is_dev_install() && is_string($info['raw_body'] ?? null) && $info['raw_body'] !== '') {
    $fields['dev_body_head'] = _pb_scrub_tokens(substr($info['raw_body'], 0, 300));
  }
  _pb_write_api_log($event, $fields);
}

/**
 * Normalize a token-endpoint response (authorization_code or refresh_token
 * grant). Returns null unless it carries an access token. refresh_token is
 * only present when CINC issued one (on refresh it may not rotate).
 *   expires_at        — when we refresh (a minute early)
 *   access_expires_at — when the access token really expires
 */
function cinc_tokens_from_response($json, int $now): ?array {
  if (!is_array($json) || empty($json['access_token']) || !is_string($json['access_token'])) return null;
  $expiresIn = isset($json['expires_in']) ? max(1, (int)$json['expires_in']) : 900;
  $out = [
    'access_token'      => $json['access_token'],
    'expires_at'        => $now + max(30, $expiresIn - 60),
    'access_expires_at' => $now + $expiresIn,
    'refreshed_at'      => $now,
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
 * The agent's login email (lowercased), or null. GET site/me returns only
 * {agent: {username, id, roles}} (captured on the sandbox 2026-12-22), and the
 * username IS the login email; the fuller agent record has info.contact.email.
 */
function cinc_agent_email(?array $agent): ?string {
  foreach ([$agent['username'] ?? null, $agent['info']['contact']['email'] ?? null] as $e) {
    if (!is_string($e)) continue;
    $e = strtolower(trim($e));
    if (filter_var($e, FILTER_VALIDATE_EMAIL)) return $e;
  }
  return null;
}

/**
 * Host of a CINC dashboard deep link, or null. CINC links to its own pages as
 * "<site>/dashboard/spa#settings/..." (agents) or "#leads/details/..." (leads).
 * Only a URL of that shape counts as the site's address; any other URL (say a
 * lead's own website, or a profile link someone typed) is ignored, so it can't
 * steer which site a token is filed under.
 */
function cinc_dashboard_link_host($url): ?string {
  if (!is_string($url)) return null;
  $u = strtolower(trim($url));
  $u = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $u);
  $slash = strpos($u, '/');
  if ($slash === false || substr($u, $slash, strlen('/dashboard/')) !== '/dashboard/') return null;
  return cinc_normalize_host(substr($u, 0, $slash));
}

/**
 * Which CINC site does this token belong to? GET site/me has no URL (sandbox
 * capture, 2026-12-22), so look where CINC does put one: the agent's full
 * record (info.url) and a lead (info.url). Both come from CINC for this
 * token, never from the browser, and only dashboard deep links count
 * (cinc_dashboard_link_host). If both answer, they must agree. On dev, each
 * response's shape is captured. Returns [$host|null, $source, $diag, $agentRecord|null].
 */
function cinc_discover_site_host(string $accessToken, ?array $meAgent, string $authStyle): array {
  $diag = [];
  $agentRecord = null;
  $fromAgent = cinc_dashboard_link_host($meAgent['info']['url'] ?? null);

  $agentId = is_string($meAgent['id'] ?? null) && preg_match('/^[A-Za-z0-9]{6,64}$/', $meAgent['id']) ? $meAgent['id'] : null;
  $diag['agent_id_ok'] = $agentId !== null;
  if ($fromAgent === null && $agentId !== null) {
    list($code, $json) = cinc_http('GET', 'site/agents/' . $agentId, $accessToken, null, 15, $authStyle);
    pb_dev_payload_capture('cinc_site_agent', $json);
    $diag['agent_status'] = $code;
    $rec = $code === 200 ? cinc_me_agent($json) : null;
    // Only the signer's own record: same id as site/me.
    if ($rec !== null && (string)($rec['id'] ?? '') === $agentId) {
      $agentRecord = $rec;
      $fromAgent = cinc_dashboard_link_host($agentRecord['info']['url'] ?? null);
    } elseif ($rec !== null) {
      $diag['agent_id_mismatch'] = true;
    }
  }

  list($code, $json) = cinc_http('GET', 'site/leads?limit=1', $accessToken, null, 15, $authStyle);
  pb_dev_payload_capture('cinc_site_leads', $json);
  $diag['leads_status'] = $code;
  $fromLead = null;
  if ($code === 200 && is_array($json)) {
    $leads = $json['leads'] ?? (array_is_list($json) ? $json : []);
    $diag['leads_count'] = is_array($leads) ? count($leads) : null;
    $first = is_array($leads[0] ?? null) ? $leads[0] : null;
    $fromLead = cinc_dashboard_link_host($first['info']['url'] ?? null);
  }

  if ($fromAgent !== null && $fromLead !== null && $fromAgent !== $fromLead) {
    $diag['disagree'] = true;
    return [null, 'conflict', $diag, $agentRecord];
  }
  if ($fromAgent !== null) return [$fromAgent, 'agent', $diag, $agentRecord];
  if ($fromLead !== null) return [$fromLead, 'lead', $diag, $agentRecord];
  return [null, 'none', $diag, $agentRecord];
}

/**
 * Free / personal email providers. Two addresses on one of these share
 * nothing but the provider, so a domain match there proves nothing.
 */
const CINC_FREE_EMAIL_DOMAINS = [
  'gmail.com', 'googlemail.com', 'yahoo.com', 'ymail.com', 'rocketmail.com',
  'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'icloud.com', 'me.com',
  'mac.com', 'aol.com', 'proton.me', 'protonmail.com', 'gmx.com', 'gmx.net',
  'mail.com', 'zoho.com', 'yandex.com', 'comcast.net', 'att.net', 'sbcglobal.net',
  'verizon.net', 'cox.net', 'charter.net', 'bellsouth.net', 'earthlink.net',
];

/**
 * May the CINC login ($cincEmail) connect site $siteHost for the PhoneBurner
 * user ($pbEmail)? Yes when they're the same address, or both are on the
 * brokerage's OWN domain: the domain of the CINC site itself (which comes from
 * CINC, not the browser). E.g. the site rockonerealty.com, its shared
 * PhoneBurner login help@rockonerealty.com and its broker tj@rockonerealty.com.
 * Tying the domain to the site (rather than "any domain that isn't a free
 * provider") means no list of providers has to be complete: two strangers at
 * yahoo.co.uk never match, because yahoo.co.uk is nobody's CINC site. The
 * free-provider list is a second guard for a site hosted on such a domain.
 */
function cinc_emails_same_owner(string $pbEmail, string $cincEmail, string $siteHost): bool {
  $a = strtolower(trim($pbEmail));
  $b = strtolower(trim($cincEmail));
  if ($a === '' || $b === '') return false;
  if (hash_equals($a, $b)) return true;
  $da = substr((string)strrchr($a, '@'), 1);
  $db = substr((string)strrchr($b, '@'), 1);
  if ($da === '' || $da !== $db || strpos($da, '.') === false) return false;
  if (in_array($da, CINC_FREE_EMAIL_DOMAINS, true)) return false;
  $site = cinc_normalize_host($siteHost);
  if ($site === null) return false;
  // The email domain IS the site's domain, or the site is a subdomain of it
  // (homes.brokerage.com with @brokerage.com emails).
  return $site === $da || substr($site, -strlen('.' . $da)) === '.' . $da;
}

/**
 * Is $pbEmail on the CINC site's own domain (the site host, or a site that is a
 * subdomain of the email's domain)? Free mail domains never count. Who may
 * LAUNCH from a site (Jeff, 2026-12-28): the PB user who connected it, or a PB
 * user whose login email is on the site's domain. PhoneBurner doesn't verify
 * account emails, so this raises the bar rather than proving identity.
 */
function cinc_email_on_site(string $pbEmail, string $siteHost): bool {
  $e = strtolower(trim($pbEmail));
  $d = substr((string)strrchr($e, '@'), 1);
  if ($d === '' || strpos($d, '.') === false || in_array($d, CINC_FREE_EMAIL_DOMAINS, true)) return false;
  $site = cinc_normalize_host($siteHost);
  if ($site === null) return false;
  return $site === $d || substr($site, -strlen('.' . $d)) === '.' . $d;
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
 *
 * Fails CLOSED: if the lock can't be opened or isn't acquired within
 * $waitSec, it throws RuntimeException('cinc_lock_unavailable') and $fn never
 * runs. Re-entrant within one request (a nested call for the same site runs
 * $fn directly instead of deadlocking on its own lock).
 */
function cinc_with_site_lock(string $siteKey, callable $fn, int $waitSec = CINC_LOCK_WAIT) {
  static $held = [];
  if (isset($held[$siteKey])) return $fn();

  $path = cinc_site_token_path($siteKey) . '.lock';
  $old  = umask(0077);
  $fh   = @fopen($path, 'c');
  umask($old);
  if ($fh === false) {
    _pb_write_api_log('cinc_token_lock.unavailable', ['site_key' => substr($siteKey, 0, 12), 'why' => 'open']);
    throw new RuntimeException('cinc_lock_unavailable');
  }
  $deadline = microtime(true) + max(0, $waitSec);
  while (!flock($fh, LOCK_EX | LOCK_NB)) {
    if (microtime(true) >= $deadline) {
      fclose($fh);
      _pb_write_api_log('cinc_token_lock.unavailable', ['site_key' => substr($siteKey, 0, 12), 'why' => 'timeout']);
      throw new RuntimeException('cinc_lock_unavailable');
    }
    usleep(100000);
  }
  $held[$siteKey] = true;
  try {
    return $fn();
  } finally {
    unset($held[$siteKey]);
    flock($fh, LOCK_UN);
    fclose($fh);
  }
}

/** Is the stored access token still really valid (not just "due for refresh")? */
function cinc_access_token_still_valid(array $tokens, int $now): bool {
  return !empty($tokens['access_token']) && $now < (int)($tokens['access_expires_at'] ?? $tokens['expires_at'] ?? 0);
}

/**
 * A usable access token for this site, refreshing under the lock when it's
 * due. Returns null with $failReason one of: not_connected | needs_reconnect |
 * misconfigured | lock_unavailable | refresh_rejected | refresh_failed.
 *
 *   $force         refresh even if the token isn't due (cron keep-alive),
 *                  unless it was refreshed within $minAge seconds
 *   $retryRejected try a site already marked needs_reconnect (the daily cron,
 *                  so a site wrongly marked heals itself; success clears it)
 *
 * Only CINC saying the refresh token itself is dead (`invalid_grant`) marks
 * the site needs_reconnect. `invalid_client` / `unauthorized_client` mean OUR
 * credentials are wrong (config), which a broker reconnecting can't fix, so
 * they never mark a site. Any failure is recorded on the site
 * (last_refresh_error) and other requests back off CINC_REFRESH_BACKOFF
 * seconds, using the old access token while it's still valid.
 */
function cinc_get_access_token(string $siteKey, ?string &$failReason = null, bool $force = false, bool $retryRejected = false, int $minAge = 3600): ?string {
  $failReason = null;
  $now = time();
  $tokens = load_cinc_site_tokens($siteKey);
  if (!is_array($tokens) || empty($tokens['refresh_token'])) { $failReason = 'not_connected'; return null; }
  if (!empty($tokens['needs_reconnect']) && !$retryRejected) { $failReason = 'needs_reconnect'; return null; }
  if (!$force && empty($tokens['needs_reconnect']) && !empty($tokens['access_token']) && $now < (int)($tokens['expires_at'] ?? 0)) {
    return (string)$tokens['access_token'];
  }
  if (!$force && cinc_in_refresh_backoff($tokens, $now)) {
    if (cinc_access_token_still_valid($tokens, $now)) return (string)$tokens['access_token'];
    $failReason = 'refresh_failed';
    return null;
  }

  try {
    return cinc_with_site_lock($siteKey, function () use ($siteKey, $force, $retryRejected, $minAge, &$failReason) {
      return cinc_refresh_locked($siteKey, $force, $retryRejected, $minAge, $failReason);
    });
  } catch (RuntimeException $e) {
    $failReason = 'lock_unavailable';
    return null;
  }
}

function cinc_in_refresh_backoff(array $tokens, int $now): bool {
  $at = (int)($tokens['last_refresh_error']['at'] ?? 0);
  return $at > 0 && $now - $at < CINC_REFRESH_BACKOFF;
}

/** The refresh itself. Caller holds the site lock. */
function cinc_refresh_locked(string $siteKey, bool $force, bool $retryRejected, int $minAge, ?string &$failReason): ?string {
  $now = time();
  // Re-read under the lock: another request may have refreshed already
  // (possibly rotating the refresh token) or a broker may have disconnected.
  $tokens = load_cinc_site_tokens($siteKey);
  if (!is_array($tokens) || empty($tokens['refresh_token'])) { $failReason = 'not_connected'; return null; }
  $wasRejected = !empty($tokens['needs_reconnect']);
  if ($wasRejected && !$retryRejected) { $failReason = 'needs_reconnect'; return null; }
  if (!$wasRejected) {
    $fresh = !empty($tokens['access_token']) && $now < (int)($tokens['expires_at'] ?? 0);
    if ($fresh && (!$force || $now - (int)($tokens['refreshed_at'] ?? 0) < $minAge)) {
      return (string)$tokens['access_token'];
    }
    if (!$force && cinc_in_refresh_backoff($tokens, $now)) {
      if (cinc_access_token_still_valid($tokens, $now)) return (string)$tokens['access_token'];
      $failReason = 'refresh_failed';
      return null;
    }
  }

  list($clientId, $secret) = cinc_client_credentials();
  $redirect = cinc_redirect_uri();
  if (!$clientId || !$secret || !$redirect) {
    _pb_write_api_log('cinc_token_refresh.misconfigured', ['site_key' => substr($siteKey, 0, 12)]);
    $failReason = 'misconfigured';
    return null;
  }

  list($info, $json) = cinc_token_post([
    'client_id'     => $clientId,
    'client_secret' => $secret,
    'grant_type'    => 'refresh_token',
    'refresh_token' => (string)$tokens['refresh_token'],
    'redirect_uri'  => $redirect,
    'scope'         => (string)($tokens['scope'] ?? CINC_SCOPES),
  ]);
  $code = (int)($info['http_code'] ?? 0);
  $new  = ($code >= 200 && $code < 300) ? cinc_tokens_from_response($json, $now) : null;
  $hash = substr($siteKey, 0, 12);

  if ($new === null) {
    $err = is_array($json) && is_string($json['error'] ?? null) ? $json['error'] : '';
    if ($err === 'invalid_grant') {
      $failReason = 'refresh_rejected';
    } elseif ($err === 'invalid_client' || $err === 'unauthorized_client') {
      $failReason = 'misconfigured';
    } else {
      $failReason = 'refresh_failed';
    }
    cinc_log_failure('cinc_token_refresh.error', $info, $json, [
      'site_key'             => $hash,
      'reason'               => $failReason,
      'oauth_error'          => $err !== '' ? $err : null,
      // A transport failure after CINC rotated the token leaves us holding a
      // spent refresh token; the next refresh gets invalid_grant. Flag it so
      // support can tell the two apart.
      'possible_spent_token' => $code === 0,
    ]);
    if ($failReason === 'refresh_rejected') $tokens['needs_reconnect'] = true;
    $tokens['last_refresh_error'] = ['at' => $now, 'status' => $code, 'error' => $err !== '' ? $err : null];
    $tokens['refresh_fail_count'] = (int)($tokens['refresh_fail_count'] ?? 0) + 1;
    try {
      save_cinc_site_tokens($siteKey, $tokens);
    } catch (\Throwable $e) {
      _pb_write_api_log('cinc_token_refresh.save_failed', ['site_key' => $hash, 'after' => 'error', 'exception' => get_class($e)]);
    }
    // Still within the access token's real lifetime: keep serving it.
    if ($failReason === 'refresh_failed' && cinc_access_token_still_valid($tokens, $now)) {
      $failReason = null;
      return (string)$tokens['access_token'];
    }
    return null;
  }

  // Keep what the refresh response doesn't carry (site_host, connected_by,
  // auth_style, and the refresh token itself when CINC didn't rotate it).
  $merged = array_merge($tokens, $new);
  unset($merged['last_refresh_error']);
  $merged['refresh_fail_count'] = 0;
  $merged['needs_reconnect'] = false;
  try {
    save_cinc_site_tokens($siteKey, $merged);
  } catch (\Throwable $e) {
    // CINC may already have rotated the refresh token we just failed to
    // store: the next refresh will be rejected and the site will need a
    // reconnect. Loud, so support can see why.
    _pb_write_api_log('cinc_token_refresh.save_failed', [
      'site_key'             => $hash,
      'after'                => 'success',
      'possible_spent_token' => isset($new['refresh_token']),
      'exception'            => get_class($e),
    ]);
  }
  _pb_write_api_log('cinc_token_refresh.ok', [
    'site_key'   => $hash,
    'forced'     => $force,
    'rotated'    => isset($new['refresh_token']),
    'healed'     => $wasRejected,
    'expires_in' => $new['access_expires_at'] - $now,
  ]);
  return $new['access_token'];
}

// ---------------------------------------------------------------------------
// Leads (launch, GH #307)
// ---------------------------------------------------------------------------

/** A CINC lead id: two letters + 32 hex (e.g. MM8FF6…), as seen on every capture. */
function cinc_is_lead_id($id): bool {
  return is_string($id) && (bool)preg_match('/^[A-Za-z]{2}[0-9A-Fa-f]{32}$/', $id);
}

/**
 * GET several CINC paths in parallel (a few at a time), within an overall
 * deadline. Returns [path => [$code, $json|null, $info]] in the caller's
 * order. A transport error, a timeout or a 200 whose body isn't JSON comes
 * back as code 0 with curl_error set, so callers count it as a fetch failure
 * (never as a lead). Tests replace CINC via $GLOBALS['cinc_http'].
 */
function cinc_get_json_multi(string $accessToken, array $paths, string $authStyle = 'bare', int $concurrency = 5, int $deadlineSec = 30): array {
  $out = [];
  if (isset($GLOBALS['cinc_http']) && is_callable($GLOBALS['cinc_http'])) {
    foreach ($paths as $p) {
      list($code, $json, , $info) = ($GLOBALS['cinc_http'])('GET', $p);
      $out[$p] = [$code, $json, $info];
    }
    return $out;
  }
  $auth = $authStyle === 'bearer' ? 'Bearer ' . $accessToken : $accessToken;
  $deadline = microtime(true) + $deadlineSec;
  foreach (array_chunk(array_values($paths), max(1, $concurrency)) as $chunk) {
    $left = (int)ceil($deadline - microtime(true));
    if ($left <= 0) {
      foreach ($chunk as $p) $out[$p] = [0, null, ['http_code' => 0, 'curl_error' => 'deadline', 'raw_body' => '']];
      continue;
    }
    $mh = curl_multi_init();
    $handles = [];
    foreach ($chunk as $p) {
      $ch = curl_init(CINC_API_BASE . ltrim($p, '/'));
      curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Authorization: ' . $auth],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => min(10, $left),
        CURLOPT_TIMEOUT        => min(20, $left),
      ]);
      curl_multi_add_handle($mh, $ch);
      $handles[] = [$p, $ch];
    }
    $results = []; // spl_object_id(handle) => CURLE_* result
    do {
      $status = curl_multi_exec($mh, $running);
      // curl_error() stays empty for multi transfers: each transfer's result
      // only arrives through curl_multi_info_read().
      while ($msg = curl_multi_info_read($mh)) {
        $results[spl_object_id($msg['handle'])] = (int)$msg['result'];
      }
      if ($running) curl_multi_select($mh, 1.0);
    } while ($running && $status === CURLM_OK);
    while ($msg = curl_multi_info_read($mh)) {
      $results[spl_object_id($msg['handle'])] = (int)$msg['result'];
    }
    foreach ($handles as [$p, $ch]) {
      $raw  = curl_multi_getcontent($ch);
      $info = curl_getinfo($ch);
      $info['raw_body'] = is_string($raw) ? $raw : '';
      $res  = $results[spl_object_id($ch)] ?? -1;
      $json = is_string($raw) ? json_decode($raw, true) : null;
      $code = (int)($info['http_code'] ?? 0);
      if ($res !== CURLE_OK) {
        $info['curl_error'] = $res === -1 ? 'no_result' : curl_strerror($res);
        $code = 0;
      } elseif ($code === 200 && !is_array($json)) {
        $info['curl_error'] = 'unparseable_body';
        $code = 0;
      }
      $out[$p] = [$code, is_array($json) ? $json : null, $info];
      curl_multi_remove_handle($mh, $ch);
      curl_close($ch);
    }
    curl_multi_close($mh);
  }
  return $out;
}

/** The lead object from GET site/leads/{id} (bare or wrapped in "lead"). */
function cinc_lead_from_response($json): ?array {
  if (!is_array($json)) return null;
  if (isset($json['lead']) && is_array($json['lead'])) return $json['lead'];
  return isset($json['id']) ? $json : null;
}

/**
 * Is a label name a do-not-call marker? Matches "DO NOT CALL", "Minor - Do
 * not call", "do_not_call", "Don't Call", "DNC", "DNC list", "No Calls",
 * "Do Not Contact", "Do Not Phone" (any case, separators).
 */
function cinc_label_means_dnc(string $name): bool {
  // Labels typed on a Mac or phone use curly apostrophes and no-break spaces.
  $n = mb_strtolower(str_replace(["\u{2019}", "\u{2018}", "\u{00A0}"], ["'", "'", ' '], $name), 'UTF-8');
  $sep = '[\s_.\-]*';
  return (bool)preg_match(
    '/do' . $sep . "n(?:o|')?t" . $sep . '(?:call|contact|phone|dial)'
    . "|\\bdon'?t" . $sep . 'call'
    . '|(?<![a-z])dnc(?![a-z])'
    // "No calls" only as the WHOLE label: "No call back yet" is a follow-up tag.
    . '|^\s*no' . $sep . 'calls?\s*$/u',
    $n
  );
}

/**
 * Do-not-call status from the lead's labels: 'dnc', 'ok', or 'unknown' when
 * the labels are there but not in the expected shape. FAILS CLOSED: launch
 * skips 'unknown' too, so a shape we didn't expect never lets a DNC lead
 * through. Shape confirmed from GET site/leads/{id} (docs/crm-payloads/cinc).
 */
function cinc_lead_dnc_status(array $lead): string {
  // CINC leaves `labels` out when a lead has none and sends
  // [{id, name, color, created_by, applied_date}] when it has some (sandbox,
  // 2026-12-22, both cases captured). So missing = no labels; anything else
  // that isn't that shape is unknown and the lead is not dialed.
  if (!array_key_exists('labels', $lead)) return 'ok';
  if (!is_array($lead['labels'])) return 'unknown';
  foreach ($lead['labels'] as $label) {
    $name = is_array($label) ? ($label['name'] ?? null) : $label;
    if (!is_string($name)) return 'unknown';
    if (cinc_label_means_dnc($name)) return 'dnc';
  }
  return 'ok';
}

/** True when the lead's labels mark it do-not-call. */
function cinc_lead_is_dnc(array $lead): bool {
  return cinc_lead_dnc_status($lead) === 'dnc';
}

/**
 * Normalize a CINC lead for a PhoneBurner dial session, or return a skip
 * reason. id, info.status and info.contact.{first_name, last_name, email,
 * phone_numbers.{cell_phone, home_phone, work_phone}} are from the sandbox
 * capture (docs/crm-payloads/cinc). labels[].name and
 * info.contact.mailing_address.{street, city, state, postal_or_zip} come from
 * CINC's docs and are confirmed by the dev single-lead capture.
 * Returns ['ok' => array] or ['skip' => 'dnc'|'dnc_unknown'|'no_phone'|'trash'|'bad_lead'].
 * ok also carries automation_allowed (CINC's regulations.allows_phone_automation;
 * meaning not confirmed with CINC yet, so it's reported, not acted on).
 */
function cinc_normalize_lead(?array $lead): array {
  if (!is_array($lead) || !cinc_is_lead_id($lead['id'] ?? null)) {
    return ['skip' => 'bad_lead'];
  }
  $info    = is_array($lead['info'] ?? null) ? $lead['info'] : [];
  $contact = is_array($info['contact'] ?? null) ? $info['contact'] : [];
  if (strtolower((string)($info['status'] ?? '')) === 'trash') return ['skip' => 'trash'];
  $dnc = cinc_lead_dnc_status($lead);
  if ($dnc === 'dnc') return ['skip' => 'dnc'];
  if ($dnc === 'unknown') return ['skip' => 'dnc_unknown'];

  // Compare as 10-digit US numbers so "(202) 555-0123" and "2025550123" are one.
  $digits = function ($p) {
    $d = preg_replace('/\D/', '', (string)$p);
    return (strlen($d) === 11 && $d[0] === '1') ? substr($d, 1) : $d;
  };
  $nums = is_array($contact['phone_numbers'] ?? null) ? $contact['phone_numbers'] : [];
  $phones = []; // [number, PB phone_type (1 home, 2 work, 3 cell), label]
  $seen = [];
  foreach ([['cell_phone', '3', 'Cell'], ['home_phone', '1', 'Home'], ['work_phone', '2', 'Work']] as [$k, $type, $label]) {
    $p = trim((string)($nums[$k] ?? ''));
    $d = $digits($p);
    if ($p === '' || strlen($d) < 7 || isset($seen[$d])) continue;
    $seen[$d] = true;
    $phones[] = [$p, $type, $label];
  }
  if (!$phones) return ['skip' => 'no_phone'];

  $addr = [];
  $m = is_array($contact['mailing_address'] ?? null) ? $contact['mailing_address'] : null;
  if ($m !== null) {
    foreach (['street' => 'address1', 'city' => 'city', 'state' => 'state', 'postal_or_zip' => 'zip'] as $from => $to) {
      if (array_key_exists($from, $m)) $addr[$to] = $m[$from];
    }
  }

  // Objects, not strings: PhoneBurner drops bare-string additional phones.
  $additional = [];
  foreach (array_slice($phones, 1) as [$num, $type, $label]) {
    $additional[] = ['number' => $num, 'phone_type' => $type, 'phone_label' => $label];
  }
  $auto = $lead['regulations']['allows_phone_automation'] ?? null;

  return ['ok' => [
    'id'                 => $lead['id'],
    'first_name'         => trim((string)($contact['first_name'] ?? '')),
    'last_name'          => trim((string)($contact['last_name'] ?? '')),
    'email'              => trim((string)($contact['email'] ?? '')),
    'phone'              => $phones[0][0],
    'additional'         => $additional,
    'address'            => $addr ?: null,
    'automation_allowed' => is_bool($auto) ? $auto : null,
  ]];
}
