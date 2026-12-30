<?php
// server/public/api/crm/agencyzoom/save_credentials.php
//
// Connects AgencyZoom for this extension client_id (GH #277). The rep types
// their AgencyZoom email + password once; we exchange them at
// POST /v1/api/auth/login (version 2) and save ONLY the returned tokens. The
// password is never stored or logged: request bodies aren't logged, nothing
// here passes it to api_log, and redact_pii_recursive() masks any *password*
// key as a backstop.
//
// Accepts: { client_id, agencyzoom_username, agencyzoom_password }
// Returns: { ok: true, agencyzoom_ready: true, close_tasks: bool }
//
// IMPORTANT: Extension-facing endpoint => return FLAT keys. Use api_ok_flat().

require_once __DIR__ . '/../../core/bootstrap.php';
require_once __DIR__ . '/../../../utils.php';
require_once __DIR__ . '/agencyzoom_helpers.php';

$data      = json_input();
$client_id = get_client_id_or_fail($data);
// Each attempt is a real AgencyZoom login. client_id is caller-chosen, so also
// limit per IP and per username: otherwise rotating client_ids turns this into
// an open login oracle against AgencyZoom, or a way to lock out a rep's
// AgencyZoom account with bad passwords.
rate_limit_or_fail($client_id, 10);
rate_limit_or_fail(rate_limit_ip_key(), 10);

$username = trim((string)($data['agencyzoom_username'] ?? ''));
$password = (string)($data['agencyzoom_password'] ?? '');

if ($username === '' || $password === '') {
  api_error('Enter your AgencyZoom email and password.', 'bad_request', 400);
}
if (strlen($username) > 254 || strlen($password) > 512) {
  api_error('Email or password is too long.', 'bad_request', 400);
}
rate_limit_or_fail('azuser:' . hash('sha256', strtolower($username)), 5);

$clientHash = substr(hash('sha256', (string)$client_id), 0, 12);

// The whole connect runs under the token lock, so a Disconnect that lands while
// we're logging in is ordered before or after it, never undone by it.
$outcome = az_with_token_lock((string)$client_id, function () use ($client_id, $username, &$password) {
  $failMsg  = null;
  $failKind = null;
  $tokens   = az_login($username, $password, $failMsg, $failKind);
  $password = null;
  if ($tokens === null) {
    return ['ok' => false, 'fail_kind' => $failKind, 'fail_msg' => $failMsg];
  }
  $tokens['assignee_id']        = az_lookup_assignee_id($tokens['jwt'], $tokens['user_id']);
  $tokens['assignee_lookup_at'] = time();
  $tokens['created_at']         = time();
  // Reconnecting (e.g. after a password change) keeps the rep's Settings
  // choice; a Disconnect deleted the file, so that starts from the default.
  $prev = load_agencyzoom_tokens($client_id);
  if (is_array($prev) && array_key_exists('close_tasks', $prev)) $tokens['close_tasks'] = $prev['close_tasks'] !== false;
  save_agencyzoom_tokens($client_id, $tokens);
  return ['ok' => true, 'has_assignee_id' => $tokens['assignee_id'] !== null, 'close_tasks' => az_close_tasks_enabled($tokens)];
});
unset($password, $data);

if (!$outcome['ok']) {
  api_log('agencyzoom_save_credentials.failed', ['client_id_hash' => $clientHash, 'fail_kind' => $outcome['fail_kind']]);
  if ($outcome['fail_kind'] !== 'rejected') {
    api_error("Couldn't reach AgencyZoom just now. Please try again in a minute.", 'upstream_unavailable', 502);
  }
  api_error(
    'AgencyZoom did not accept that email and password' . ($outcome['fail_msg'] ? ' (' . $outcome['fail_msg'] . ')' : '') . '.',
    'unauthorized',
    401
  );
}

api_log('agencyzoom_save_credentials.ok', [
  'client_id_hash'  => $clientHash,
  'has_assignee_id' => $outcome['has_assignee_id'],
]);

api_ok_flat([
  'agencyzoom_ready' => true,
  'close_tasks'      => $outcome['close_tasks'],
]);
