<?php
// server/public/api/crm/leapcrm/save_credentials.php
//
// Validates and saves a Leap CRM API key for this extension client_id
// (GH #292). Same role as forth/save_credentials.php, but Leap uses ONE
// long-lived bearer token, so there's nothing to exchange: we check it
// against Leap and store it.
//
// Accepts: { client_id, leapcrm_api_key }
// Returns: { ok: true, leapcrm_ready: true }
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/leapcrm_helpers.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 30);
// client_id is caller-chosen, so also limit per IP: otherwise rotating
// client_ids turns this endpoint into an unlimited key-checking oracle against
// Leap, sent from our server (same rule as the other credential saves, #296).
rate_limit_or_fail(rate_limit_ip_key(), 20);

$rawKey = $data['leapcrm_api_key'] ?? '';
if (!is_string($rawKey)) {
  api_error('Leap API key is required', 'bad_request', 400);
}
// Tolerate a pasted "Bearer " prefix and surrounding whitespace.
$apiKey = trim(preg_replace('/^\s*Bearer\s+/i', '', $rawKey));

if ($apiKey === '') {
  api_error('Leap API key is required', 'bad_request', 400);
}
// The key goes into an HTTP header: reject anything that isn't token-shaped
// (whitespace, control characters, absurd length) before it reaches Leap.
if (!leapcrm_api_key_shape_ok($apiKey)) {
  api_error('That doesn\'t look like a Leap API key. Copy the whole key from Leap under Settings > Developer and paste it again.', 'bad_request', 400);
}

// On a bad key this api_error()s with Leap's own error text — nothing is saved.
leapcrm_validate_key_or_fail($client_id, $apiKey);

save_leapcrm_tokens($client_id, [
  'api_key'    => $apiKey,
  'created_at' => date('c'),
]);

api_log('leapcrm_save_credentials.ok', [
  'client_id_hash' => substr(hash('sha256', (string)$client_id), 0, 12),
]);

api_ok_flat([
  'leapcrm_ready' => true,
]);
