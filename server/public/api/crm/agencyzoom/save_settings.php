<?php
// server/public/api/crm/agencyzoom/save_settings.php
//
// Saves the rep's AgencyZoom call-logging settings (popup → Settings →
// AgencyZoom Connection). Today one setting:
//   close_tasks — true (default): each call closes the lead's oldest open call
//                 task due today or earlier. false: each call gets its own new
//                 completed "Call" task and the rep's scheduled call tasks stay
//                 open (reps who plan several call tasks per lead per day).
// Stored in the AgencyZoom token file, so it applies to dial sessions, queued
// retries and click-to-call alike, and goes away with Disconnect.
//
// Accepts: { client_id, close_tasks: bool }
// Returns: { ok: true, close_tasks: bool }
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/agencyzoom_helpers.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 30);

if (!is_bool($data['close_tasks'] ?? null)) {
  api_error('close_tasks must be true or false.', 'bad_request', 400);
}
$closeTasks = $data['close_tasks'];

// Under the token lock so a concurrent refresh or reconnect can't write back
// an older copy of the file without the setting.
$saved = az_with_token_lock((string)$client_id, function () use ($client_id, $closeTasks) {
  $tokens = load_agencyzoom_tokens($client_id);
  if (!is_array($tokens) || empty($tokens['refresh_token'])) return false;
  $tokens['close_tasks'] = $closeTasks;
  save_agencyzoom_tokens($client_id, $tokens);
  return true;
});

if (!$saved) {
  api_error('Connect AgencyZoom first.', 'agencyzoom_not_connected', 409);
}

api_log('agencyzoom_save_settings.ok', [
  'client_id_hash' => substr(hash('sha256', (string)$client_id), 0, 12),
  'close_tasks'    => $closeTasks,
]);

api_ok_flat([
  'close_tasks' => $closeTasks,
]);
