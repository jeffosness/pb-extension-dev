<?php
// scripts/cron/agencyzoom_call_retry.php
//
// Retries AgencyZoom call logs that hit a transient failure at call_done time
// (GH #277): AgencyZoom 5xx / 429 / timeout, or a token-refresh hiccup.
// Runs every 5 minutes from pb-extension.cron.tmpl, as www-data. Backoff
// 5m / 15m / 1h, then gives up with an agencyzoom_call_retry.gave_up log line.
// Re-running a call is idempotent (see agencyzoom_apply_call). The queue files
// (azcall_*.json) live in the transcript store and are swept after 7 days by
// transcript_retry.php like everything else there.
//
// Usage:
//   php agencyzoom_call_retry.php     normal run (what cron does)

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$publicDir = dirname(__DIR__, 2) . '/server/public';

define('PB_BOOTSTRAP_NO_JSON', true);
require_once $publicDir . '/api/core/bootstrap.php';
require_once $publicDir . '/utils.php';
require_once $publicDir . '/api/crm/agencyzoom/agencyzoom_call_logger.php';

// One runner at a time (per environment: the lock is in this env's own store).
$lock = @fopen(transcripts_dir() . '/azcall_retry.lock', 'c');
if ($lock === false) {
    api_log('agencyzoom_call_retry.lock_unavailable', []);
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$stats = agencyzoom_call_retry_run();
if (array_sum($stats) > 0) {
    api_log('agencyzoom_call_retry.run', $stats);
}
