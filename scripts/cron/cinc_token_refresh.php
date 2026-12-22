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
// It only walks token files that exist: Disconnect deletes the file. A site
// CINC has rejected (needs_reconnect) is skipped; the popup asks a broker to
// connect again. Refreshes run under the same per-site lock as live requests,
// so a run can't race an agent's request for a rotating refresh token.
//
// Usage:
//   php cinc_token_refresh.php     normal run (what cron does)

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$publicDir = dirname(__DIR__, 2) . '/server/public';

define('PB_BOOTSTRAP_NO_JSON', true);
require_once $publicDir . '/api/core/bootstrap.php';
require_once $publicDir . '/utils.php';
require_once $publicDir . '/api/crm/cinc/cinc_helpers.php';

$dir = tokens_base_dir() . '/cinc';
if (!is_dir($dir)) {
    exit(0); // no CINC site has connected on this environment
}

$stats = ['checked' => 0, 'refreshed' => 0, 'not_due' => 0, 'needs_reconnect' => 0, 'failed' => 0];
$now   = time();

foreach (glob($dir . '/site_*.json') ?: [] as $file) {
    if (!preg_match('/^site_([a-f0-9]{40})\.json$/', basename($file), $m)) continue;
    $siteKey = $m[1];
    $stats['checked']++;

    $tokens = load_cinc_site_tokens($siteKey);
    if (!is_array($tokens) || empty($tokens['refresh_token'])) continue;
    if (!empty($tokens['needs_reconnect'])) { $stats['needs_reconnect']++; continue; }
    if ($now - (int)($tokens['refreshed_at'] ?? 0) < CINC_CRON_REFRESH_AFTER) {
        $stats['not_due']++;
        continue;
    }

    $reason = null;
    if (cinc_get_access_token($siteKey, $reason, true) !== null) {
        $stats['refreshed']++;
    } else {
        $stats['failed']++;
        api_log('cinc_token_refresh.cron_failed', [
            'site_key' => substr($siteKey, 0, 12),
            'reason'   => $reason,
        ]);
    }
}

if ($stats['checked'] > 0) {
    api_log('cinc_token_refresh.run', $stats);
}
