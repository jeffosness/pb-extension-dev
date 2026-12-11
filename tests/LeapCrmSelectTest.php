<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests for the Leap CRM launch logic (GH #292 PR 2), all pure functions:
 *
 *   leapcrm_job_contact($job)        — GET /jobs row → what we dial
 *   leapcrm_select_jobs(...)         — flags (fail closed), phones, per-customer
 *                                      cooldown/attempts, one decision per
 *                                      customer, repeats across pages, 500 cap
 *   leapcrm_prefs_normalize(...)     — defaults only when nothing was chosen;
 *                                      vanished stages/flags reported, never
 *                                      silently replaced or dropped
 *   leapcrm_stage_options / leapcrm_cooldown_seconds / leapcrm_empty_reason /
 *   leapcrm_record_url / leapcrm_calls_owner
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
    private function job(int $jobId, int $customerId, array $phones = [['cell', '5551234567']], ?array $flagIds = []): array
    {
        $customer = [
            'id' => $customerId,
            'first_name' => ' Pat ', 'last_name' => 'Sample', 'email' => 'pat@example.com',
            'phones' => ['data' => array_map(fn($p) => ['label' => $p[0], 'number' => $p[1], 'ext' => ''], $phones)],
        ];
        if ($flagIds !== null) {
            $customer['flags'] = ['data' => array_map(fn($id) => ['id' => $id, 'title' => 'F' . $id, 'for' => 'customer'], $flagIds)];
        }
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
            'customer' => $customer,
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
        $this->assertTrue($c['flags_known']);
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
    public function unknown_state_and_country_are_omitted_not_blanked(): void
    {
        // Live jobs can have state/country null; sending '' would clear PB's value.
        $job = $this->job(1, 2);
        $job['address'] = ['address' => '', 'address_line_1' => '', 'city' => '', 'state' => null, 'country' => null, 'zip' => '29687'];
        $a = leapcrm_job_contact($job)['address'];
        $this->assertArrayNotHasKey('state', $a);
        $this->assertArrayNotHasKey('country', $a);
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
    public function missing_flags_fail_closed_when_filtering_on_flags(): void
    {
        // If Leap stops returning customer.flags, a DNC customer must not be dialed.
        $s = $this->select([$this->job(1, 101, [['cell', '5550000001']], null)], ['exclude_flag_ids' => [31976]]);
        $this->assertSame([], $s['selected']);
        $this->assertSame(1, $s['counts']['flags_unknown']);

        // With no flag filter at all, missing flags don't matter.
        $this->assertCount(1, $this->select([$this->job(1, 101, [['cell', '5550000001']], null)])['selected']);
    }

    #[Test]
    public function only_flag_keeps_test_sessions_on_test_records(): void
    {
        $s = $this->select([$this->job(1, 101), $this->job(2, 102, [['cell', '5550000002']], [777])], ['only_flag_id' => 777]);
        $this->assertSame(['2'], array_column($s['selected'], 'job_id'));
        $this->assertSame(1, $s['counts']['not_test_flag']);
    }

    #[Test]
    public function a_customer_called_inside_the_cooldown_is_skipped(): void
    {
        $now = 1_000_000;
        $calls = ['101' => ['last' => $now - 3599, 'n' => 1], '102' => ['last' => $now - 7201, 'n' => 1]];
        $s = $this->select([$this->job(1, 101), $this->job(2, 102)], ['cooldown_seconds' => 7200], $calls, $now);
        $this->assertSame(['2'], array_column($s['selected'], 'job_id'));
        $this->assertSame(1, $s['counts']['called_recently']);
    }

    #[Test]
    public function the_cooldown_cannot_be_dodged_through_the_customers_other_job(): void
    {
        // Review finding (PR #294): customer 101 has two jobs in the stage and
        // was called an hour ago. Neither job may be dialed.
        $now = 1_000_000;
        $calls = ['101' => ['last' => $now - 3600, 'n' => 1]];
        $s = $this->select([$this->job(9, 101), $this->job(4, 101)], ['cooldown_seconds' => 86400], $calls, $now);
        $this->assertSame([], $s['selected']);
        $this->assertSame(1, $s['counts']['called_recently']);
        $this->assertSame(1, $s['counts']['duplicate_customer']);
    }

    #[Test]
    public function the_attempts_cap_stops_a_customer(): void
    {
        $calls = ['101' => ['last' => 0, 'n' => 6], '102' => ['last' => 0, 'n' => 5]];
        $s = $this->select([$this->job(1, 101), $this->job(7, 101), $this->job(2, 102)], ['max_attempts' => 6], $calls);
        $this->assertSame(['2'], array_column($s['selected'], 'job_id'));
        $this->assertSame(1, $s['counts']['attempts_reached']);
    }

    #[Test]
    public function zero_means_off_for_cooldown_and_attempts(): void
    {
        $calls = ['101' => ['last' => 999_999, 'n' => 50]];
        $s = $this->select([$this->job(1, 101)], ['cooldown_seconds' => 0, 'max_attempts' => 0], $calls, 1_000_000);
        $this->assertCount(1, $s['selected']);
    }

    #[Test]
    public function one_job_per_customer_newest_wins_across_pages(): void
    {
        $state = [];
        leapcrm_select_jobs([$this->job(9, 101)], [], [], 0, $state);                     // page 1: newest
        leapcrm_select_jobs([$this->job(4, 101), $this->job(3, 102)], [], [], 0, $state); // page 2
        $this->assertSame(['9', '3'], array_column($state['selected'], 'job_id'));
        $this->assertSame(1, $state['counts']['duplicate_customer']);
    }

    #[Test]
    public function a_job_seen_again_on_a_shifted_page_counts_once(): void
    {
        $state = [];
        leapcrm_select_jobs([$this->job(9, 101), $this->job(8, 102)], [], [], 0, $state);
        leapcrm_select_jobs([$this->job(8, 102), $this->job(7, 103)], [], [], 0, $state); // 8 pushed down a page
        $this->assertSame(['9', '8', '7'], array_column($state['selected'], 'job_id'));
        $this->assertSame(1, $state['counts']['repeated_job']);
        $this->assertSame(3, $state['counts']['scanned']);
    }

    #[Test]
    public function stops_at_the_cap(): void
    {
        $jobs = [];
        for ($i = 1; $i <= 5; $i++) $jobs[] = $this->job($i, 100 + $i);
        $s = $this->select($jobs, [], [], 0, 3);
        $this->assertSame(['1', '2', '3'], array_column($s['selected'], 'job_id'));
    }

    #[Test]
    public function empty_reason_names_what_happened(): void
    {
        $msg = leapcrm_empty_reason(['scanned' => 5, 'excluded_flag' => 2, 'not_test_flag' => 3]);
        $this->assertStringContainsString('2 have an excluded flag', $msg);
        $this->assertStringContainsString("3 don't have the test flag", $msg);
        $this->assertSame('That stage has no leads right now.', leapcrm_empty_reason(['scanned' => 0]));
    }

    // ------------------------------------------------------------------------
    // leapcrm_stage_options + leapcrm_prefs_normalize
    // ------------------------------------------------------------------------

    private function stages(): array
    {
        return leapcrm_stage_options([
            ['code' => '111', 'name' => 'Appointment', 'workflow_id' => 1, 'position' => 2, 'jobs_count' => 5],
            ['code' => '803231434', 'name' => 'Lead', 'workflow_id' => 1, 'position' => 1, 'jobs_count' => 2930],
        ]);
    }

    private array $flags = [
        ['id' => 25, 'title' => 'Bad Lead'],
        ['id' => 31976, 'title' => 'DNC'],
    ];

    #[Test]
    public function stages_are_sorted_by_workflow_then_position(): void
    {
        $this->assertSame(['803231434', '111'], array_column($this->stages(), 'code'));
    }

    #[Test]
    public function defaults_are_the_lead_stage_and_the_dnc_flag(): void
    {
        $p = leapcrm_prefs_normalize([], $this->stages(), $this->flags);
        $this->assertSame(['803231434'], $p['stage_codes']);
        $this->assertSame([31976], $p['exclude_flag_ids']);
        $this->assertSame(0, $p['cooldown_value']);
        $this->assertSame('hours', $p['cooldown_unit']);
        $this->assertSame(0, $p['max_attempts']);
        $this->assertSame([], $p['missing_stage_codes']);
        $this->assertSame([], $p['missing_flag_ids']);
    }

    #[Test]
    public function saved_values_are_kept(): void
    {
        $p = leapcrm_prefs_normalize(
            ['stage_codes' => ['111'], 'exclude_flag_ids' => ['25'], 'cooldown_value' => '2', 'cooldown_unit' => 'hours', 'max_attempts' => 6],
            $this->stages(), $this->flags
        );
        $this->assertSame(['111'], $p['stage_codes']);
        $this->assertSame([25], $p['exclude_flag_ids']);
        $this->assertSame(2, $p['cooldown_value']);
        $this->assertSame(6, $p['max_attempts']);
    }

    #[Test]
    public function a_vanished_stage_is_reported_never_replaced(): void
    {
        // Review finding (PR #294): don't silently dial "Lead" when the chosen stage is gone.
        $p = leapcrm_prefs_normalize(['stage_codes' => ['gone']], $this->stages(), $this->flags);
        $this->assertSame([], $p['stage_codes']);
        $this->assertSame(['gone'], $p['missing_stage_codes']);
    }

    #[Test]
    public function a_vanished_excluded_flag_is_kept_and_reported(): void
    {
        // Review finding (PR #294): dropping it would quietly stop excluding DNC.
        $p = leapcrm_prefs_normalize(['exclude_flag_ids' => [31976, 99999]], $this->stages(), $this->flags);
        $this->assertSame([31976, 99999], $p['exclude_flag_ids']);
        $this->assertSame([99999], $p['missing_flag_ids']);
    }

    #[Test]
    public function an_empty_saved_exclude_list_means_exclude_nothing(): void
    {
        $p = leapcrm_prefs_normalize(['exclude_flag_ids' => []], $this->stages(), $this->flags);
        $this->assertSame([], $p['exclude_flag_ids']);
    }

    #[Test]
    public function crafted_values_are_bounded(): void
    {
        $p = leapcrm_prefs_normalize([
            'cooldown_unit' => ['x'], 'cooldown_value' => 1e15, 'max_attempts' => 'abc',
            'stage_codes' => [['nested'], '111'], 'exclude_flag_ids' => [['nested'], -4, '25'],
        ], $this->stages(), $this->flags);
        $this->assertSame('hours', $p['cooldown_unit']);
        $this->assertSame(525600, $p['cooldown_value']);
        $this->assertSame(0, $p['max_attempts']);
        $this->assertSame(['111'], $p['stage_codes']);
        $this->assertSame([25], $p['exclude_flag_ids']);
        $this->assertSame([], leapcrm_prefs_normalize([], [], [])['stage_codes']);
    }

    // ------------------------------------------------------------------------
    // Small helpers
    // ------------------------------------------------------------------------

    #[Test]
    public function cooldown_units_and_cap(): void
    {
        $this->assertSame(1800, leapcrm_cooldown_seconds(30, 'minutes'));
        $this->assertSame(7200, leapcrm_cooldown_seconds(2, 'hours'));
        $this->assertSame(172800, leapcrm_cooldown_seconds(2, 'days'));
        $this->assertSame(7200, leapcrm_cooldown_seconds(2, 'fortnights'));
        $this->assertSame(365 * 86400, leapcrm_cooldown_seconds(1e15, 'days'));
        $this->assertSame(0, leapcrm_cooldown_seconds('abc', 'hours'));
    }

    #[Test]
    public function follow_me_stays_on_the_leap_address_the_rep_launched_from(): void
    {
        // Pilot 2026-12-08: a rep signed in at jobprogress.com/app was sent to
        // app.jobprogress.com and had to sign in again.
        $this->assertSame('https://www.jobprogress.com/app/', leapcrm_app_base('https://www.jobprogress.com/app/?__hstc=1#/workcenter'));
        $this->assertSame('https://app.jobprogress.com/', leapcrm_app_base('https://app.jobprogress.com/#/workcenter'));
        $this->assertSame('https://www.jobprogress.com/app/#/customer-jobs/1/job/2/overview',
            leapcrm_record_url(1, 2, leapcrm_app_base('https://www.jobprogress.com/app/')));
        foreach (['https://evil.com/app/', 'https://jobprogress.com.evil.com/', 'http://app.jobprogress.com/', '', 'not a url'] as $bad) {
            $this->assertSame('https://app.jobprogress.com/', leapcrm_app_base($bad), $bad);
        }
    }

    #[Test]
    public function lead_limits_are_limited_to_the_offered_choices(): void
    {
        $this->assertSame(250, leapcrm_lead_limit('250'));
        $this->assertSame(LEAPCRM_DEFAULT_LEAD_LIMIT, leapcrm_lead_limit(7));
        $this->assertSame(LEAPCRM_DEFAULT_LEAD_LIMIT, leapcrm_lead_limit(null));
        $this->assertSame(500, leapcrm_lead_limit(500));
        $this->assertSame(LEAPCRM_DEFAULT_LEAD_LIMIT, leapcrm_lead_limit(501));
        $this->assertSame(50, leapcrm_prefs_normalize(['lead_limit' => 50], $this->stages(), $this->flags)['lead_limit']);
    }

    #[Test]
    public function a_flag_search_customer_becomes_its_newest_job_in_the_stage(): void
    {
        // Shape of GET /customers?...&includes[]=jobs,phones,flags,address (live, Dec 2026).
        $cust = [
            'id' => 9400179, 'first_name' => 'Pat', 'last_name' => 'Sample', 'email' => 'pat@example.com',
            'phones' => ['data' => [['label' => 'cell', 'number' => '5551234567', 'ext' => '']]],
            'flags'  => ['data' => [['id' => 31478, 'title' => 'LHV', 'for' => 'customer']]],
            'address' => ['address' => '1 Main', 'city' => 'Taylors', 'state' => ['code' => 'SC'], 'country' => ['code' => 'US'], 'zip' => '29687'],
            'jobs' => ['data' => [
                ['id' => 1, 'created_at' => '2026-11-01 10:00:00', 'current_stage' => ['code' => '803231434']],
                ['id' => 2, 'created_at' => '2026-11-20 10:00:00', 'current_stage' => ['code' => '803231434']],
                ['id' => 3, 'created_at' => '2026-12-01 10:00:00', 'current_stage' => ['code' => '111']],
            ]],
        ];
        $row = leapcrm_customer_job_row($cust, ['803231434']);
        $this->assertSame(2, $row['id'], 'newest job in the chosen stage');
        $c = leapcrm_job_contact($row);
        $this->assertSame('2', $c['job_id']);
        $this->assertSame('9400179', $c['customer_id']);
        $this->assertSame([31478], $c['flag_ids']);
        $this->assertSame('SC', $c['address']['state']);
        $this->assertNull(leapcrm_customer_job_row($cust, ['999']));
        $this->assertNull(leapcrm_customer_job_row(['id' => 5], ['803231434']));
    }

    #[Test]
    public function only_active_jobs_come_back_from_the_job_list(): void
    {
        // The customer search returns lost jobs like active ones; /jobs?job_ids[]
        // returns only the active ones (verified live 2026-12-11).
        $asked = [];
        $get = function (string $p) use (&$asked) {
            $asked[] = $p;
            return [200, ['data' => [['id' => 1], ['id' => 3]]], '', []];   // job 2 is lost
        };
        $r = leapcrm_active_job_ids($get, [1, 2, 3, 2]);
        $this->assertSame(['1' => true, '3' => true], $r['active']);
        $this->assertSame(['1' => true, '2' => true, '3' => true], $r['checked']);
        $this->assertNull($r['stopped']);
        $this->assertSame(['jobs?job_ids[]=1&job_ids[]=2&job_ids[]=3&limit=100'], $asked, 'deduped, one request');
    }

    #[Test]
    public function the_active_check_asks_100_at_a_time_and_keeps_the_failure(): void
    {
        $calls = 0;
        $ok = function (string $p) use (&$calls) {
            $calls++;
            preg_match_all('/job_ids\[\]=(\d+)/', $p, $m);
            return [200, ['data' => array_map(fn($i) => ['id' => (int)$i], $m[1])], '', []];
        };
        $this->assertCount(150, leapcrm_active_job_ids($ok, range(1, 150))['active']);
        $this->assertSame(2, $calls);
        // A failed request: nothing after it counts as checked, and Leap's answer is kept for the log.
        $r = leapcrm_active_job_ids(fn($p) => [429, ['message' => 'Too Many Attempts.'], '', ['http_code' => 429]], [1]);
        $this->assertSame([], $r['checked']);
        $this->assertSame('leap_error', $r['stopped']);
        $this->assertSame(429, $r['fail'][0]);
        $this->assertSame('Too Many Attempts.', $r['fail'][1]['message']);
        $odd = leapcrm_active_job_ids(fn($p) => [200, ['message' => 'odd'], '', []], [1]);
        $this->assertSame('leap_error', $odd['stopped']);
        // Second chunk fails: the first chunk's answers stand.
        $n = 0;
        $half = function (string $p) use (&$n, $ok) { return ++$n === 1 ? $ok($p) : [500, null, '', []]; };
        $r = leapcrm_active_job_ids($half, range(1, 150));
        $this->assertCount(100, $r['checked']);
        $this->assertSame('leap_error', $r['stopped']);
    }

    #[Test]
    public function the_active_check_stops_at_the_deadline_but_always_asks_once(): void
    {
        $calls = 0;
        $get = function (string $p) use (&$calls) {
            $calls++;
            preg_match_all('/job_ids\[\]=(\d+)/', $p, $m);
            return [200, ['data' => array_map(fn($i) => ['id' => (int)$i], $m[1])], '', []];
        };
        $r = leapcrm_active_job_ids($get, range(1, 250), microtime(true) - 1);
        $this->assertSame(1, $calls, 'first batch even past the deadline, then stop');
        $this->assertCount(100, $r['checked']);
        $this->assertArrayHasKey('1', $r['checked'], 'in the order given (newest first)');
        $this->assertSame('time_budget', $r['stopped']);
    }

    #[Test]
    public function a_customer_whose_newest_job_is_lost_gets_their_older_active_job(): void
    {
        // Codex review: filter lost jobs BEFORE picking the newest one.
        $cust = [
            'id' => 9400179, 'first_name' => 'Pat',
            'phones' => ['data' => [['label' => 'cell', 'number' => '5551234567']]],
            'flags' => ['data' => []],
            'jobs' => ['data' => [
                ['id' => 10, 'created_at' => '2026-12-01 10:00:00', 'current_stage' => ['code' => '803231434']],   // lost
                ['id' => 11, 'created_at' => '2026-11-01 10:00:00', 'current_stage' => ['code' => '803231434']],   // active
            ]],
        ];
        $this->assertSame(['10', '11'], leapcrm_customer_stage_job_ids($cust, ['803231434']));
        $this->assertSame(10, leapcrm_customer_job_row($cust, ['803231434'])['id'], 'without the check: the lost one');
        $this->assertSame(11, leapcrm_customer_job_row($cust, ['803231434'], ['11' => true])['id']);
        $this->assertNull(leapcrm_customer_job_row($cust, ['803231434'], []), 'all lost: no row');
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
