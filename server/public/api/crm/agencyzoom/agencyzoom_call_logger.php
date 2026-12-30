<?php
// server/public/api/crm/agencyzoom/agencyzoom_call_logger.php
//
// Logs each PhoneBurner call back to AgencyZoom (GH #277). Called from
// webhooks/call_done.php when crm_name === 'agencyzoom'. Sessions still launch
// from the L2 task-list scan (dialsession_from_scan.php, contacts_map keyed by
// lead id); this only runs for reps who connected AgencyZoom in Settings.
//
// In AgencyZoom a call activity IS a task of type "call", so per call:
//   1. This session already picked/created a task for this lead (the rep is
//      dialing the lead's 2nd or 3rd number) → add this call to THAT task.
//      One task per lead per session, however many numbers get dialed.
//   2. Else: the lead's OLDEST open call task due today or earlier and assigned
//      to this rep → add the call, then complete it.
//   3. Else: create a new "Call" task with the call block and complete it.
// Every outcome closes the task (no-answer included); the outcome is written
// in the block. A rep who turned off "Close my call tasks" in Settings
// (close_tasks: false, az_close_tasks_enabled) skips step 2: the lead's first
// call in a session creates its own completed task (step 1 still applies) and
// their scheduled tasks stay open. See
// agencyzoom_helpers.php for the API gotchas.
//
// Durability: the chosen task is checkpointed in the task doc BEFORE any write,
// a task is completed only after its comments landed, and an unfinished
// completion is retried on every later touch. A transient AgencyZoom failure
// (5xx/429/timeout/refresh hiccup) queues the call (azcall_*.json in the
// transcript store) for scripts/cron/agencyzoom_call_retry.php: 5m, 15m, 1h.
// Re-running is idempotent: the block is keyed by PB's call_id.
//
// Webhook context: must never api_error()/exit non-200 (PhoneBurner would
// retry and double-log). Failures are logged with AgencyZoom's own error text.

require_once __DIR__ . '/agencyzoom_helpers.php';

const AZ_CALL_RETRY_BACKOFF = [300, 900, 3600];

/**
 * @param array  $state    Session state (client_id, session_token, contacts_map)
 * @param array  $payload  Raw call_done webhook payload from PhoneBurner
 * @param array  $lastCall Parsed call data (status, duration, connected, call_id)
 * @param string $status   PB disposition status text (e.g. "No Answer")
 */
function agencyzoom_log_call(array $state, array $payload, array $lastCall, string $status): void {
  $clientId = (string)($state['client_id'] ?? '');
  $session  = (string)($state['session_token'] ?? '');
  if ($clientId === '' || $session === '') {
    api_log('agencyzoom_call_log.skip', ['reason' => 'no_client_or_session_in_state']);
    return;
  }

  // Not connected = an L2-only AgencyZoom user. Nothing to do.
  if (!is_file(agencyzoom_token_path($clientId))) return;

  $leadId = agencyzoom_resolve_called_lead($state, $payload, $clientId);
  if ($leadId === null) return; // logged inside

  $callId    = is_scalar($lastCall['call_id'] ?? null) ? (string)$lastCall['call_id'] : '';
  $connected = strtolower((string)($payload['connected'] ?? '0')) === '1';
  $input = [
    'client_id'     => $clientId,
    'doc_key'       => az_task_doc_key($session, $leadId),
    'lead_id'       => $leadId,
    'call_key'      => 'call:' . ($callId !== '' ? $callId : bin2hex(random_bytes(6))),
    'status'        => $status,
    'duration'      => (int)($lastCall['duration'] ?? 0),
    'start_time'    => (string)($payload['start_time'] ?? ''),
    // PB only provides a public recording for connected calls.
    'recording_url' => $connected ? (string)($payload['recording_url_public'] ?? '') : '',
    'notes'         => array_values(array_filter(array_map(
      fn($n) => is_scalar($n) ? trim((string)$n) : '',
      is_array($payload['call_notes'] ?? null) ? $payload['call_notes'] : []
    ), 'strlen')),
  ];

  // Register the transcript target FIRST: the transcript webhook can arrive
  // while our AgencyZoom writes (or a queued retry) are still pending. If the
  // task doc isn't ready yet the transcript logger fails and the transcript
  // retry queue tries again later.
  $txKey = transcript_dial_target_key($callId !== '' ? $callId : null, $session);
  if ($txKey !== null) {
    transcript_target_store($txKey, [
      'provider'  => 'agencyzoom',
      'client_id' => $clientId,
      'lead_id'   => $leadId,
      'doc_key'   => $input['doc_key'],
      'call_key'  => $input['call_key'],
      // Bound to this session; transcript_done.php checks the same token.
      's_hash'    => hash('sha256', $session),
    ]);
  }

  if (agencyzoom_apply_call($input) === 'retry') {
    agencyzoom_call_retry_store($input);
  }
}

/**
 * Log a click-to-call (softphone) call: the SESSION-LESS path. Called from
 * webhooks/softphone_call_done.php with client_id recovered from the CTC intent
 * bridge and the AgencyZoom lead id the pill carried (contact.crm_id).
 *
 * Same engine as dial sessions (agencyzoom_apply_call): closes the lead's oldest
 * open call task due today or earlier, else creates one; retry queue; rep edits
 * win. With no session, each CTC call is its own "session" (task doc keyed by
 * the softphone call_id), so every click-to-call call counts as one attempt.
 *
 * Softphone envelope (real capture in softphone_call_done.php's header): UUID
 * call_id, no `connected` field, contact = {crm_name, crm_id, phone}. The
 * recording is sent whenever present (PB only makes one for connected calls).
 */
function agencyzoom_log_ctc_call(string $client_id, string $leadId, array $payload, string $status): bool {
  if ($client_id === '' || !ctype_digit($leadId)) {
    api_log('agencyzoom_ctc_log.skip', ['reason' => 'bad_client_id_or_lead_id']);
    return false;
  }
  if (!is_file(agencyzoom_token_path($client_id))) {
    api_log('agencyzoom_ctc_log.skip', ['reason' => 'not_connected']);
    return false;
  }
  $callId = is_string($payload['call_id'] ?? null) ? $payload['call_id'] : '';
  if ($callId === '') {
    api_log('agencyzoom_ctc_log.skip', ['reason' => 'no_call_id']);
    return false;
  }

  $input = [
    'client_id'     => $client_id,
    'doc_key'       => az_task_doc_key('ctc:' . $callId, $leadId),
    'lead_id'       => $leadId,
    'call_key'      => 'call:' . $callId,
    'status'        => $status,
    'duration'      => (int)($payload['duration'] ?? 0),
    'start_time'    => (string)($payload['start_time'] ?? ''),
    'recording_url' => (string)($payload['recording_url_public'] ?? ''),
    'notes'         => array_values(array_filter(array_map(
      fn($n) => is_scalar($n) ? trim((string)$n) : '',
      is_array($payload['call_notes'] ?? null) ? $payload['call_notes'] : []
    ), 'strlen')),
  ];

  // Transcript target keyed by the softphone call_id (a UUID). The
  // softphone_transcript webhook is HMAC-signed; `source` keeps this target
  // unusable from the dial-session receiver, and `crm_id` must match the
  // signed payload's contact. Stored before the writes (see agencyzoom_log_call).
  transcript_target_store($callId, [
    'provider'  => 'agencyzoom',
    'source'    => 'softphone',
    'client_id' => $client_id,
    'crm_id'    => $leadId,
    'lead_id'   => $leadId,
    'doc_key'   => $input['doc_key'],
    'call_key'  => $input['call_key'],
  ]);

  $result = agencyzoom_apply_call($input);
  if ($result === 'retry') agencyzoom_call_retry_store($input);
  api_log('agencyzoom_ctc_log', [
    'client_id_hash' => substr(hash('sha256', $client_id), 0, 12),
    'lead_id'        => (int)$leadId,
    'result'         => $result,
    'source'         => 'click_to_call',
  ]);
  return $result === 'done';
}

/**
 * Do (or finish) logging one call. Safe to re-run with the same input.
 * Returns 'done', 'retry' (transient failure — queue it) or 'skip' (nothing
 * more can be done: disconnected, needs reconnect, unrecoverable).
 */
function agencyzoom_apply_call(array $in): string {
  $clientId = (string)$in['client_id'];
  $leadId   = (string)$in['lead_id'];
  $docKey   = (string)$in['doc_key'];
  $log = [
    'client_id_hash' => substr(hash('sha256', $clientId), 0, 12),
    'lead_id'        => (int)$leadId,
    'pb_status'      => (string)$in['status'],
  ];

  $reason = null;
  $jwt = az_get_access_token($clientId, $reason);
  if ($jwt === null) {
    api_log('agencyzoom_call_log.skip', $log + ['reason' => 'no_token:' . $reason]);
    return $reason === 'refresh_failed' ? 'retry' : 'skip';
  }
  $assigneeId = az_ensure_assignee_id($clientId, $jwt);
  // Read at apply time (not stored in $in), so a queued retry follows the
  // setting as it is now. Only matters before this lead's task is chosen.
  $closeTasks = az_close_tasks_enabled(load_agencyzoom_tokens($clientId));

  $block = [
    'key'  => (string)$in['call_key'],
    'html' => az_build_call_block([
      'status'        => (string)$in['status'],
      'duration'      => (int)$in['duration'],
      'start_time'    => (string)$in['start_time'],
      'recording_url' => (string)$in['recording_url'],
      'notes'         => (array)$in['notes'],
    ]),
  ];

  $r = az_with_lead_lock($clientId, $leadId, function () use ($in, $jwt, $leadId, $docKey, $assigneeId, $closeTasks, $block, $log) {
    $doc = az_task_doc_load($docKey);
    $path = 'appended_same_session';
    $justCreated = false;

    if (!is_array($doc) || empty($doc['task_id'])) {
      $picked = null;
      if ($closeTasks) {
        list($code, $tasks, $raw, $info) = az_http('GET', 'leads/' . $leadId . '/tasks', null, $jwt);
        if ($code !== 200 || !is_array($tasks)) {
          // Don't fall through to creating a task: if the read failed we can't
          // know there's no open one, and we'd leave it open AND add a duplicate.
          az_log_failure('agencyzoom_call_log.tasks_read_error', $info, $tasks, $log);
          return ['path' => 'tasks_read_failed', 'result' => 'retry', 'task_id' => null];
        }
        $picked = az_pick_task($tasks, $assigneeId, az_today_ymd((string)$in['start_time']));
      }

      if ($picked !== null) {
        $path = 'closed_existing';
        $doc = [
          'lead_id'       => $leadId,
          'task_id'       => (int)$picked['id'],
          'task_source'   => 'existing',
          'original_html' => (string)($picked['comments'] ?? ''),
          // Baseline for az_write_task's "did the rep edit it?" check, so even
          // a retried first write never overwrites edits made in between.
          'last_render'   => (string)($picked['comments'] ?? ''),
          'blocks'        => [],
          'completed'     => false,
        ];
      } else {
        $path = 'created';
        $doc = [
          'lead_id'       => $leadId,
          'task_source'   => 'created',
          'original_html' => '',
          'blocks'        => [$block],
          'completed'     => false,
        ];
        $body = [
          'title'        => 'Call',
          'type'         => 'call',
          'leadId'       => (int)$leadId,
          'comments'     => az_render_task_comments($doc),
          // PB's start_time is the rep's local time, the clock AgencyZoom shows.
          'dueDatetime'  => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$in['start_time'])
            ? (string)$in['start_time']
            : (new DateTimeImmutable('now', new DateTimeZone('America/Los_Angeles')))->format('Y-m-d H:i:s'),
          'timeSpecific' => true,
        ];
        if ($assigneeId !== null) $body['assigneeId'] = $assigneeId;
        list($code, $json, $raw, $info) = az_http('POST', 'tasks', $body, $jwt);
        $newId = ($code >= 200 && $code < 300 && is_array($json)) ? (int)($json['id'] ?? 0) : 0;
        if ($newId <= 0) {
          az_log_failure('agencyzoom_call_log.task_create_error', $info, $json, $log);
          // A 4xx won't get better on retry; anything else might.
          $permanent = $code >= 400 && $code < 500 && $code !== 429;
          return ['path' => 'create_failed', 'result' => $permanent ? 'skip' : 'retry', 'task_id' => null];
        }
        $doc['task_id'] = $newId;
        $doc['last_render'] = $body['comments'];
        $justCreated = true;
      }

      // Checkpoint the chosen task before anything else can fail, so a retry
      // (or the lead's next number) reuses it instead of closing another.
      if (!az_task_doc_save($docKey, $doc)) {
        // Without the doc a retry would pick/create a second task. Existing:
        // nothing written yet, so retrying is safe. Created: the call is
        // already on AgencyZoom, so finish it now (complete) and stop.
        if ($justCreated) agencyzoom_complete_task($jwt, (int)$doc['task_id'], $log);
        return ['path' => $path . '_doc_save_failed', 'result' => $justCreated ? 'skip' : 'retry', 'task_id' => $doc['task_id']];
      }
    }

    // Add this call's block (no-op for a task we just created with it).
    if (!$justCreated && az_doc_find_block($doc, $block['key']) === null) {
      $doc = az_doc_upsert_block($doc, $block);
      if (!az_write_task($jwt, $doc, $block['html'], $log)) {
        // Remove the unwritten block so the retry writes it (not a no-op).
        $doc['blocks'] = array_values(array_filter($doc['blocks'], fn($b) => ($b['key'] ?? null) !== $block['key']));
        az_task_doc_save($docKey, $doc);
        return ['path' => $path . '_write_failed', 'result' => 'retry', 'task_id' => $doc['task_id']];
      }
      az_task_doc_save($docKey, $doc);
    }

    // Close it only now that the call is on it; finishes a completion an
    // earlier attempt couldn't.
    if (empty($doc['completed'])) {
      if (!agencyzoom_complete_task($jwt, (int)$doc['task_id'], $log)) {
        return ['path' => $path . '_complete_failed', 'result' => 'retry', 'task_id' => $doc['task_id']];
      }
      $doc['completed'] = true;
      az_task_doc_save($docKey, $doc);
    }
    return ['path' => $path, 'result' => 'done', 'task_id' => $doc['task_id']];
  });

  // 'outcome', not 'path': api_log() adds its own `path` (the request URL),
  // which overwrote ours in the 2026-12-05 dev logs.
  api_log('agencyzoom_call_log', $log + [
    'outcome'       => $r['path'],
    'result'        => $r['result'],
    'task_id'       => $r['task_id'],
    'has_recording' => strpos($block['html'], 'Listen to recording') !== false,
    'has_notes'     => !empty($in['notes']),
    'has_assignee'  => $assigneeId !== null,
    'close_tasks'   => $closeTasks,
  ]);
  return $r['result'];
}

/** PUT tasks/{id}/completed. Returns true on success. */
function agencyzoom_complete_task(string $jwt, int $taskId, array $logCtx): bool {
  list($code, $json, $raw, $info) = az_http('PUT', 'tasks/' . $taskId . '/completed', null, $jwt);
  $ok = $code >= 200 && $code < 300 && is_array($json) && !empty($json['result']);
  if (!$ok) az_log_failure('agencyzoom_call_log.complete_error', $info, $json, $logCtx + ['task_id' => $taskId]);
  return $ok;
}

// ---------------------------------------------------------------------------
// Retry queue (azcall_*.json in the transcript store: 0600, outside the
// webroot, swept after 7 days with everything else there)
// ---------------------------------------------------------------------------

function agencyzoom_call_retry_path(array $in): ?string {
  $name = 'azcall_' . substr(hash('sha256', (string)$in['doc_key'] . '|' . (string)$in['call_key']), 0, 40) . '.json';
  return safe_file_path(transcripts_dir(), $name);
}

function agencyzoom_call_retry_store(array $in, int $attempts = 0): void {
  $path = agencyzoom_call_retry_path($in);
  try {
    if ($path === null) throw new Exception('bad path');
    atomic_write_json($path, [
      'input'    => $in,
      'attempts' => $attempts,
      'next_at'  => time() + AZ_CALL_RETRY_BACKOFF[min($attempts, count(AZ_CALL_RETRY_BACKOFF) - 1)],
    ]);
  } catch (\Throwable $e) {
    _pb_write_api_log('agencyzoom_call_retry.store_failed', ['message' => $e->getMessage()]);
  }
}

/** Run due call retries (scripts/cron/agencyzoom_call_retry.php). */
function agencyzoom_call_retry_run(?int $now = null): array {
  $now = $now ?? time();
  $stats = ['ok' => 0, 'failed' => 0, 'gave_up' => 0, 'dropped' => 0];
  foreach (glob(transcripts_dir() . '/azcall_*.json') ?: [] as $file) {
    $item = json_decode((string)@file_get_contents($file), true);
    if (!is_array($item) || !is_array($item['input'] ?? null)) { @unlink($file); continue; }
    if ((int)($item['next_at'] ?? 0) > $now) continue;

    $res = agencyzoom_apply_call($item['input']);
    $attempts = (int)($item['attempts'] ?? 0) + 1;
    if ($res === 'done') { @unlink($file); $stats['ok']++; continue; }
    if ($res === 'skip') { @unlink($file); $stats['dropped']++; continue; }
    if ($attempts >= count(AZ_CALL_RETRY_BACKOFF)) {
      @unlink($file);
      $stats['gave_up']++;
      _pb_write_api_log('agencyzoom_call_retry.gave_up', [
        'client_id_hash' => substr(hash('sha256', (string)$item['input']['client_id']), 0, 12),
        'lead_id'        => (int)$item['input']['lead_id'],
        'attempts'       => $attempts,
      ]);
      continue;
    }
    $item['attempts'] = $attempts;
    $item['next_at']  = $now + AZ_CALL_RETRY_BACKOFF[$attempts];
    try { atomic_write_json($file, $item); } catch (\Throwable $e) {}
    $stats['failed']++;
  }
  return $stats;
}

/**
 * Find the AgencyZoom lead id this call was for. contacts_map is keyed by lead
 * id (the scanner's crm_identifier). PhoneBurner's call_done does NOT carry
 * external_crm_data (see reference_pb_webhook_contact_id_lookup), so, in order:
 *   1. external_crm_data / external_crm on the payload, if PB ever sends it;
 *   2. payload.contact.external_id: the scan launch (dialsession_from_scan.php)
 *      sets each PB contact's external_id to the lead id, so this is the
 *      normal match for AgencyZoom;
 *   3. GET /contacts/{user_id} on PB, whose record is NESTED under
 *      contacts.contacts[0] (same handling as hs_call_logger.php).
 * Only contacts_map keys count, and an external_crm_data row naming a
 * DIFFERENT crm_name is ignored (a PB contact can carry another CRM's id that
 * collides with a lead id here). Returns the numeric lead id, or null (logged).
 */
function agencyzoom_resolve_called_lead(array $state, array $payload, string $clientId): ?string {
  $contactsMap = is_array($state['contacts_map'] ?? null) ? $state['contacts_map'] : [];
  $pick = function ($ecd) use ($contactsMap): ?string {
    if (!is_array($ecd)) return null;
    foreach ($ecd as $row) {
      if (!is_array($row)) continue;
      $name = strtolower(trim((string)($row['crm_name'] ?? '')));
      if ($name !== '' && $name !== 'agencyzoom') continue;
      $id = trim((string)($row['crm_id'] ?? ''));
      if ($id !== '' && isset($contactsMap[$id])) return $id;
    }
    return null;
  };

  $found = null;
  $via   = null;
  foreach ([
    $payload['external_crm'] ?? null,
    $payload['external_crm_data'] ?? null,
    $payload['contact']['external_crm'] ?? null,
    $payload['contact']['external_crm_data'] ?? null,
  ] as $ecd) {
    $found = $pick($ecd);
    if ($found !== null) { $via = 'payload_ecd'; break; }
  }

  if ($found === null) {
    $ext = trim((string)($payload['contact']['external_id'] ?? $payload['external_id'] ?? ''));
    if ($ext !== '' && isset($contactsMap[$ext])) { $found = $ext; $via = 'external_id'; }
  }

  $pbUserId = trim((string)($payload['contact']['user_id'] ?? $payload['user_id'] ?? ''));
  if ($found === null && $pbUserId !== '') {
    $pat = load_pb_token($clientId);
    if ($pat) {
      // One quick retry on a transient failure rather than lose the call.
      list($pbInfo, $pbResp) = pb_api_call($pat, 'GET', '/contacts/' . rawurlencode($pbUserId));
      $pbCode = (int)($pbInfo['http_code'] ?? 0);
      if ($pbCode === 0 || $pbCode === 429 || $pbCode >= 500) {
        sleep(1);
        list($pbInfo, $pbResp) = pb_api_call($pat, 'GET', '/contacts/' . rawurlencode($pbUserId));
      }
      if ((int)($pbInfo['http_code'] ?? 0) === 200 && is_array($pbResp)) {
        $rec = $pbResp['contacts']['contacts'][0] ?? ($pbResp['contacts'][0] ?? null) ?? $pbResp;
        $found = is_array($rec) ? $pick($rec['external_crm_data'] ?? $rec['external_crm'] ?? null) : null;
        if ($found !== null) $via = 'pb_lookup';
      } else {
        $fail = describe_api_failure($pbInfo, $pbResp);
        _pb_write_api_log('agencyzoom_call_log.pb_lookup.error', [
          'status'       => $fail['status'],
          'provider_msg' => $fail['message'],
          'body_snippet' => $fail['body_snippet'],
          'curl_error'   => $fail['curl_error'],
        ]);
      }
    }
  }

  if ($found === null || !ctype_digit($found)) {
    api_log('agencyzoom_call_log.skip', [
      'reason'          => $found === null ? 'contact_not_in_contacts_map' : 'non_numeric_lead_id',
      'map_keys'        => count($contactsMap),
      'has_external_id' => trim((string)($payload['contact']['external_id'] ?? '')) !== '',
      'has_pb_user_id'  => $pbUserId !== '',
    ]);
    return null;
  }
  _pb_write_api_log('agencyzoom_call_log.resolved', ['via' => $via]);
  return $found;
}
