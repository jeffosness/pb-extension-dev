<?php
// scripts/cron/purge_idle_tokens.php
//
// Deletes every stored token (PhoneBurner PAT and all CRM tokens) for a browser
// that hasn't used the extension in TOKEN_IDLE_DAYS (30). PhoneBurner PATs
// unused for 30 days stop working anyway; the user reconnects. Runs daily from
// the repo-managed cron file (pb-extension.cron.tmpl), as www-data. The logic
// and its rules live in purge_idle_client_tokens() in utils.php.
//
// Usage:
//   php purge_idle_tokens.php             normal run (what cron does)
//   php purge_idle_tokens.php --dry-run   print what would happen, change nothing
// Run it as www-data (sudo -u www-data php ...): it refuses to run as root,
// because markers created by root can't be updated by the web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$publicDir = dirname(__DIR__, 2) . '/server/public';

define('PB_BOOTSTRAP_NO_JSON', true);
require_once $publicDir . '/api/core/bootstrap.php';
require_once $publicDir . '/utils.php';

if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDERR, "Refusing to run as root. Use: sudo -u www-data php " . __FILE__ . "\n");
    exit(1);
}

$dryRun = in_array('--dry-run', $argv ?? [], true);
$stats = purge_idle_client_tokens(null, $dryRun);

if ($dryRun) {
    echo json_encode($stats, JSON_PRETTY_PRINT) . "\n";
} else {
    _pb_write_api_log('token_idle_purge.run', $stats);
}
