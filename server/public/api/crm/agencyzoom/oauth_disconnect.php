<?php
// server/public/api/crm/agencyzoom/oauth_disconnect.php
//
// Disconnects AgencyZoom for this extension client_id (GH #277): deletes the
// stored tokens. Once gone, calls stop logging and the daily refresh cron skips
// this client (it only walks existing token files). Named oauth_disconnect.php
// for parity with the other providers even though AgencyZoom isn't OAuth.
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/agencyzoom_helpers.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
rate_limit_or_fail($client_id, 30);

// Under the token lock, so an in-flight refresh or connect can't write the
// file back after we delete it.
//
// There is nothing to revoke upstream: AgencyZoom's POST auth/logout returns
// 200 but leaves both the jwt and the refresh token working (verified live
// 2026-12-04), and no revoke endpoint exists. Deleting our only copy is the
// disconnect; see SECURITY.md → AgencyZoom.
az_with_token_lock((string)$client_id, function () use ($client_id) {
  clear_agencyzoom_tokens($client_id);
});

api_log('agencyzoom_disconnect.ok', [
  'client_id_hash' => substr(hash('sha256', (string)$client_id), 0, 12),
]);

api_ok_flat([
  'provider' => 'agencyzoom',
]);
