<?php
// server/public/api/core/rotate_client_id.php
//
// Moves this browser's stored tokens to a new client_id and retires the old
// one (rotate_client_id() in utils.php). Body: { client_id, new_client_id }.
// The extension generates new_client_id (crypto.randomUUID) and keeps it until
// the server confirms, so a retry after a lost response is safe: the same pair
// answers "already" and nothing new is revealed.
//
// Not get_client_id_or_fail(): a retry presents an id this endpoint already
// retired, which that helper (correctly) refuses everywhere else.

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../utils.php';

$data = json_input();
$old  = normalize_client_id($data['client_id'] ?? null);
$new  = is_string($data['new_client_id'] ?? null) ? $data['new_client_id'] : '';
if ($old === null) {
    api_error('Missing client_id', 'bad_request', 400);
}

rate_limit_or_fail($old, 10);
rate_limit_or_fail(rate_limit_ip_key(), 30);

$result = rotate_client_id($old, $new);
$status = $result['status'];

api_log('rotate_client_id.' . $status, [
    'client_id_hash'     => substr(hash('sha256', $old), 0, 12),
    'new_client_id_hash' => $new !== '' ? substr(hash('sha256', $new), 0, 12) : null,
    'moved'              => $result['moved'] ?? [],
    'failed'             => $result['failed'] ?? [],
    'error'              => $result['error'] ?? null,
]);

switch ($status) {
    case 'rotated':
    case 'already':
        api_ok(['status' => $status, 'moved' => $result['moved'] ?? []]);
        break;
    case 'incomplete':
    case 'busy':
        // The old id still works (not retired yet); the extension retries soon.
        api_error('Rotation not finished, retry shortly', 'rotation_incomplete', 503);
        break;
    case 'conflict':
        // The old id was already rotated to a different id: one of the two
        // callers held a copy it shouldn't have. rotate_client_id() wiped what
        // that rotation moved; the extension starts fresh and the user reconnects.
        // Should never happen for a real user, so it's worth an alert.
        api_error('This client_id was already rotated', 'client_id_conflict', 409);
        break;
    case 'new_in_use':
        api_error('new_client_id is already in use', 'new_in_use', 409);
        break;
    case 'invalid':
        api_error('Invalid client_id or new_client_id', 'bad_request', 400);
        break;
    default:
        api_error('Could not rotate client_id', 'server_error', 500);
}
