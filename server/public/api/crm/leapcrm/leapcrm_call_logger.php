<?php
// server/public/api/crm/leapcrm/leapcrm_call_logger.php
//
// Writes a finished dial-session call back to Leap CRM (GH #292). Called by
// webhooks/call_done.php when state.crm_name === 'leapcrm'. Follows the
// CRMS.md Phase 3 contract:
//   - never makes PhoneBurner see a failure (no api_error, nothing thrown out)
//   - finds the called job with the three-tier lookup (leapcrm_resolve_called_job)
//   - logs Leap's own error text on every failed write (describe_api_failure)
//
// For every call, in this order:
//   1. record the call in this user's call history (customer id → last call,
//      attempts) FIRST, so the cooldown works even if Leap is down
//   2. add a note to the job: who called, the result, duration, call notes,
//      recording link (connected calls only)
//   3. the user's rule for this result, resolved at launch and stored in the
//      session (state.leapcrm_rules): move the job's stage and/or create a
//      follow-up task
// Each PhoneBurner call id is handled once: a repeat (webhook retry or
// replay) is skipped entirely, so it can't add notes/tasks or count twice.
//
// Not written yet: customer flags (e.g. adding DNC on a "Do Not Call"
// result). Leap's only way is PUT /customers/{id}, which re-sends the whole
// record and may blank fields; it ships in its own PR once proven on a test
// customer. Rules with add_flag_id are logged as leapcrm_call_log.flag_skipped.
//
// Transcripts are not sent to Leap (no api_transcript callback at launch).

require_once __DIR__ . '/leapcrm_helpers.php';

/**
 * $send is for tests only: a stand-in for leapcrm_api_send (same signature).
 */
function leapcrm_log_call(array $state, array $payload, array $lastCall, string $status, ?callable $send = null): void {
  $send = $send ?? 'leapcrm_api_send';
  $clientId = (string)($state['client_id'] ?? '');
  $cidHash  = substr(hash('sha256', $clientId), 0, 12);
  $callId   = $payload['call_id'] ?? ($lastCall['call_id'] ?? null);

  // ---------------------------------------------------------------------------
  // Which job was called (tier 3 asks PhoneBurner for the contact record)
  // ---------------------------------------------------------------------------
  $pbLookup = function (string $pbUserId) use ($clientId): ?array {
    $pat = load_pb_token($clientId);
    if (!$pat) return null;
    list($pbInfo, $pbResp) = pb_api_call($pat, 'GET', '/contacts/' . rawurlencode($pbUserId));
    if ((int)($pbInfo['http_code'] ?? 0) !== 200 || !is_array($pbResp)) {
      $fail = describe_api_failure($pbInfo, $pbResp);
      _pb_write_api_log('leapcrm_call_log.pb_lookup.error', [
        'client_id_hash' => substr(hash('sha256', $clientId), 0, 12),
        'status'         => $fail['status'],
        'provider_msg'   => $fail['message'],
        'body_snippet'   => $fail['body_snippet'],
        'curl_error'     => $fail['curl_error'],
      ]);
      return null;
    }
    $rec = $pbResp['contacts']['contacts'][0] ?? ($pbResp['contacts'][0] ?? null);
    return is_array($rec) ? $rec : null;
  };

  [$jobId, $via] = leapcrm_resolve_called_job($state, $payload, $pbLookup);
  if ($jobId === null) {
    api_log('leapcrm_call_log.skip', [
      'client_id_hash' => $cidHash,
      'reason'         => 'job_not_in_contacts_map',
      'call_id'        => $callId,
    ]);
    return;
  }
  $row        = $state['contacts_map'][$jobId];
  $customerId = (string)($row['leap_customer_id'] ?? '');

  // ---------------------------------------------------------------------------
  // 1. Call history (before anything that talks to Leap)
  // ---------------------------------------------------------------------------
  $owner = leapcrm_calls_owner($state['member_user_id'] ?? null, $clientId);
  $callKey = (string)($callId ?? '');
  try {
    $history = leapcrm_calls_record($owner, $customerId, $callKey, time(), leapcrm_status_is_dnc($status));
  } catch (\Throwable $e) {
    $history = ['status' => 'error', 'done' => []];   // never lose the note over a history problem
  }
  // A repeat of a call we already handled: don't count it again, and only
  // retry the Leap writes that didn't succeed the first time.
  $isRepeat    = $history['status'] === 'repeat';
  $alreadyDone = $history['done'];
  $recorded    = $history['status'] === 'recorded';
  if (!$recorded && !$isRepeat) {
    api_log('leapcrm_call_log.history_error', [
      'client_id_hash' => $cidHash,
      'call_id'        => $callId,
      'owner_type'     => $owner[0],
      'has_customer'   => $customerId !== '',
    ]);
  }

  $tokens = load_leapcrm_tokens($clientId);
  $apiKey = is_array($tokens) ? (string)($tokens['api_key'] ?? '') : '';
  if ($apiKey === '') {
    api_log('leapcrm_call_log.skip', ['client_id_hash' => $cidHash, 'reason' => 'no_leap_key', 'call_id' => $callId]);
    return;
  }

  $logFail = function (string $what, array $info, $json) use ($cidHash, $callId) {
    $fail = describe_api_failure($info, $json);
    api_log('leapcrm_call_log.write_error', [
      'client_id_hash' => $cidHash,
      'call_id'        => $callId,
      'what'           => $what,
      'status'         => $fail['status'],
      'provider_msg'   => $fail['message'],
      'response'       => $fail['response'],
      'body_snippet'   => $fail['body_snippet'],
      'curl_error'     => $fail['curl_error'],
    ]);
  };
  $ok = fn(int $code) => $code >= 200 && $code < 300;

  // ---------------------------------------------------------------------------
  // What to write: the note, plus the user's rule for this result (resolved at
  // launch and stored in the session). On a repeat, only what didn't succeed.
  // ---------------------------------------------------------------------------
  $rules = is_array($state['leapcrm_rules'] ?? null) ? $state['leapcrm_rules'] : [];
  $rule  = leapcrm_rule_for_status($status, $rules);
  $todo  = ['note'];
  if ($rule !== null && ($rule['stage_code'] ?? '') !== '') $todo[] = 'stage';
  if ($rule !== null && !empty($rule['create_task']))      $todo[] = 'task';
  $todo = array_values(array_diff($todo, $alreadyDone));
  if ($isRepeat && !$todo) {
    api_log('leapcrm_call_log.skip', ['client_id_hash' => $cidHash, 'reason' => 'duplicate_call', 'call_id' => $callId]);
    return;
  }

  $duration = (int)($lastCall['duration'] ?? ($payload['duration'] ?? 0));
  $note = leapcrm_call_note($payload, $status, $duration);
  $done = [];

  // 2. Note on the job
  if (in_array('note', $todo, true)) {
    [$nCode, $nJson, , $nInfo] = $send($apiKey, 'POST', 'jobs/' . rawurlencode($jobId) . '/notes', ['note' => $note]);
    if ($ok($nCode)) $done[] = 'note'; else $logFail('note', $nInfo, $nJson);
  }

  // 3. Stage move
  if (in_array('stage', $todo, true)) {
    [$sCode, $sJson, , $sInfo] = $send($apiKey, 'POST', 'jobs/stage', [
      'job_id' => $jobId,
      'stage'  => $rule['stage_code'],
    ]);
    if ($ok($sCode)) $done[] = 'stage'; else $logFail('stage', $sInfo, $sJson);
  }

  // 4. Follow-up task, due N calendar days after the rep's own local date
  // (PB's start_time is the rep's local time; calendar math, so daylight
  // saving can't shift it).
  if (in_array('task', $todo, true)) {
    $due = leapcrm_task_due_date((string)($payload['start_time'] ?? ''), (int)($rule['task_due_days'] ?? 1));
    $taskFields = [
      'title'    => mb_substr('Follow up: ' . ($status !== '' ? $status : 'call'), 0, 100),
      'notes'    => $note,
      'job_id'   => $jobId,
      'due_date' => $due,
      'origin'   => 'PhoneBurner',
    ];
    // The Leap user picked in settings; otherwise the customer's rep. Verified
    // live: Leap rejects customer_rep with 412 when the customer has no rep.
    $taskUser = (int)($state['leapcrm_task_user_id'] ?? 0);
    if ($taskUser > 0) $taskFields['users'] = [(string)$taskUser];
    else $taskFields['assign_to_setting'] = ['customer_rep'];
    [$tCode, $tJson, , $tInfo] = $send($apiKey, 'POST', 'tasks', $taskFields);
    if ($ok($tCode)) $done[] = 'task'; else $logFail('task', $tInfo, $tJson);
  }

  if ($done && $callKey !== '') {
    try { leapcrm_calls_mark_done($owner, $callKey, $done, time()); } catch (\Throwable $e) { /* logged below via done[] */ }
  }

  if ($rule !== null && (int)($rule['add_flag_id'] ?? 0) > 0) {
    api_log('leapcrm_call_log.flag_skipped', ['client_id_hash' => $cidHash, 'call_id' => $callId, 'reason' => 'not_supported_yet']);
  }

  api_log('leapcrm_call_log', [
    'client_id_hash' => $cidHash,
    'call_id'        => $callId,
    'via'            => $via,
    'history'        => $history['status'],
    'repeat'         => $isRepeat,
    'note'           => in_array('note', $done, true) || in_array('note', $alreadyDone, true),
    'rule'           => $rule !== null,
    'done'           => $done,
    'failed'         => array_values(array_diff($todo, $done)),
  ]);
}
