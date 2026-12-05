<?php
// scripts/cron/agencyzoom_token_refresh.php
//
// Keeps AgencyZoom connections alive (GH #277). Runs daily from the
// repo-managed cron file (pb-extension.cron.tmpl), as www-data.
//
// AgencyZoom's refresh token lives 7 days and rotates on every use. A rep who
// doesn't dial for a week would otherwise have to log in again. This refreshes
// every connection whose refresh token has under AZ_CRON_REFRESH_WHEN_REMAINING
// (5 days) left, so a daily run keeps it from ever lapsing, with headroom for
// missed runs.
//
// It only walks token files that exist: Disconnect deletes the file, so a
// disconnected rep is never touched again. A connection AgencyZoom has rejected
// (needs_reconnect) is skipped too; the popup asks that rep to log in again.
// Refreshes run under the same per-client lock the loggers use, so a run can't
// race a live call log for the single-use refresh token.
//
// Usage:
//   php agencyzoom_token_refresh.php     normal run (what cron does)

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$publicDir = dirname(__DIR__, 2) . '/server/public';

define('PB_BOOTSTRAP_NO_JSON', true);
require_once $publicDir . '/api/core/bootstrap.php';
require_once $publicDir . '/utils.php';
require_once $publicDir . '/api/crm/agencyzoom/agencyzoom_helpers.php';

$dir = tokens_base_dir() . '/agencyzoom';
if (!is_dir($dir)) {
    exit(0); // nobody has connected AgencyZoom on this environment
}

$stats = ['checked' => 0, 'refreshed' => 0, 'not_due' => 0, 'needs_reconnect' => 0, 'failed' => 0];
$now   = time();

foreach (glob($dir . '/*.json') ?: [] as $file) {
    $clientId = basename($file, '.json');
    // Token files are named by sanitized client_id; skip anything else.
    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $clientId)) continue;
    $stats['checked']++;

    $tokens = load_agencyzoom_tokens($clientId);
    if (!is_array($tokens) || empty($tokens['refresh_token'])) continue;
    if (!empty($tokens['needs_reconnect'])) { $stats['needs_reconnect']++; continue; }
    if ((int)($tokens['refresh_expires_at'] ?? 0) - $now > AZ_CRON_REFRESH_WHEN_REMAINING) {
        $stats['not_due']++;
        continue;
    }

    $reason = null;
    if (az_get_access_token($clientId, $reason, true) !== null) {
        $stats['refreshed']++;
    } else {
        $stats['failed']++;
        api_log('agencyzoom_token_refresh.cron_failed', [
            'client_id_hash' => substr(hash('sha256', $clientId), 0, 12),
            'reason'         => $reason,
        ]);
    }
}

if ($stats['checked'] > 0) {
    api_log('agencyzoom_token_refresh.run', $stats);
}
