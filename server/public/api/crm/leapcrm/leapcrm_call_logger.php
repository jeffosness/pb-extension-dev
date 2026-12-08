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
//      session (state.leapcrm_rules): move the job's stage, create a follow-up
//      task, and/or add a customer flag (DNC on "Do Not Call" by default)
// Each PhoneBurner call id is handled once: a repeat (webhook retry or
// replay) is skipped entirely, so it can't add notes/tasks or count twice.
//
// Customer flags: Leap's only way is PUT /customers/{id}, which replaces the
// whole record, so leapcrm_add_customer_flag_verified() re-sends everything,
// re-reads, and undoes the write if anything besides the flag changed.
//
// Transcripts are not sent to Leap (no api_transcript callback at launch).

require_once __DIR__ . '/leapcrm_helpers.php';

/**
 * $send / $get are for tests only: stand-ins for leapcrm_api_send /
 * leapcrm_api_get_json (same signatures, $get without the key).
 */
function leapcrm_log_call(array $state, array $payload, array $lastCall, string $status, ?callable $send = null, ?callable $get = null): void {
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
    $history = leapcrm_calls_record($owner, $customerId, $callKey, time());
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
  // Flags to add: the Do Not Call flag on a DNC result (its own setting, so
  // saved result rules can never switch it off) plus the rule's flag.
  $flagsToAdd = [];
  $dncFlag = (int)($state['leapcrm_dnc_flag_id'] ?? 0);
  if ($dncFlag > 0 && leapcrm_status_is_dnc($status)) $flagsToAdd[] = $dncFlag;
  if ($rule !== null && (int)($rule['add_flag_id'] ?? 0) > 0) $flagsToAdd[] = (int)$rule['add_flag_id'];
  $flagsToAdd = array_values(array_unique($flagsToAdd));
  foreach ($flagsToAdd as $fid) $todo[] = 'flag:' . $fid;   // tracked per flag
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

  // 5. Customer flags: the Do Not Call flag (its own setting, applied on any
  // "Do Not Call" / "DNC" / "Do Not Contact" result whatever rules are saved)
  // plus a flag from the result's rule. Leap only allows whole-record
  // customer writes, so leapcrm_add_customer_flag_verified() re-sends
  // everything, re-reads, and puts the original back if anything else
  // changed. If a flag can't be added safely, a note on the job asks for it
  // by hand, so the request is never lost (nothing is remembered on our side).
  //
  // Concurrency: one flag step per customer at a time (file lock). Without
  // the lock we don't write at all (two whole-record writes could undo each
  // other); a resend retries. Each flag is tracked separately ('flag:<id>'),
  // re-checked AFTER taking the lock and saved before releasing it, so an
  // overlapping or later resend never repeats a write or a note.
  $flagTodo = array_values(array_filter($todo, fn($op) => strpos($op, 'flag:') === 0));
  if ($flagTodo) {
    $lock = false;
    if ($customerId !== '' && $callKey !== '') {
      $lockPath = dirname(leapcrm_calls_path($owner)) . '/flaglock_' . preg_replace('/[^0-9A-Za-z_-]/', '', $customerId) . '.lock';
      $lock = @fopen($lockPath, 'c');
      if ($lock !== false && !@flock($lock, LOCK_EX)) { fclose($lock); $lock = false; }
      if ($lock !== false) @chmod($lockPath, 0600);
    }
    if ($lock === false) {
      api_log('leapcrm_call_log.flag_error', [
        'client_id_hash' => $cidHash, 'call_id' => $callId,
        'result' => 'skipped', 'step' => $customerId === '' ? 'no_customer' : ($callKey === '' ? 'no_call_id' : 'lock_unavailable'),
      ]);
    } else {
      try {
        $doneNow  = leapcrm_calls_done_ops($owner, $callKey);
        // History unreadable: flag writes are still safe to try (a repeat just
        // finds the flag already there), but a "please add it" note could
        // repeat on every resend, so those are skipped and logged instead.
        $historyKnown = $doneNow !== null;
        $doneNow = $doneNow ?? [];
        $getFn    = $get ?? fn(string $p) => leapcrm_api_get_json_retry($apiKey, $p, 8);
        $sendFn   = fn(string $m, string $p, array $f) => $send($apiKey, $m, $p, $f);
        $titles   = (array)($state['leapcrm_flag_titles'] ?? []);
        foreach ($flagTodo as $op) {
          if (in_array($op, $doneNow, true)) continue;   // an overlapping delivery already did it
          $flagId = (int)substr($op, 5);
          $r = leapcrm_add_customer_flag_verified($getFn, $sendFn, $customerId, $flagId);
          if (in_array($r['result'], ['added', 'already'], true)) {
            $done[] = $op;
            leapcrm_calls_mark_done($owner, $callKey, [$op], time());
            continue;
          }

          $damage = in_array($r['result'], ['restore_incomplete'], true);
          api_log($damage ? 'leapcrm_call_log.flag_restore_incomplete' : 'leapcrm_call_log.flag_error', [
            'client_id_hash' => $cidHash,
            'call_id'        => $callId,
            'flag_id'        => $flagId,
            'result'         => $r['result'],
            'step'           => $r['step'],
            'changed_fields' => array_slice($r['changed'], 0, 20),   // field names only
            'left_fields'    => array_slice($r['left'], 0, 20),
            'status'         => $r['http'],
            'provider_msg'   => $r['provider_msg'],
          ]);
          $title = isset($titles[$flagId]) ? 'the "' . $titles[$flagId] . '" flag' : 'a flag';
          $msg = 'PhoneBurner: this call was marked "' . $status . '", but ' . $title
            . ' could not be added to the customer automatically. Please add it in Leap.';
          if ($damage) {
            $msg .= ' Also please check these customer details, which may have changed: '
              . implode(', ', array_slice($r['left'], 0, 10)) . '.';
          }
          if (!$historyKnown) continue;   // logged above; no note (could repeat)
          [$fCode] = $send($apiKey, 'POST', 'jobs/' . rawurlencode($jobId) . '/notes', ['note' => $msg]);
          if ($ok($fCode)) {
            // Handled once the "please add it" note is on the job.
            $done[] = $op;
            leapcrm_calls_mark_done($owner, $callKey, [$op], time());
          }
        }
      } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
      }
    }
  }

  // Remember what succeeded (incl. the flag step) so a resend of this call
  // only retries what didn't.
  if ($done && $callKey !== '') {
    try { leapcrm_calls_mark_done($owner, $callKey, $done, time()); } catch (\Throwable $e) { /* logged below via done[] */ }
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
