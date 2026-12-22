<?php
// scripts/cron/cinc_token_refresh.php
//
// Keeps CINC site connections alive (GH #307). Runs daily from the
// repo-managed cron file (pb-extension.cron.tmpl), as www-data.
//
// A CINC refresh token expires 30 days after it was last used. A brokerage
// that stops dialing for a month would otherwise need its broker to connect
// again. This refreshes every site not refreshed in CINC_CRON_REFRESH_AFTER
// (7 days), so a daily run keeps it from ever lapsing, with headroom for
// missed runs.
//
// A site marked needs_reconnect gets ONE retry per run: if it was marked by
// mistake (say a config problem made CINC answer invalid_grant), it heals by
// itself; if the token really is dead, CINC rejects it again, harmlessly.
// If CINC says our CLIENT credentials are wrong (invalid_client), the run
// stops and logs it: every other site would fail the same way.
//
// It only walks token files that exist: Disconnect deletes the file.
// Refreshes run under the same per-site lock as live requests.
//
// Usage:
//   php cinc_token_refresh.php                 normal run (what cron does)
//   php cinc_token_refresh.php --force         refresh every site now
//   php cinc_token_refresh.php --force --site=brokerage.com   just that site
// Run it as www-data (sudo -u www-data php ...): it refuses to run as root,
// because a token file rewritten by root can't be read by the web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$publicDir = dirname(__DIR__, 2) . '/server/public';

define('PB_BOOTSTRAP_NO_JSON', true);
require_once $publicDir . '/api/core/bootstrap.php';
require_once $publicDir . '/utils.php';
require_once $publicDir . '/api/crm/cinc/cinc_helpers.php';

if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDERR, "Refusing to run as root. Use: sudo -u www-data php " . __FILE__ . "\n");
    exit(1);
}

$opts      = getopt('', ['force', 'site:']);
$forceAll  = isset($opts['force']);
$onlyKey   = null;
if (isset($opts['site'])) {
    $h = cinc_normalize_host((string)$opts['site']);
    if ($h === null) {
        fwrite(STDERR, "Not a valid site host.\n");
        exit(1);
    }
    $onlyKey = cinc_site_key($h);
}

$dir = tokens_base_dir() . '/cinc';
if (!is_dir($dir)) {
    exit(0); // no CINC site has connected on this environment
}

$stats = ['checked' => 0, 'refreshed' => 0, 'healed' => 0, 'not_due' => 0, 'still_rejected' => 0,
          'unreadable' => 0, 'failed' => 0, 'aborted_misconfigured' => false];
$now   = time();

foreach (glob($dir . '/site_*.json') ?: [] as $file) {
    if (!preg_match('/^site_([a-f0-9]{40})\.json$/', basename($file), $m)) continue;
    $siteKey = $m[1];
    if ($onlyKey !== null && $siteKey !== $onlyKey) continue;
    $stats['checked']++;

    try {
        $tokens = load_cinc_site_tokens($siteKey);
        if (!is_array($tokens) || empty($tokens['refresh_token'])) {
            $stats['unreadable']++;
            api_log('cinc_token_refresh.unreadable', ['site_key' => substr($siteKey, 0, 12)]);
            continue;
        }
        $rejected = !empty($tokens['needs_reconnect']);
        if (!$rejected && !$forceAll && $now - (int)($tokens['refreshed_at'] ?? 0) < CINC_CRON_REFRESH_AFTER) {
            $stats['not_due']++;
            continue;
        }

        $reason = null;
        $minAge = $forceAll ? 0 : 3600;
        if (cinc_get_access_token($siteKey, $reason, true, true, $minAge) !== null) {
            $stats[$rejected ? 'healed' : 'refreshed']++;
            continue;
        }
        if ($rejected && $reason === 'refresh_rejected') {
            $stats['still_rejected']++;
            continue;
        }
        $stats['failed']++;
        api_log('cinc_token_refresh.cron_failed', [
            'site_key' => substr($siteKey, 0, 12),
            'reason'   => $reason,
        ]);
        if ($reason === 'misconfigured') {
            $stats['aborted_misconfigured'] = true;
            break; // every other site would fail the same way
        }
    } catch (\Throwable $e) {
        // One bad site must never stop the others.
        $stats['failed']++;
        api_log('cinc_token_refresh.cron_exception', [
            'site_key'  => substr($siteKey, 0, 12),
            'exception' => get_class($e),
        ]);
    }
}

api_log('cinc_token_refresh.run', $stats + ['forced' => $forceAll, 'single_site' => $onlyKey !== null]);
