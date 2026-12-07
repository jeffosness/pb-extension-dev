<?php
// server/public/api/crm/leapcrm/oauth_disconnect.php
//
// Disconnects Leap CRM for this extension client_id (deletes the stored API
// key). Named oauth_disconnect.php for parity with the other providers even
// though Leap is API-key, not OAuth (GH #292).
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 30);

clear_leapcrm_tokens($client_id);

api_log('leapcrm_disconnect.ok', [
  'client_id_hash' => substr(hash('sha256', (string)$client_id), 0, 12),
]);

api_ok_flat([
  'provider' => 'leapcrm',
]);
