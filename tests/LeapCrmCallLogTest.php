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
        require_once __DIR__ . '/../server/public/api/crm/leapcrm/leapcrm_call_logger.php';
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
    public function defaults_flag_dnc_and_move_appointments(): void
    {
        $rules = leapcrm_result_rules_normalize(null, $this->stages, $this->flags);
        $this->assertSame('649809502', leapcrm_rule_for_status('set appointment', $rules)['stage_code']);
        // Do Not Call is its own setting (prefs.dnc_flag_id), not a rule.
        $this->assertNull(leapcrm_rule_for_status('Do Not Call', $rules));
        $this->assertNull(leapcrm_rule_for_status('No Answer', $rules));
        $stages = [['code' => '803231434', 'name' => 'Lead']];
        $this->assertSame(31976, leapcrm_prefs_normalize([], $stages, $this->flags)['dnc_flag_id'], 'default: the DNC flag');
        $this->assertSame(0, leapcrm_prefs_normalize(['dnc_flag_id' => 0], $stages, $this->flags)['dnc_flag_id'], 'saved 0 = off');
        $this->assertSame(25, leapcrm_prefs_normalize(['dnc_flag_id' => 25], $stages, $this->flags)['dnc_flag_id']);
        $this->assertSame(0, leapcrm_prefs_normalize(['dnc_flag_id' => 999], $stages, $this->flags)['dnc_flag_id'], 'unknown flag dropped');
        $this->assertTrue(leapcrm_status_is_dnc(' Do Not Call '));
        $this->assertFalse(leapcrm_status_is_dnc('No Answer'));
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
            ['statuses' => ['Not Interested', 'NI'], 'stage_code' => 'deleted-stage', 'add_flag_id' => 25],
            ['status' => ['bad']],
            'junk',
        ], $this->stages, $this->flags);
        $this->assertCount(2, $rules);
        $cb = leapcrm_rule_for_status('call back', $rules);
        $this->assertTrue($cb['create_task']);
        $this->assertSame(2, $cb['task_due_days']);
        $ni = leapcrm_rule_for_status('ni', $rules);
        $this->assertSame(['not interested', 'ni'], $ni['statuses'], 'every saved name round-trips');
        $this->assertSame('', $ni['stage_code'], 'a stage that no longer exists is not used');
        $this->assertSame(25, $ni['add_flag_id'], 'a flag the account has is kept');
        $this->assertNull(leapcrm_rule_for_status('set appointment', $rules), 'saving rules replaces the default');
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
        $this->assertSame('recorded', leapcrm_calls_record($owner, '9400179', '111', 1_000_000)['status']);
        $this->assertSame('recorded', leapcrm_calls_record($owner, '9400179', '112', 1_000_500)['status']);
        $this->assertSame('recorded', leapcrm_calls_record($owner, '9400170', '113', 1_000_600)['status']);
        $h = leapcrm_calls_load($owner);
        $this->assertSame(['last' => 1_000_500, 'n' => 2], $h['9400179']);
        $this->assertSame(1, $h['9400170']['n']);
        $this->cleanup($owner);
    }

    #[Test]
    public function the_same_call_id_is_only_counted_once(): void
    {
        // Review finding (PR #297): a webhook retry or replay must not add
        // notes/tasks again or push someone over the attempts cap.
        $owner = 'mtest' . bin2hex(random_bytes(4));
        $this->assertSame('recorded', leapcrm_calls_record($owner, '9400179', '555', 1_000_000)['status']);
        $this->assertSame('repeat', leapcrm_calls_record($owner, '9400179', '555', 1_000_100)['status']);
        $this->assertSame(1, leapcrm_calls_load($owner)['9400179']['n']);
        $this->cleanup($owner);
    }

    #[Test]
    public function old_entries_are_pruned_and_bad_ids_refused(): void
    {
        $owner = 'mtest' . bin2hex(random_bytes(4));
        $this->assertSame('recorded', leapcrm_calls_record($owner, '1', 'a', 1_000_000)['status']);
        $this->assertSame('recorded', leapcrm_calls_record($owner, '2', 'b', 1_000_000 + 181 * 86400)['status']);
        $this->assertSame(['2'], array_map('strval', array_keys(leapcrm_calls_load($owner))));
        $this->assertSame('error', leapcrm_calls_record($owner, '../x', 'c', 1)['status']);
        $this->assertSame('error', leapcrm_calls_record($owner, '', 'd', 1)['status']);
        $this->cleanup($owner);
    }

    #[Test]
    public function a_corrupt_history_is_never_overwritten(): void
    {
        // Review finding (PR #297): overwriting it would erase everyone's call
        // times and silently switch the cooldown off.
        $owner = 'mtest' . bin2hex(random_bytes(4));
        file_put_contents(leapcrm_calls_path($owner), '{not json');
        $this->assertNull(leapcrm_calls_load($owner));
        $this->assertSame('error', leapcrm_calls_record($owner, '5', 'x', 1_000_000)['status']);
        $this->assertSame('{not json', file_get_contents(leapcrm_calls_path($owner)));
        $this->cleanup($owner);
    }

    // ------------------------------------------------------------------------
    // leapcrm_log_call end to end: the REAL call_done capture, Leap stubbed
    // ------------------------------------------------------------------------

    /** Run the logger once; returns [requests sent to Leap, events logged]. */
    private function runLogger(string $status, array $rules, string $owner, array $payloadOverrides = [], ?callable $codeFor = null, ?array &$customer = null, bool $putWipesEmail = false): array
    {
        $GLOBALS['__leap_test_events'] = [];
        if (!function_exists('api_log')) {
            // The real api_log lives in api/core/bootstrap.php (HTTP context).
            eval('function api_log(string $e, array $f = []): void { $GLOBALS["__leap_test_events"][] = [$e, $f]; }');
        }
        $clientId = 'cl' . bin2hex(random_bytes(6));
        save_leapcrm_tokens($clientId, ['api_key' => 'test-key', 'created_at' => date('c')]);

        $payload = array_replace_recursive($this->payload, $payloadOverrides);
        $state = [
            'client_id'      => $clientId,
            'member_user_id' => substr($owner, 1),
            'crm_name'       => 'leapcrm',
            'contacts_map'   => ['99999999' => ['leap_customer_id' => '9400179', 'crm_name' => 'leapcrm']],
            'leapcrm_rules'  => $rules,
            'leapcrm_task_user_id' => $GLOBALS['__leap_task_user'] ?? 0,
            'leapcrm_dnc_flag_id'  => $GLOBALS['__leap_dnc'] ?? 0,
        ];
        $sent = [];
        $send = function (string $key, string $method, string $path, array $fields) use (&$sent, $codeFor, &$customer, $putWipesEmail) {
            $sent[] = [$method, $path, $fields];
            $code = $codeFor ? $codeFor($path) : 200;
            if ($method === 'PUT' && is_array($customer) && $code === 200) {
                // A fake Leap: the PUT replaces flags (and, if asked, blanks the email once).
                $customer['flags'] = ['data' => array_map(fn($id) => ['id' => (int)$id], $fields['flag_ids'] ?? [])];
                $wipe = $putWipesEmail && (!isset($GLOBALS['__leap_wiped']) || !empty($GLOBALS['__leap_wipe_always']));
                if ($wipe) { $customer['email'] = ''; $GLOBALS['__leap_wiped'] = 1; }
                else $customer['email'] = $fields['email'];
                if (!empty($GLOBALS['__leap_drop_flag5'])) {
                    $customer['flags']['data'] = array_values(array_filter($customer['flags']['data'], fn($f) => $f['id'] !== 5));
                }
            }
            return [$code, ['data' => ['id' => 1]], '{}', ['http_code' => $code, 'raw_body' => '{}']];
        };
        $get = function (string $path) use (&$customer) {
            return is_array($customer)
                ? [200, ['data' => $customer], '{}', ['http_code' => 200, 'raw_body' => '{}']]
                : [404, null, '', ['http_code' => 404, 'raw_body' => '']];
        };
        unset($GLOBALS['__leap_wiped']);
        leapcrm_log_call($state, $payload, ['duration' => 245, 'call_id' => $payload['call_id']], $status, $send, $get);
        clear_leapcrm_tokens($clientId);
        return [$sent, $GLOBALS['__leap_test_events']];
    }

    #[Test]
    public function a_real_call_done_writes_one_note_to_the_called_job(): void
    {
        $owner = 'm' . random_int(100000, 999999);
        [$sent, $events] = $this->runLogger('No Answer', [], $owner);
        $this->assertCount(1, $sent);
        [$method, $path, $fields] = $sent[0];
        $this->assertSame(['POST', 'jobs/99999999/notes'], [$method, $path]);
        $this->assertStringStartsWith('PhoneBurner call by Xxxx Xxxxxx: No Answer', $fields['note']);
        $this->assertSame(1, leapcrm_calls_load($owner)['9400179']['n']);
        $summary = array_values(array_filter($events, fn($e) => $e[0] === 'leapcrm_call_log'))[0][1];
        $this->assertTrue($summary['note']);
        $this->assertSame('external_id', $summary['via']);
        $this->cleanup($owner);
    }

    #[Test]
    public function a_rule_moves_the_stage_and_creates_a_task_on_the_reps_local_date(): void
    {
        $owner = 'm' . random_int(100000, 999999);
        $rules = [['statuses' => ['set appointment'], 'stage_code' => '649809502', 'add_flag_id' => 0, 'create_task' => true, 'task_due_days' => 1]];
        [$sent] = $this->runLogger('Set Appointment', $rules, $owner, ['start_time' => '2026-12-07 21:30:00']);
        $this->assertSame(['jobs/99999999/notes', 'jobs/stage', 'tasks'], array_column($sent, 1));
        $this->assertSame(['job_id' => '99999999', 'stage' => '649809502'], $sent[1][2]);
        $this->assertSame('2026-12-08', $sent[2][2]['due_date']);
        $this->assertSame(['customer_rep'], $sent[2][2]['assign_to_setting']);
        $this->cleanup($owner);
    }

    #[Test]
    public function tasks_go_to_the_chosen_leap_user_when_one_is_set(): void
    {
        // Verified live: assign_to_setting=customer_rep is rejected (412) when
        // the customer has no rep, so a chosen user takes precedence.
        $owner = 'm' . random_int(100000, 999999);
        $rules = [['statuses' => ['call back'], 'stage_code' => '', 'add_flag_id' => 0, 'create_task' => true, 'task_due_days' => 1]];
        $GLOBALS['__leap_task_user'] = 105572;
        [$sent] = $this->runLogger('Call Back', $rules, $owner);
        unset($GLOBALS['__leap_task_user']);
        $task = $sent[1][2];
        $this->assertSame(['105572'], $task['users']);
        $this->assertArrayNotHasKey('assign_to_setting', $task);
        $this->cleanup($owner);
    }

    #[Test]
    public function a_repeated_call_done_writes_nothing_the_second_time(): void
    {
        $owner = 'm' . random_int(100000, 999999);
        $this->runLogger('No Answer', [], $owner);
        [$sent, $events] = $this->runLogger('No Answer', [], $owner);
        $this->assertSame([], $sent);
        $this->assertContains('duplicate_call', array_map(fn($e) => $e[1]['reason'] ?? null, $events));
        $this->assertSame(1, leapcrm_calls_load($owner)['9400179']['n']);
        $this->cleanup($owner);
    }

    #[Test]
    public function a_repeat_retries_only_the_writes_that_failed(): void
    {
        // Codex re-review (PR #297): a temporary Leap failure must not lose
        // the note for good, and a write that worked must not be repeated.
        $owner = 'm' . random_int(100000, 999999);
        $rules = [['statuses' => ['call back'], 'stage_code' => '', 'add_flag_id' => 0, 'create_task' => true, 'task_due_days' => 1]];
        // First delivery: note fails (500), task succeeds.
        [$sent1] = $this->runLogger('Call Back', $rules, $owner, [], fn(string $path) => $path === 'tasks' ? 200 : 500);
        $this->assertSame(['jobs/99999999/notes', 'tasks'], array_column($sent1, 1));
        // PB resends the same call: only the note is retried; not counted again.
        [$sent2] = $this->runLogger('Call Back', $rules, $owner);
        $this->assertSame(['jobs/99999999/notes'], array_column($sent2, 1));
        $this->assertSame(1, leapcrm_calls_load($owner)['9400179']['n']);
        // A third delivery has nothing left to do.
        [$sent3] = $this->runLogger('Call Back', $rules, $owner);
        $this->assertSame([], $sent3);
        $this->cleanup($owner);
    }

    #[Test]
    public function due_dates_are_calendar_days_across_daylight_saving(): void
    {
        $this->assertSame('2026-11-02', leapcrm_task_due_date('2026-11-01 00:30:00', 1));
        $this->assertSame('2026-03-08', leapcrm_task_due_date('2026-03-07 23:30:00', 1));
        $this->assertSame('2026-12-07', leapcrm_task_due_date('2026-12-07 21:30:00', 0));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', leapcrm_task_due_date('garbage', 1));
    }

    private function fakeCustomer(): array
    {
        return [
            'id' => 9400179, 'first_name' => 'Pat', 'last_name' => 'Sample', 'email' => 'pat@example.com',
            'note' => 'Prefers mornings', 'is_commercial' => 0, 'additional_emails' => ['p2@example.com'],
            'phones' => ['data' => [['label' => 'cell', 'number' => '5551234567', 'ext' => null]]],
            'address' => ['id' => 10, 'address' => '1 Main', 'city' => 'Taylors', 'state_id' => 40, 'country_id' => 1, 'zip' => '29687'],
            'billing' => ['id' => 11, 'address' => '2 Bill St', 'city' => 'Greer', 'state_id' => 40, 'country_id' => 1, 'zip' => '29650'],
            'canvasser_type' => 'other', 'canvasser' => 'Door team',
            'referred_by_type' => 'other', 'referred_by_note' => 'Angi',
            'rep' => ['data' => ['id' => 105562]],
            'custom_fields' => ['data' => [['id' => 17069, 'type' => 'text', 'value' => 'keep me']]],
            'flags' => ['data' => [['id' => 5]]],
        ];
    }

    #[Test]
    public function do_not_call_adds_the_dnc_flag_in_leap_with_nothing_else_changed(): void
    {
        $owner = 'm' . random_int(100000, 999999);
        $rules = leapcrm_result_rules_normalize([['status' => 'Set Appointment', 'stage_code' => '649809502']], $this->stages, $this->flags);
        $GLOBALS['__leap_dnc'] = 31976;   // saved rules have no DNC rule: the setting still applies
        $customer = $this->fakeCustomer();
        [$sent, $events] = $this->runLogger('Do Not Call', $rules, $owner, [], null, $customer);
        $this->assertSame(['jobs/99999999/notes', 'customers/9400179'], array_column($sent, 1));
        $this->assertSame([5, 31976], array_map(fn($f) => $f['id'], $customer['flags']['data']));
        $this->assertSame('pat@example.com', $customer['email']);
        $summary = array_values(array_filter($events, fn($e) => $e[0] === 'leapcrm_call_log'))[0][1];
        $this->assertContains('flag:31976', $summary['done']);
        $this->assertArrayNotHasKey('dnc', leapcrm_calls_load($owner)['9400179'], 'nothing remembered on our side');
        $this->cleanup($owner);
    }

    #[Test]
    public function a_flag_write_that_changes_anything_else_is_undone_and_a_note_asks_for_it(): void
    {
        $owner = 'm' . random_int(100000, 999999);
        $rules = leapcrm_result_rules_normalize([['status' => 'Set Appointment', 'stage_code' => '649809502']], $this->stages, $this->flags);
        $GLOBALS['__leap_dnc'] = 31976;   // saved rules have no DNC rule: the setting still applies
        $customer = $this->fakeCustomer();
        [$sent, $events] = $this->runLogger('Do Not Call', $rules, $owner, [], null, $customer, true);
        // note, the flag PUT (which blanked the email), the restoring PUT, the manual-flag note
        $this->assertSame(['jobs/99999999/notes', 'customers/9400179', 'customers/9400179', 'jobs/99999999/notes'], array_column($sent, 1));
        $this->assertSame([5], array_map(fn($f) => $f['id'], $customer['flags']['data']), 'flags restored');
        $this->assertSame('pat@example.com', $customer['email'], 'email restored');
        $this->assertStringContainsString('could not be added', $sent[3][2]['note']);
        $err = array_values(array_filter($events, fn($e) => $e[0] === 'leapcrm_call_log.flag_error'))[0][1];
        $this->assertSame('rolled_back', $err['result']);
        $this->assertSame(['email'], $err['changed_fields']);
        $this->cleanup($owner);
    }

    #[Test]
    public function the_resend_keeps_every_field_and_never_sends_custom_fields(): void
    {
        $f = leapcrm_customer_put_fields($this->fakeCustomer(), [5, 31976]);
        $this->assertArrayNotHasKey('custom_fields', $f, 'omitted = left untouched by Leap');
        $this->assertSame(['5', '31976'], $f['flag_ids']);
        $this->assertSame('pat@example.com', $f['email']);
        $this->assertSame('Prefers mornings', $f['note']);
        $this->assertSame(['p2@example.com'], $f['additional_emails']);
        $this->assertSame('0', $f['billing']['same_as_customer_address']);
        $this->assertSame('Greer', $f['billing']['city']);
        $this->assertSame('Door team', $f['canvasser']);
        $this->assertSame('105562', $f['rep_id']);
        $c = $this->fakeCustomer();
        $c['billing']['id'] = 10;   // shares the address record = "same as customer"
        $this->assertSame(['same_as_customer_address' => '1'], leapcrm_customer_put_fields($c, [])['billing']);
    }

    #[Test]
    public function an_already_flagged_customer_is_not_written(): void
    {
        $c = $this->fakeCustomer();
        $puts = 0;
        $r = leapcrm_add_customer_flag_verified(fn($p) => [200, ['data' => $c]], function () use (&$puts) { $puts++; return [200, null]; }, '9400179', 5);
        $this->assertSame('already', $r['result']);
        $this->assertSame(0, $puts);
    }

    #[Test]
    public function a_rejected_flag_write_changes_nothing(): void
    {
        $c = $this->fakeCustomer();
        $r = leapcrm_add_customer_flag_verified(fn($p) => [200, ['data' => $c]], fn($m, $p, $f) => [412, null], '9400179', 31976);
        $this->assertSame(['failed', 'write', []], [$r['result'], $r['step'], $r['changed']]);
    }

    #[Test]
    public function phone_extensions_are_resent(): void
    {
        // Codex review: dropping ext would lose it on the write AND the restore.
        $c = $this->fakeCustomer();
        $c['phones']['data'][] = ['label' => 'office', 'number' => '5559990000', 'ext' => '123'];
        $f = leapcrm_customer_put_fields($c, [5]);
        $this->assertSame(['label' => 'office', 'number' => '5559990000', 'ext' => '123'], $f['phones'][1]);
        $this->assertArrayNotHasKey('ext', $f['phones'][0], 'empty ext not sent');
    }

    #[Test]
    public function a_resent_call_does_not_post_the_manual_flag_note_twice(): void
    {
        // Codex review: the flag step's result must be saved after it runs.
        $owner = 'm' . random_int(100000, 999999);
        $rules = leapcrm_result_rules_normalize([['status' => 'Set Appointment', 'stage_code' => '649809502']], $this->stages, $this->flags);
        $GLOBALS['__leap_dnc'] = 31976;   // saved rules have no DNC rule: the setting still applies
        $customer = $this->fakeCustomer();
        [$sent1] = $this->runLogger('Do Not Call', $rules, $owner, [], null, $customer, true);
        $this->assertCount(2, array_filter(array_column($sent1, 1), fn($p) => $p === 'jobs/99999999/notes'));
        [$sent2] = $this->runLogger('Do Not Call', $rules, $owner, [], null, $customer, true);
        $this->assertSame([], $sent2, 'note and flag step both already done');
        $this->cleanup($owner);
    }

    #[Test]
    public function commercial_customers_get_the_note_instead_of_a_write(): void
    {
        // Not proven to round-trip yet: no PUT, the manual-flag note instead.
        $owner = 'm' . random_int(100000, 999999);
        $GLOBALS['__leap_dnc'] = 31976;
        $customer = $this->fakeCustomer();
        $customer['is_commercial'] = 1;
        [$sent, $events] = $this->runLogger('Do Not Call', [], $owner, [], null, $customer);
        $this->assertSame(['jobs/99999999/notes', 'jobs/99999999/notes'], array_column($sent, 1));
        $err = array_values(array_filter($events, fn($e) => $e[0] === 'leapcrm_call_log.flag_error'))[0][1];
        $this->assertSame(['skipped', 'commercial_customer'], [$err['result'], $err['step']]);
        $this->cleanup($owner);
    }

    #[Test]
    public function losing_another_flag_counts_as_damage_and_is_undone(): void
    {
        $owner = 'm' . random_int(100000, 999999);
        $GLOBALS['__leap_dnc'] = 31976;
        $GLOBALS['__leap_drop_flag5'] = 1;   // fake Leap silently drops the existing flag on the first PUT
        $customer = $this->fakeCustomer();
        $orig = $customer;
        $calls = 0;
        $get = fn($p) => [200, ['data' => $customer]];
        $r = leapcrm_add_customer_flag_verified(
            function ($p) use (&$customer) { return [200, ['data' => $customer]]; },
            function ($m, $p, $f) use (&$customer, &$calls) {
                $calls++;
                $ids = array_map('intval', $f['flag_ids']);
                if ($calls === 1) $ids = array_values(array_diff($ids, [5]));   // drop flag 5 on the write
                $customer['flags'] = ['data' => array_map(fn($i) => ['id' => $i], array_filter($ids))];
                return [200, null];
            },
            '9400179', 31976
        );
        $this->assertSame('rolled_back', $r['result']);
        $this->assertContains('flags', $r['changed']);
        $this->assertSame([5], array_column($customer['flags']['data'], 'id'), 'original flags restored');
    }

    #[Test]
    public function a_restore_that_cannot_undo_the_damage_is_reported_with_the_fields(): void
    {
        $owner = 'm' . random_int(100000, 999999);
        $GLOBALS['__leap_dnc'] = 31976;
        $GLOBALS['__leap_wipe_always'] = 1;   // every PUT blanks the email
        $customer = $this->fakeCustomer();
        [$sent, $events] = $this->runLogger('Do Not Call', [], $owner, [], null, $customer, true);
        $bad = array_values(array_filter($events, fn($e) => $e[0] === 'leapcrm_call_log.flag_restore_incomplete'));
        $this->assertCount(1, $bad);
        $this->assertSame(['email'], $bad[0][1]['left_fields']);
        $note = end($sent)[2]['note'];
        $this->assertStringContainsString('please check these customer details', $note);
        $this->assertStringContainsString('email', $note);
        $this->cleanup($owner);
    }

    #[Test]
    public function no_flags_is_sent_explicitly(): void
    {
        // Verified live: omitting flag_ids leaves flags unchanged; flag_ids[0]= clears them.
        $this->assertSame([''], leapcrm_customer_put_fields($this->fakeCustomer(), [])['flag_ids']);
    }

    #[Test]
    public function unproven_customer_shapes_are_blocked(): void
    {
        $c = $this->fakeCustomer();
        $this->assertNull(leapcrm_customer_flag_write_blocker($c));
        $c2 = $c; $c2['referred_by_type'] = 'referral'; $c2['referred_by_id'] = 84087;
        $this->assertNull(leapcrm_customer_flag_write_blocker($c2), 'referral: proven live');
        $this->assertSame('commercial_customer', leapcrm_customer_flag_write_blocker(['is_commercial' => 1] + $c));
        $this->assertSame('canvasser_type_user', leapcrm_customer_flag_write_blocker(['canvasser_type' => 'user'] + $c));
        $this->assertSame('call_center_rep_type_user', leapcrm_customer_flag_write_blocker(['call_center_rep_type' => 'user'] + $c));
        $this->assertSame('referred_by_customer', leapcrm_customer_flag_write_blocker(['referred_by_type' => 'customer'] + $c));
    }

    #[Test]
    public function a_write_that_cannot_be_re_read_is_restored_anyway(): void
    {
        // Codex re-review: PUT applied, both verify reads fail -> restore from
        // the last known-good record instead of walking away.
        $c = $this->fakeCustomer();
        $reads = 0; $puts = [];
        $r = leapcrm_add_customer_flag_verified(
            function ($p) use (&$reads, &$c) { $reads++; return ($reads === 2 || $reads === 3) ? [503, null] : [200, ['data' => $c]]; },
            function ($m, $p, $f) use (&$puts, &$c) { $puts[] = $f['flag_ids']; $c['flags'] = ['data' => array_map(fn($i) => ['id' => (int)$i], $f['flag_ids'])]; return [200, null]; },
            '9400179', 31976
        );
        $this->assertSame([['5', '31976'], ['5']], $puts, 'the write, then the restore to the original flags');
        $this->assertSame('rolled_back', $r['result']);
        $this->assertSame('restored_after_unverified_write', $r['step']);
    }

    #[Test]
    public function each_flag_is_tracked_separately_on_resend(): void
    {
        // Codex re-review: DNC flag added, rule flag fails (its note fails too);
        // the resend must only retry the rule flag.
        $owner = 'm' . random_int(100000, 999999);
        $GLOBALS['__leap_dnc'] = 31976;
        $rules = [['statuses' => ['do not call'], 'stage_code' => '', 'add_flag_id' => 25, 'create_task' => false, 'task_due_days' => 1]];
        $customer = $this->fakeCustomer();
        $customer['flags']['data'][] = ['id' => 31976];   // DNC already on: 'already'
        $customer['is_commercial'] = 0;
        // Fail every note after the first (the call note), so flag 25's manual note fails.
        $notes = 0;
        $codeFor = function ($path) use (&$notes) {
            if ($path === 'jobs/99999999/notes') { $notes++; return $notes === 1 ? 200 : 500; }
            return 500;   // the flag-25 write fails too
        };
        [$sent1] = $this->runLogger('Do Not Call', $rules, $owner, [], $codeFor, $customer);
        [$sent2] = $this->runLogger('Do Not Call', $rules, $owner, [], null, $customer);
        $paths2 = array_column($sent2, 1);
        $this->assertSame(['customers/9400179'], $paths2, 'resend only retries the rule flag (DNC done, call note done)');
        $this->cleanup($owner);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__leap_dnc'], $GLOBALS['__leap_wipe_always'], $GLOBALS['__leap_drop_flag5'], $GLOBALS['__leap_wiped']);
    }

    private function cleanup(string $owner): void
    {
        @unlink(leapcrm_calls_path($owner));
        @unlink(leapcrm_calls_path($owner) . '.lock');
    }
}
