<?php
// server/public/api/crm/agencyzoom/agencyzoom_transcript_logger.php
//
// Adds PhoneBurner's AI summary + transcript to the AgencyZoom task the call
// was logged on (GH #277). Called via transcript_apply() (utils.php) from
// webhooks/transcript_done.php and the transcript retry cron, when the target
// written by agencyzoom_log_call() says provider === 'agencyzoom':
//   { provider, client_id, lead_id, doc_key, call_key, s_hash }
//
// The task is usually completed by now and has dropped out of the lead's task
// list, and GET tasks/{id} strips HTML, so we render from our task doc: the
// transcript becomes a block right under its call's block, and the whole
// comments HTML is PUT back (az_write_task). If the rep edited the task in
// AgencyZoom since our last write, the transcript goes on as a lead note
// instead so their text isn't overwritten.
//
// PB re-sends a transcript when its AI summary arrives or changes, usually
// without segments; and a queued original can be replayed AFTER that update.
// The block keeps its summary and transcript halves separately, and each
// delivery only replaces the half it carries, so neither order loses text.

require_once __DIR__ . '/agencyzoom_helpers.php';

/**
 * @return bool true on a successful AgencyZoom write (false → caller queues a retry)
 */
function agencyzoom_log_transcript(array $target, array $payload, bool $isUpdate = false): bool {
  $clientId = (string)($target['client_id'] ?? '');
  $leadId   = (string)($target['lead_id'] ?? '');
  $docKey   = (string)($target['doc_key'] ?? '');
  $callKey  = (string)($target['call_key'] ?? '');
  if ($clientId === '' || !ctype_digit($leadId) || $docKey === '' || strpos($callKey, 'call:') !== 0) {
    api_log('agencyzoom_transcript_log.skip', ['reason' => 'incomplete_target']);
    return false;
  }
  $clientHash = substr(hash('sha256', $clientId), 0, 12);

  $reason = null;
  $jwt = az_get_access_token($clientId, $reason);
  if ($jwt === null) {
    api_log('agencyzoom_transcript_log.skip', ['reason' => 'no_token:' . $reason, 'client_id_hash' => $clientHash]);
    return false;
  }

  list($summaryHtml, $transcriptHtml) = az_build_transcript_parts(
    (string)($payload['summary'] ?? ''),
    is_array($payload['transcript'] ?? null) ? $payload['transcript'] : []
  );
  if ($summaryHtml === '' && $transcriptHtml === '') {
    api_log('agencyzoom_transcript_log.skip', ['reason' => 'empty_transcript_and_summary']);
    return false;
  }

  return (bool)az_with_lead_lock($clientId, $leadId, function () use ($docKey, $callKey, $jwt, $summaryHtml, $transcriptHtml, $isUpdate, $clientHash) {
    $doc = az_task_doc_load($docKey);
    if (!is_array($doc) || empty($doc['task_id'])) {
      // The call itself hasn't landed yet (it may be queued for retry);
      // returning false queues this transcript for retry too.
      api_log('agencyzoom_transcript_log.skip', ['reason' => 'no_task_doc_yet', 'client_id_hash' => $clientHash]);
      return false;
    }

    $txKey = 'tx:' . substr($callKey, 5);
    $prev  = az_doc_find_block($doc, $txKey) ?? [];
    // An ORIGINAL delivery replayed late by the retry cron must not replace a
    // summary a newer update already wrote; it only contributes what's missing.
    $prevSummary = (string)($prev['summary_html'] ?? '');
    $summary    = ($summaryHtml !== '' && ($isUpdate || $prevSummary === '')) ? $summaryHtml : $prevSummary;
    $transcript = $transcriptHtml !== '' ? $transcriptHtml : (string)($prev['transcript_html'] ?? '');
    $block = [
      'key'             => $txKey,
      'html'            => $summary . $transcript,
      'summary_html'    => $summary,
      'transcript_html' => $transcript,
    ];

    $doc = az_doc_upsert_block($doc, $block, $callKey);
    $ok  = az_write_task($jwt, $doc, $block['html'], ['client_id_hash' => $clientHash]);
    // Save even on failure: the retry re-renders from the doc, and the next
    // call on this lead must not drop the transcript block.
    az_task_doc_save($docKey, $doc);

    api_log('agencyzoom_transcript_log', [
      'client_id_hash' => $clientHash,
      'task_id'        => (int)$doc['task_id'],
      'success'        => $ok,
      'is_update'      => $isUpdate,
      'has_summary'    => $summary !== '',
      'has_transcript' => $transcript !== '',
      // Not "as_lead_note": the log redactor masks any key containing "note".
      'rep_edited'     => !empty($doc['diverged']),
    ]);
    return $ok;
  });
}
