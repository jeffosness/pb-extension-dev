<?php
// server/public/api/crm/leapcrm/state.php
//
// Returns connection readiness for this browser client_id (GH #292):
// - PhoneBurner PAT present?
// - Leap CRM API key present?
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 60);

$pbPat      = load_pb_token($client_id);
$leapTokens = load_leapcrm_tokens($client_id);

$connected = is_array($leapTokens) && !empty($leapTokens['api_key']);

api_log('leapcrm_state.ok', [
  'client_id_hash' => substr(hash('sha256', (string)$client_id), 0, 12),
  'pb_ready'       => (bool)$pbPat,
  'leapcrm_ready'  => $connected,
]);

api_ok_flat([
  'client_id'     => $client_id,
  'pb_ready'      => (bool)$pbPat,
  'leapcrm_ready' => $connected,
  'phoneburner'   => [
    'connected' => (bool)$pbPat,
  ],
  'leapcrm' => [
    'connected' => $connected,
  ],
]);
