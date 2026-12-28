<?php
// /public/health.php
header('Content-Type: application/json');

$baseDir = __DIR__;

// -------------------------
// Load version.php (optional)
// -------------------------
$versionInfo = null;
$versionFile = $baseDir . '/version.php';
if (file_exists($versionFile)) {
    $tmp = require $versionFile;
    if (is_array($tmp)) {
        $versionInfo = $tmp;
    }
}

$results = [
  'ok' => true,
  'time' => date('c'),
  'php_version' => PHP_VERSION,
  'curl_loaded' => extension_loaded('curl'),

  // Version stamp — written by scripts/deploy-on-server.sh on each deploy.
  // `version` tracks the EXTENSION version (from manifest.json or the prod tag);
  // it can be identical across many server-only deploys. `commit` is the unique
  // git short SHA of the actual deployed code, so consecutive server-only
  // deploys are always distinguishable here.
  'version' => $versionInfo['version'] ?? null,
  'commit'  => $versionInfo['commit']  ?? null,
  'env'     => $versionInfo['env']     ?? null,
  'built_at'=> $versionInfo['built_at']?? null,

  'checks' => [],
];

function add_check(&$results, $name, $ok, $details = null) {
  $results['checks'][] = [
    'name' => $name,
    'ok' => (bool)$ok,
    'details' => $details,
  ];
  if (!$ok) $results['ok'] = false;
}

$configPath = $baseDir . '/config.php';
if (!file_exists($configPath)) {
  add_check($results, 'config.php exists', false);
  echo json_encode($results, JSON_PRETTY_PRINT);
  exit;
}

$cfg = require $configPath;
add_check($results, 'config.php loads', is_array($cfg), 'loaded');

$requiredDirs = [
  'TOKENS_DIR'        => $cfg['TOKENS_DIR']        ?? ($baseDir . '/tokens'),
  'USER_SETTINGS_DIR' => $cfg['USER_SETTINGS_DIR'] ?? ($baseDir . '/user_settings'),
  'SESSIONS_DIR'      => $baseDir . '/sessions',
  'DAILY_STATS_DIR'   => $baseDir . '/daily_stats',
  'METRICS_DIR'       => $baseDir . '/metrics',
];

// Public endpoint: report pass/fail only, never the paths (they say where the
// tokens live). It also never creates directories; deploy and setup do that.
foreach ($requiredDirs as $label => $dir) {
  add_check($results, "$label exists", is_dir($dir));
  add_check($results, "$label writable", is_writable($dir));
}

// Log directory check. Everything logs to <log dir>/api.log (same rule as
// pb_log_dir() in utils.php; this file doesn't load utils). Checks the
// directory only — never writes a line into a log.
$logDir = defined('PB_LOG_DIR') ? (string)PB_LOG_DIR : (dirname(__DIR__, 2) . '/var/log');
add_check($results, 'Log dir writable (api.log)', is_dir($logDir) && is_writable($logDir));

// PHP extensions the code calls. A missing one fails SILENTLY at runtime:
// mbstring was absent on the VPS until 2026-12-05 and Forth transcripts over
// 20 KB crashed in mb_strcut() and were lost (LESSONS.md 2026-12-05).
// Keep this list in sync with SERVER_SETUP.md → PHP extensions.
foreach (['mbstring', 'curl', 'json', 'openssl'] as $ext) {
  add_check($results, "PHP extension: $ext", extension_loaded($ext), $ext);
}

echo json_encode($results, JSON_PRETTY_PRINT);
