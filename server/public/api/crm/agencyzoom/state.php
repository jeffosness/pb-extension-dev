<?php
// server/public/api/crm/agencyzoom/state.php
//
// Returns AgencyZoom connection readiness for this browser client_id (GH #277).
//   connected        — we hold AgencyZoom tokens
//   needs_reconnect  — AgencyZoom rejected our refresh token (expired, password
//                      changed); calls aren't logging until the rep logs in again
//   close_tasks      — calls close the rep's oldest open call task (default);
//                      false = each call gets its own new task (save_settings.php)
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/agencyzoom_helpers.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 60);

$tokens = load_agencyzoom_tokens($client_id);

$connected      = is_array($tokens) && !empty($tokens['refresh_token']);
$needsReconnect = $connected && !empty($tokens['needs_reconnect']);

api_log('agencyzoom_state.ok', [
  'client_id_hash'  => substr(hash('sha256', (string)$client_id), 0, 12),
  'connected'       => $connected,
  'needs_reconnect' => $needsReconnect,
]);

api_ok_flat([
  'agencyzoom_ready' => $connected && !$needsReconnect,
  'agencyzoom'       => [
    'connected'       => $connected,
    'needs_reconnect' => $needsReconnect,
    'close_tasks'     => az_close_tasks_enabled($tokens),
  ],
]);
