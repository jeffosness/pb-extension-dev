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
//      task, and/or add a customer flag (flag writes are off until verified:
//      leapcrm_flag_write_enabled())
//
// Transcripts are not sent to Leap (no api_transcript callback at launch).

require_once __DIR__ . '/leapcrm_helpers.php';

function leapcrm_log_call(array $state, array $payload, array $lastCall, string $status): void {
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
  $recorded = $customerId !== '' && leapcrm_calls_record($owner, $customerId, time());
  if (!$recorded) {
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
  // 2. Note on the job
  // ---------------------------------------------------------------------------
  $duration = (int)($lastCall['duration'] ?? ($payload['duration'] ?? 0));
  $note = leapcrm_call_note($payload, $status, $duration);
  [$nCode, $nJson, , $nInfo] = leapcrm_api_send($apiKey, 'POST', 'jobs/' . rawurlencode($jobId) . '/notes', ['note' => $note]);
  $noteOk = $ok($nCode);
  if (!$noteOk) $logFail('note', $nInfo, $nJson);

  // ---------------------------------------------------------------------------
  // 3. The user's rule for this result
  // ---------------------------------------------------------------------------
  $rules = is_array($state['leapcrm_rules'] ?? null) ? $state['leapcrm_rules'] : [];
  $rule  = leapcrm_rule_for_status($status, $rules);
  $done  = [];

  if ($rule !== null && ($rule['stage_code'] ?? '') !== '') {
    [$sCode, $sJson, , $sInfo] = leapcrm_api_send($apiKey, 'POST', 'jobs/stage', [
      'job_id' => $jobId,
      'stage'  => $rule['stage_code'],
    ]);
    if ($ok($sCode)) $done[] = 'stage'; else $logFail('stage', $sInfo, $sJson);
  }

  if ($rule !== null && !empty($rule['create_task'])) {
    $due = gmdate('Y-m-d', time() + 86400 * (int)($rule['task_due_days'] ?? 1));
    [$tCode, $tJson, , $tInfo] = leapcrm_api_send($apiKey, 'POST', 'tasks', [
      'title'             => mb_substr('Follow up: ' . ($status !== '' ? $status : 'call'), 0, 100),
      'notes'             => $note,
      'job_id'            => $jobId,
      'due_date'          => $due,
      'origin'            => 'PhoneBurner',
      // Leap assigns it to the customer's rep (no Leap user id needed).
      'assign_to_setting' => ['customer_rep'],
    ]);
    if ($ok($tCode)) $done[] = 'task'; else $logFail('task', $tInfo, $tJson);
  }

  if ($rule !== null && (int)($rule['add_flag_id'] ?? 0) > 0) {
    if (leapcrm_flag_write_enabled() && $customerId !== '') {
      // Enabled only after the customer-update write is verified (see the gate).
      $flagOk = leapcrm_add_customer_flag($apiKey, $customerId, (int)$rule['add_flag_id'], $logFail);
      if ($flagOk) $done[] = 'flag';
    } else {
      api_log('leapcrm_call_log.flag_skipped', ['client_id_hash' => $cidHash, 'call_id' => $callId, 'reason' => 'flag_write_disabled']);
    }
  }

  api_log('leapcrm_call_log', [
    'client_id_hash' => $cidHash,
    'call_id'        => $callId,
    'via'            => $via,
    'history'        => $recorded,
    'note'           => $noteOk,
    'rule'           => $rule !== null,
    'done'           => $done,
  ]);
}

/**
 * Add one flag to a Leap customer: read the record, then PUT it back with the
 * flag merged in (PUT requires first_name + phones, so the record is re-sent).
 * Only reachable when leapcrm_flag_write_enabled() is true.
 */
function leapcrm_add_customer_flag(string $apiKey, string $customerId, int $flagId, callable $logFail): bool {
  [$gCode, $gJson, , $gInfo] = leapcrm_api_get_json($apiKey, 'customers/' . rawurlencode($customerId) . '?includes[]=phones&includes[]=flags');
  $c = is_array($gJson['data'] ?? null) ? $gJson['data'] : null;
  if ($gCode !== 200 || $c === null) { $logFail('flag_read', $gInfo, $gJson); return false; }

  $flagIds = [];
  foreach (is_array($c['flags']['data'] ?? null) ? $c['flags']['data'] : [] as $f) {
    if (!empty($f['id'])) $flagIds[] = (int)$f['id'];
  }
  if (in_array($flagId, $flagIds, true)) return true;
  $flagIds[] = $flagId;

  $fields = [
    'first_name'    => (string)($c['first_name'] ?? ''),
    'last_name'     => (string)($c['last_name'] ?? ''),
    'email'         => (string)($c['email'] ?? ''),
    'company_name'  => (string)($c['company_name'] ?? ''),
    'is_commercial' => (int)($c['is_commercial'] ?? 0),
    'note'          => (string)($c['note'] ?? ''),
    'flag_ids'      => $flagIds,
    'phones'        => [],
  ];
  foreach (is_array($c['phones']['data'] ?? null) ? $c['phones']['data'] : [] as $p) {
    $fields['phones'][] = ['label' => (string)($p['label'] ?? 'phone'), 'number' => (string)($p['number'] ?? '')];
  }
  if (!empty($c['referred_by_type'])) {
    $fields['referred_by_type'] = (string)$c['referred_by_type'];
    $fields['referred_by_id']   = (string)($c['referred_by_id'] ?? '');
    $fields['referred_by_note'] = (string)($c['referred_by_note'] ?? '');
  }

  [$pCode, $pJson, , $pInfo] = leapcrm_api_send($apiKey, 'PUT', 'customers/' . rawurlencode($customerId), $fields);
  if ($pCode < 200 || $pCode >= 300) { $logFail('flag', $pInfo, $pJson); return false; }
  return true;
}
