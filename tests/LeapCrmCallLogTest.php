<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests for the Leap CRM call logger's pure parts (GH #292 PR 3), fed the
 * REAL captured PhoneBurner call_done payload
 * (docs/crm-payloads/phoneburner/call_done.json), per CRMS.md Phase 3 rule 10:
 *
 *   leapcrm_resolve_called_job(...)       — three-tier lookup
 *   leapcrm_call_note(...)                — the note written to the Leap job
 *   leapcrm_result_rules_normalize(...)   — what each result does (+ defaults)
 *   leapcrm_rule_for_status(...)
 *   leapcrm_calls_record / leapcrm_calls_load — per-user call history
 *
 * The Leap writes themselves (note, stage, task, flag) are verified against a
 * live test record, not here.
 */
final class LeapCrmCallLogTest extends TestCase
{
    private array $payload;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../server/public/api/crm/leapcrm/leapcrm_helpers.php';
        $this->payload = json_decode((string)file_get_contents(__DIR__ . '/../docs/crm-payloads/phoneburner/call_done.json'), true);
    }

    // ------------------------------------------------------------------------
    // leapcrm_resolve_called_job
    // ------------------------------------------------------------------------

    #[Test]
    public function the_real_payload_resolves_by_external_id(): void
    {
        // Our launch sets external_id = the Leap job id; the capture's is "99999999".
        $state = ['contacts_map' => ['99999999' => ['leap_customer_id' => '555']]];
        $this->assertSame(['99999999', 'external_id'], leapcrm_resolve_called_job($state, $this->payload));
    }

    #[Test]
    public function the_real_payload_has_no_external_crm_data(): void
    {
        // CRMS.md: call_done never carries external_crm_data; tier 1 must not be relied on.
        $this->assertArrayNotHasKey('external_crm_data', $this->payload);
        $this->assertArrayNotHasKey('external_crm_data', $this->payload['contact']);
    }

    #[Test]
    public function falls_back_to_the_pb_contact_lookup(): void
    {
        $payload = $this->payload;
        $payload['contact']['external_id'] = '';
        $state = ['contacts_map' => ['777' => []]];
        $lookup = fn(string $userId) => ['external_crm_data' => [
            ['crm_id' => '777', 'crm_name' => 'hubspot'],   // another CRM's row: ignored
            ['crm_id' => '777', 'crm_name' => 'leapcrm'],
        ]];
        $this->assertSame(['777', 'pb_lookup'], leapcrm_resolve_called_job($state, $payload, $lookup));
    }

    #[Test]
    public function an_id_outside_this_session_is_never_accepted(): void
    {
        $state = ['contacts_map' => ['123' => []]];
        $this->assertSame([null, 'not_found'], leapcrm_resolve_called_job($state, $this->payload, fn() => null));
    }

    // ------------------------------------------------------------------------
    // leapcrm_call_note
    // ------------------------------------------------------------------------

    #[Test]
    public function note_names_the_rep_and_the_result(): void
    {
        $note = leapcrm_call_note($this->payload, 'No Answer', 9);
        $lines = explode("\n", $note);
        // agent.first_name / last_name from the capture (scrubbed to Xxxx Xxxxxx).
        $this->assertSame('PhoneBurner call by Xxxx Xxxxxx: No Answer', $lines[0]);
        $this->assertSame('Not connected, 0:09', $lines[1]);
        $this->assertStringContainsString('Notes: (999) 999-9999', $note);
        $this->assertStringNotContainsString('Recording', $note);
    }

    #[Test]
    public function connected_calls_get_an_https_recording_link(): void
    {
        $payload = $this->payload;
        $payload['connected'] = '1';
        $payload['recording_url_public'] = 'http://www.phoneburner.com/recording/abc';
        $note = leapcrm_call_note($payload, 'Set Appointment', 245);
        $this->assertStringContainsString("Connected, 4:05", $note);
        $this->assertStringContainsString('Recording: https://www.phoneburner.com/recording/abc', $note);
    }

    #[Test]
    public function note_survives_a_sparse_payload(): void
    {
        $this->assertSame("PhoneBurner call by PhoneBurner: No result\nNot connected, 0:00", leapcrm_call_note([], '', 0));
    }

    #[Test]
    public function contact_notes_history_is_never_copied(): void
    {
        // contact.notes is the whole history of every call (CRMS.md), never per-call.
        $note = leapcrm_call_note($this->payload, 'No Answer', 9);
        $this->assertStringNotContainsString((string)$this->payload['contact']['notes'], $note);
    }

    // ------------------------------------------------------------------------
    // result rules
    // ------------------------------------------------------------------------

    private array $stages = [
        ['code' => '803231434', 'name' => 'Lead'],
        ['code' => '649809502', 'name' => 'Appointment'],
    ];
    private array $flags = [
        ['id' => 25, 'title' => 'Bad Lead'],
        ['id' => 31976, 'title' => 'DNC'],
    ];

    #[Test]
    public function defaults_map_dnc_to_the_flag_and_appointments_to_the_stage(): void
    {
        $rules = leapcrm_result_rules_normalize(null, $this->stages, $this->flags);
        $this->assertSame(31976, leapcrm_rule_for_status('Do Not Call', $rules)['add_flag_id']);
        $this->assertSame(31976, leapcrm_rule_for_status('DNC', $rules)['add_flag_id']);
        $this->assertSame('649809502', leapcrm_rule_for_status('set appointment', $rules)['stage_code']);
        $this->assertNull(leapcrm_rule_for_status('No Answer', $rules));
    }

    #[Test]
    public function defaults_only_use_what_the_account_has(): void
    {
        $this->assertSame([], leapcrm_result_rules_normalize(null, [['code' => '1', 'name' => 'Lead']], []));
    }

    #[Test]
    public function saved_rules_replace_the_defaults_and_are_validated(): void
    {
        $rules = leapcrm_result_rules_normalize([
            ['status' => 'Call Back', 'create_task' => true, 'task_due_days' => 2],
            ['status' => 'Not Interested', 'stage_code' => 'deleted-stage', 'add_flag_id' => 25],
            ['status' => ['bad']],
            'junk',
        ], $this->stages, $this->flags);
        $this->assertCount(2, $rules);
        $cb = leapcrm_rule_for_status('call back', $rules);
        $this->assertTrue($cb['create_task']);
        $this->assertSame(2, $cb['task_due_days']);
        $ni = leapcrm_rule_for_status('Not Interested', $rules);
        $this->assertSame('', $ni['stage_code'], 'a stage that no longer exists is not used');
        $this->assertSame(25, $ni['add_flag_id']);
        $this->assertNull(leapcrm_rule_for_status('Do Not Call', $rules), 'saving rules replaces the defaults');
    }

    #[Test]
    public function an_empty_saved_list_means_notes_only(): void
    {
        $this->assertSame([], leapcrm_result_rules_normalize([], $this->stages, $this->flags));
    }

    // ------------------------------------------------------------------------
    // call history
    // ------------------------------------------------------------------------

    #[Test]
    public function recording_calls_counts_attempts_per_customer(): void
    {
        $owner = 'mtest' . bin2hex(random_bytes(4));
        $this->assertSame([], leapcrm_calls_load($owner));
        $this->assertTrue(leapcrm_calls_record($owner, '9400179', 1_000_000));
        $this->assertTrue(leapcrm_calls_record($owner, '9400179', 1_000_500));
        $this->assertTrue(leapcrm_calls_record($owner, '9400170', 1_000_600));
        $h = leapcrm_calls_load($owner);
        $this->assertSame(['last' => 1_000_500, 'n' => 2], $h['9400179']);
        $this->assertSame(1, $h['9400170']['n']);
        @unlink(leapcrm_calls_path($owner));
        @unlink(leapcrm_calls_path($owner) . '.lock');
    }

    #[Test]
    public function old_entries_are_pruned_and_bad_ids_refused(): void
    {
        $owner = 'mtest' . bin2hex(random_bytes(4));
        $this->assertTrue(leapcrm_calls_record($owner, '1', 1_000_000));
        $this->assertTrue(leapcrm_calls_record($owner, '2', 1_000_000 + 181 * 86400));
        $this->assertSame(['2'], array_map('strval', array_keys(leapcrm_calls_load($owner))));
        $this->assertFalse(leapcrm_calls_record($owner, '../x', 1));
        $this->assertFalse(leapcrm_calls_record($owner, '', 1));
        @unlink(leapcrm_calls_path($owner));
        @unlink(leapcrm_calls_path($owner) . '.lock');
    }

    #[Test]
    public function a_corrupt_history_reads_as_unknown_not_empty(): void
    {
        $owner = 'mtest' . bin2hex(random_bytes(4));
        file_put_contents(leapcrm_calls_path($owner), '{not json');
        $this->assertNull(leapcrm_calls_load($owner));
        // Recording a call replaces the corrupt file (self-heal).
        $this->assertTrue(leapcrm_calls_record($owner, '5', 1_000_000));
        $this->assertSame(1, leapcrm_calls_load($owner)['5']['n']);
        @unlink(leapcrm_calls_path($owner));
        @unlink(leapcrm_calls_path($owner) . '.lock');
    }

    #[Test]
    public function flag_writes_stay_off_until_verified(): void
    {
        $this->assertFalse(leapcrm_flag_write_enabled());
    }
}
