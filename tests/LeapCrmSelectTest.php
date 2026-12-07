<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests for the Leap CRM launch logic (GH #292 PR 2), all pure functions:
 *
 *   leapcrm_job_contact($job)              — GET /jobs row → what we dial
 *   leapcrm_select_jobs(...)               — flags, phones, cooldown, attempts,
 *                                            one job per customer, 500 cap
 *   leapcrm_prefs_normalize(...)           — saved settings → defaults + validation
 *   leapcrm_cooldown_seconds / record_url / calls_owner
 *
 * Job shapes follow docs/crm-payloads/leapcrm/jobs_list.json (captured live).
 */
final class LeapCrmSelectTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../server/public/api/crm/leapcrm/leapcrm_helpers.php';
    }

    /** A GET /jobs row in the live shape (includes customer.flags, customer.phones, address). */
    private function job(int $jobId, int $customerId, array $phones = [['cell', '5551234567']], array $flagIds = []): array
    {
        return [
            'id' => $jobId,
            'number' => '2611-' . $customerId . '-01',
            'customer_id' => $customerId,
            'address' => [
                'address' => '4 Test Court', 'address_line_1' => '', 'city' => 'Taylors',
                'state' => ['id' => 40, 'name' => 'South Carolina', 'code' => 'SC', 'country_id' => 1],
                'country' => ['id' => 1, 'name' => 'United States', 'code' => 'US'],
                'zip' => '29687',
            ],
            'customer' => [
                'id' => $customerId,
                'first_name' => ' Pat ', 'last_name' => 'Sample', 'email' => 'pat@example.com',
                'phones' => ['data' => array_map(fn($p) => ['label' => $p[0], 'number' => $p[1], 'ext' => ''], $phones)],
                'flags' => ['data' => array_map(fn($id) => ['id' => $id, 'title' => 'F' . $id, 'for' => 'customer'], $flagIds)],
            ],
        ];
    }

    private function select(array $jobs, array $filters = [], array $calls = [], int $now = 1_000_000, int $cap = 500): array
    {
        $state = [];
        leapcrm_select_jobs($jobs, $filters, $calls, $now, $state, $cap);
        return $state;
    }

    // ------------------------------------------------------------------------
    // leapcrm_job_contact
    // ------------------------------------------------------------------------

    #[Test]
    public function job_becomes_a_dialable_contact(): void
    {
        $c = leapcrm_job_contact($this->job(8669154, 9400179));
        $this->assertSame('8669154', $c['job_id']);
        $this->assertSame('9400179', $c['customer_id']);
        $this->assertSame('Pat', $c['first_name']);
        $this->assertSame([['number' => '5551234567', 'phone_type' => '3', 'phone_label' => 'Cell']], $c['phones']);
        $this->assertSame(['address1' => '4 Test Court', 'address2' => '', 'city' => 'Taylors', 'state' => 'SC', 'zip' => '29687', 'country' => 'US'], $c['address']);
    }

    #[Test]
    public function cell_phones_go_first_and_duplicates_drop(): void
    {
        $c = leapcrm_job_contact($this->job(1, 2, [['home', '(555) 111-2222'], ['cell', '5553334444'], ['office', '555-111-2222'], ['fax', '5559990000']]));
        $this->assertSame(['5553334444', '5551112222', '5559990000'], array_column($c['phones'], 'number'));
        $this->assertSame(['3', '1', '1'], array_column($c['phones'], 'phone_type'));
    }

    #[Test]
    public function blank_street_and_null_state_pass_through_for_pb_address_fields(): void
    {
        // Live jobs can have address "" and state/country null with only a zip.
        $job = $this->job(1, 2);
        $job['address'] = ['address' => '', 'address_line_1' => '', 'city' => '', 'state' => null, 'country' => null, 'zip' => '29687'];
        $a = leapcrm_job_contact($job)['address'];
        $this->assertNull($a['state']);
        $this->assertSame('29687', $a['zip']);
    }

    #[Test]
    public function rows_without_id_or_customer_are_ignored(): void
    {
        $this->assertNull(leapcrm_job_contact(['id' => 5]));
        $this->assertNull(leapcrm_job_contact(['customer' => []]));
        $this->assertNull(leapcrm_job_contact('nope'));
    }

    // ------------------------------------------------------------------------
    // leapcrm_select_jobs
    // ------------------------------------------------------------------------

    #[Test]
    public function excluded_flags_and_missing_phones_are_left_out(): void
    {
        $s = $this->select([
            $this->job(1, 101, [['cell', '5550000001']], [31976]),  // DNC
            $this->job(2, 102, []),                                   // no phone
            $this->job(3, 103),
        ], ['exclude_flag_ids' => [31976]]);
        $this->assertSame(['3'], array_column($s['selected'], 'job_id'));
        $this->assertSame(1, $s['counts']['excluded_flag']);
        $this->assertSame(1, $s['counts']['no_phone']);
        $this->assertSame(3, $s['counts']['scanned']);
    }

    #[Test]
    public function only_flag_keeps_test_sessions_on_test_records(): void
    {
        $s = $this->select([$this->job(1, 101), $this->job(2, 102, [['cell', '5550000002']], [777])], ['only_flag_id' => 777]);
        $this->assertSame(['2'], array_column($s['selected'], 'job_id'));
        $this->assertSame(1, $s['counts']['not_test_flag']);
    }

    #[Test]
    public function a_lead_called_inside_the_cooldown_is_skipped(): void
    {
        $now = 1_000_000;
        $calls = ['1' => ['last' => $now - 3599, 'n' => 1], '2' => ['last' => $now - 7201, 'n' => 1]];
        $s = $this->select([$this->job(1, 101), $this->job(2, 102)], ['cooldown_seconds' => 7200], $calls, $now);
        $this->assertSame(['2'], array_column($s['selected'], 'job_id'));
        $this->assertSame(1, $s['counts']['called_recently']);
    }

    #[Test]
    public function the_attempts_cap_stops_a_lead(): void
    {
        $calls = ['1' => ['last' => 0, 'n' => 6], '2' => ['last' => 0, 'n' => 5]];
        $s = $this->select([$this->job(1, 101), $this->job(2, 102)], ['max_attempts' => 6], $calls);
        $this->assertSame(['2'], array_column($s['selected'], 'job_id'));
        $this->assertSame(1, $s['counts']['attempts_reached']);
    }

    #[Test]
    public function zero_means_off_for_cooldown_and_attempts(): void
    {
        $calls = ['1' => ['last' => 999_999, 'n' => 50]];
        $s = $this->select([$this->job(1, 101)], ['cooldown_seconds' => 0, 'max_attempts' => 0], $calls, 1_000_000);
        $this->assertCount(1, $s['selected']);
    }

    #[Test]
    public function one_job_per_customer_newest_wins_across_pages(): void
    {
        $state = [];
        leapcrm_select_jobs([$this->job(9, 101)], [], [], 0, $state);   // page 1: newest
        leapcrm_select_jobs([$this->job(4, 101), $this->job(3, 102)], [], [], 0, $state); // page 2
        $this->assertSame(['9', '3'], array_column($state['selected'], 'job_id'));
        $this->assertSame(1, $state['counts']['duplicate_customer']);
    }

    #[Test]
    public function stops_at_the_cap(): void
    {
        $jobs = [];
        for ($i = 1; $i <= 5; $i++) $jobs[] = $this->job($i, 100 + $i);
        $s = $this->select($jobs, [], [], 0, 3);
        $this->assertSame(['1', '2', '3'], array_column($s['selected'], 'job_id'));
    }

    // ------------------------------------------------------------------------
    // leapcrm_prefs_normalize
    // ------------------------------------------------------------------------

    private array $stages = [
        ['code' => '111', 'name' => 'Appointment', 'workflow_id' => 1, 'position' => 2, 'jobs_count' => 5],
        ['code' => '803231434', 'name' => 'Lead', 'workflow_id' => 1, 'position' => 1, 'jobs_count' => 2930],
    ];
    private array $flags = [
        ['id' => 25, 'title' => 'Bad Lead'],
        ['id' => 31976, 'title' => 'DNC'],
    ];

    #[Test]
    public function defaults_are_the_lead_stage_and_the_dnc_flag(): void
    {
        $p = leapcrm_prefs_normalize([], $this->stages, $this->flags);
        $this->assertSame(['803231434'], $p['stage_codes']);
        $this->assertSame([31976], $p['exclude_flag_ids']);
        $this->assertSame(0, $p['cooldown_value']);
        $this->assertSame('hours', $p['cooldown_unit']);
        $this->assertSame(0, $p['max_attempts']);
    }

    #[Test]
    public function saved_values_are_kept_when_they_still_exist(): void
    {
        $p = leapcrm_prefs_normalize(
            ['stage_codes' => ['111', 'gone'], 'exclude_flag_ids' => ['25', 999], 'cooldown_value' => '2', 'cooldown_unit' => 'hours', 'max_attempts' => 6],
            $this->stages, $this->flags
        );
        $this->assertSame(['111'], $p['stage_codes']);
        $this->assertSame([25], $p['exclude_flag_ids']);
        $this->assertSame(2, $p['cooldown_value']);
        $this->assertSame(6, $p['max_attempts']);
    }

    #[Test]
    public function an_empty_saved_exclude_list_means_exclude_nothing(): void
    {
        $p = leapcrm_prefs_normalize(['exclude_flag_ids' => []], $this->stages, $this->flags);
        $this->assertSame([], $p['exclude_flag_ids']);
    }

    #[Test]
    public function bad_values_fall_back_safely(): void
    {
        $p = leapcrm_prefs_normalize(['cooldown_unit' => 'weeks', 'cooldown_value' => -5, 'max_attempts' => 'abc'], $this->stages, $this->flags);
        $this->assertSame('hours', $p['cooldown_unit']);
        $this->assertSame(0, $p['cooldown_value']);
        $this->assertSame(0, $p['max_attempts']);
        $this->assertSame([], leapcrm_prefs_normalize([], [], [])['stage_codes']);
    }

    // ------------------------------------------------------------------------
    // Small helpers
    // ------------------------------------------------------------------------

    #[Test]
    public function cooldown_units(): void
    {
        $this->assertSame(1800, leapcrm_cooldown_seconds(30, 'minutes'));
        $this->assertSame(7200, leapcrm_cooldown_seconds(2, 'hours'));
        $this->assertSame(172800, leapcrm_cooldown_seconds(2, 'days'));
        $this->assertSame(7200, leapcrm_cooldown_seconds(2, 'fortnights'));
    }

    #[Test]
    public function record_url_matches_the_leap_web_app(): void
    {
        $this->assertSame(
            'https://app.jobprogress.com/#/customer-jobs/9325517/job/8585450/overview',
            leapcrm_record_url(9325517, 8585450)
        );
    }

    #[Test]
    public function call_history_is_per_pb_user_with_a_client_fallback(): void
    {
        $this->assertSame('m12345', leapcrm_calls_owner(12345, 'abc'));
        $this->assertSame('cabc-1', leapcrm_calls_owner(null, 'abc-1'));
        $this->assertSame('cabc', leapcrm_calls_owner('', 'a/b..c'));
    }
}
