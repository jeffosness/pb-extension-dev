<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/../server/public/api/crm/agencyzoom/agencyzoom_helpers.php';
require_once __DIR__ . '/../server/public/api/crm/agencyzoom/agencyzoom_call_logger.php';

/**
 * AgencyZoom call logging (GH #277). Locks in the rules agreed with Jeff:
 *   - a call closes the lead's OLDEST open "call" task due today or earlier,
 *     assigned to this rep — never a teammate's, a future one, or another type
 *   - one task per lead per session: later calls append to the same task doc
 *   - everything we write to AgencyZoom's HTML comments is escaped
 * plus the token parsing the 7-day refresh relies on.
 */
final class AgencyZoomHelpersTest extends TestCase
{
    private const ME = 186039;

    /** A task row shaped like GET leads/{id}/tasks (captured 2026-12-04). */
    private function task(int $id, string $due, string $type = 'call', int $assignee = self::ME, int $status = 0): array
    {
        return [
            'id' => $id, 'title' => 'Call Lead', 'status' => $status,
            'dueDate' => $due, 'taskDateTime' => $due . ' 23:59:59',
            'comments' => '<p>Original</p>',
            'assignees' => [['id' => $assignee, 'firstname' => 'A', 'lastname' => 'B', 'isEmployee' => true]],
            'agencyTodo' => ['taskType' => $type],
        ];
    }

    private function jwt(array $claims): string
    {
        $b = fn($a) => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');
        return $b(['typ' => 'JWT', 'alg' => 'HS256']) . '.' . $b($claims) . '.sig';
    }

    // --- picking the task --------------------------------------------------

    #[Test]
    public function picks_the_oldest_open_call_task_due_by_today(): void
    {
        $tasks = [
            $this->task(3, '2026-08-13'),
            $this->task(1, '2026-08-11'),
            $this->task(2, '2026-08-12'),
        ];
        $this->assertSame(1, az_pick_task($tasks, self::ME, '2026-12-04')['id']);
    }

    #[Test]
    public function a_task_due_today_counts_but_tomorrow_does_not(): void
    {
        $this->assertSame(5, az_pick_task([$this->task(5, '2026-12-04')], self::ME, '2026-12-04')['id']);
        $this->assertNull(az_pick_task([$this->task(6, '2026-12-05')], self::ME, '2026-12-04'));
    }

    #[Test]
    public function never_closes_other_types_other_reps_or_completed_tasks(): void
    {
        $tasks = [
            $this->task(1, '2026-01-01', 'email'),
            $this->task(2, '2026-01-01', 'meeting'),
            $this->task(3, '2026-01-01', 'call', 999),
            $this->task(4, '2026-01-01', 'call', self::ME, 1),
        ];
        $this->assertNull(az_pick_task($tasks, self::ME, '2026-12-04'));
    }

    #[Test]
    public function close_tasks_setting_defaults_on_and_only_an_explicit_false_turns_it_off(): void
    {
        // Every token file written before the setting existed has no key: unchanged behavior.
        $this->assertTrue(az_close_tasks_enabled(['refresh_token' => 'r']));
        $this->assertTrue(az_close_tasks_enabled(null));
        $this->assertTrue(az_close_tasks_enabled(['close_tasks' => true]));
        $this->assertFalse(az_close_tasks_enabled(['close_tasks' => false]));
        // Only a real false opts out; junk never silently stops closing tasks.
        $this->assertTrue(az_close_tasks_enabled(['close_tasks' => 0]));
        $this->assertTrue(az_close_tasks_enabled(['close_tasks' => 'false']));
        $this->assertTrue(az_close_tasks_enabled(['close_tasks' => null]));
    }

    #[Test]
    public function unknown_assignee_closes_nothing(): void
    {
        $this->assertNull(az_pick_task([$this->task(1, '2026-01-01')], null, '2026-12-04'));
    }

    #[Test]
    public function today_comes_from_pb_start_time_when_present(): void
    {
        $this->assertSame('2026-12-04', az_today_ymd('2026-12-04 22:10:00'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', az_today_ymd(''));
    }

    // --- HTML blocks ---------------------------------------------------------

    #[Test]
    public function call_block_carries_result_duration_time_and_recording(): void
    {
        $html = az_build_call_block([
            'status' => 'Set Appointment', 'duration' => 245,
            'start_time' => '2026-12-04 10:42:13',
            'recording_url' => 'http://example.com/rec.mp3',
            'notes' => ['Call back Tuesday', '  '],
        ]);
        $this->assertStringContainsString('Set Appointment', $html);
        $this->assertStringContainsString('4m 05s', $html);
        $this->assertStringContainsString('Dec 4, 2026 10:42 AM', $html);
        $this->assertStringContainsString('href="https://example.com/rec.mp3"', $html, 'http upgraded to https');
        $this->assertStringContainsString('Call back Tuesday', $html);
    }

    #[Test]
    public function call_block_escapes_everything_and_drops_unsafe_links(): void
    {
        $html = az_build_call_block([
            'status' => '<script>x</script>',
            'recording_url' => 'javascript:alert(1)',
            'notes' => ['<img src=x onerror=alert(1)>'],
        ]);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('Listen to recording', $html);
    }

    #[Test]
    public function durations_read_naturally(): void
    {
        $this->assertSame('0s', az_format_duration(0));
        $this->assertSame('45s', az_format_duration(45));
        $this->assertSame('4m 05s', az_format_duration(245));
        $this->assertSame('1h 02m 09s', az_format_duration(3729));
    }

    #[Test]
    public function transcript_block_labels_speakers_and_escapes(): void
    {
        $html = az_build_transcript_block("Wants a quote\n<b>soon</b>", [
            ['speaker' => 'member', 'text' => 'Hi, this is Isaac'],
            ['speaker' => 'contact', 'text' => 'Hello <there>'],
        ]);
        $this->assertStringContainsString('AI summary', $html);
        $this->assertStringContainsString('Agent: Hi, this is Isaac', $html);
        $this->assertStringContainsString('Contact: Hello &lt;there&gt;', $html);
        $this->assertStringNotContainsString('<b>soon', $html);
        $this->assertNull(az_build_transcript_block('', []));
    }

    #[Test]
    public function long_transcripts_are_capped_as_valid_utf8(): void
    {
        $html = az_build_transcript_block('', [['speaker' => 'contact', 'text' => str_repeat('é', 15000)]]);
        $this->assertStringContainsString('transcript truncated', $html);
        $this->assertNotFalse(json_encode($html));
    }

    // --- task doc (one task per lead per session) --------------------------

    #[Test]
    public function blocks_render_after_the_original_and_transcripts_sit_under_their_call(): void
    {
        $doc = ['original_html' => '<p>Original</p>', 'blocks' => []];
        $doc = az_doc_upsert_block($doc, ['key' => 'call:1', 'html' => '[c1]']);
        $doc = az_doc_upsert_block($doc, ['key' => 'call:2', 'html' => '[c2]']);
        $doc = az_doc_upsert_block($doc, ['key' => 'tx:1', 'html' => '[t1]'], 'call:1');
        $this->assertSame('<p>Original</p>[c1][t1][c2]', az_render_task_comments($doc));

        // A transcript update replaces its block in place.
        $doc = az_doc_upsert_block($doc, ['key' => 'tx:1', 'html' => '[t1b]'], 'call:1');
        $this->assertSame('<p>Original</p>[c1][t1b][c2]', az_render_task_comments($doc));
    }

    #[Test]
    public function doc_key_is_per_session_and_lead(): void
    {
        $a = az_task_doc_key('session-a', '86823295');
        $this->assertSame($a, az_task_doc_key('session-a', '86823295'));
        $this->assertNotSame($a, az_task_doc_key('session-b', '86823295'), 'a new session gets a new task');
        $this->assertNotSame($a, az_task_doc_key('session-a', '86823296'));
        $this->assertMatchesRegularExpression('/^az[a-f0-9]{40}$/', $a);
    }

    #[Test]
    public function task_doc_round_trips_and_rejects_foreign_keys(): void
    {
        $key = az_task_doc_key(bin2hex(random_bytes(8)), '1');
        try {
            $this->assertTrue(az_task_doc_save($key, ['task_id' => 7, 'blocks' => []]));
            $this->assertSame(7, az_task_doc_load($key)['task_id']);
            $this->assertSame(7, az_with_lead_lock('client-x', '1', fn() => az_task_doc_load($key)['task_id']));
        } finally {
            @unlink(az_task_doc_path($key));
            foreach (glob(transcripts_dir() . '/lock_azl*.json') ?: [] as $f) @unlink($f);
        }
        $this->assertNull(az_task_doc_path('../../etc/passwd'));
        $this->assertNull(az_task_doc_path('d' . str_repeat('a', 40)), 'transcript-target keys are not task docs');
    }

    // --- tokens --------------------------------------------------------------

    #[Test]
    public function user_id_comes_from_base64_sub(): void
    {
        $this->assertSame(199554, az_user_id_from_jwt($this->jwt(['sub' => 'MTk5NTU0'])));
        $this->assertSame(42, az_user_id_from_jwt($this->jwt(['sub' => '42'])));
        $this->assertNull(az_user_id_from_jwt($this->jwt(['sub' => 'not-a-number'])));
        $this->assertNull(az_user_id_from_jwt('garbage'));
    }

    #[Test]
    public function auth_response_maps_to_token_fields_using_jwt_expiry(): void
    {
        $now = 1796427821;
        // Real shape: only the refresh token carries `sub`.
        $t = az_tokens_from_auth_response([
            'jwt'          => $this->jwt(['aud' => 'x', 'exp' => $now + 86400]),
            'refreshToken' => $this->jwt(['type' => 'refresh', 'sub' => 'MTk5NTU0', 'exp' => $now + 604800]),
            'expiresIn'    => 86400,
        ], $now);
        $this->assertSame($now + 86400 - AZ_JWT_EARLY_REFRESH_SECONDS, $t['expires_at']);
        $this->assertSame($now + 604800, $t['refresh_expires_at']);
        $this->assertSame(199554, $t['user_id']);
        $this->assertFalse($t['needs_reconnect']);
        $this->assertArrayNotHasKey('password', $t);

        $this->assertNull(az_tokens_from_auth_response(['jwt' => 'x'], $now), 'legacy v1 login (no refresh token) is rejected');
        $this->assertNull(az_tokens_from_auth_response(null, $now));
    }

    // --- review fixes (Codex / hostile reviewers) ----------------------------

    #[Test]
    public function only_agencyzoom_rows_identify_the_lead(): void
    {
        // A PB contact can carry another CRM's id that collides with a lead id
        // in this session; Codex reproduced the old resolver picking it.
        $state = ['contacts_map' => ['111' => [], '222' => []]];
        $payload = ['contact' => ['external_crm_data' => [
            ['crm_id' => '111', 'crm_name' => 'hubspot'],
            ['crm_id' => '222', 'crm_name' => 'agencyzoom'],
        ]]];
        $this->assertSame('222', agencyzoom_resolve_called_lead($state, $payload, 'client-x'));
    }

    #[Test]
    public function transcript_parts_are_built_separately(): void
    {
        [$s, $t] = az_build_transcript_parts('Summary', []);
        $this->assertStringContainsString('AI summary', $s);
        $this->assertSame('', $t);
        [$s, $t] = az_build_transcript_parts('', [['speaker' => 'member', 'text' => 'Hi']]);
        $this->assertSame('', $s);
        $this->assertStringContainsString('Agent: Hi', $t);
    }

    #[Test]
    public function comparable_text_matches_agencyzooms_stripped_copy(): void
    {
        // Shape GET tasks/{id} returned for a task we'd written (2026-12-04):
        // tags gone, <br/> → a space, adjacent <p>s glued with NO space,
        // &middot; left as an entity.
        $ours = '<p>Line one<br/>Line two</p><p><strong>PhoneBurner call</strong> &middot; No Answer &middot; 18s</p>';
        $theirs = "Line one Line twoPhoneBurner call &middot; No Answer &middot; 18s";
        $this->assertSame(az_comparable_text($ours), az_comparable_text($theirs));
        $this->assertNotSame(az_comparable_text($ours), az_comparable_text($theirs . ' Rep added this'));
    }

    #[Test]
    public function call_done_shape_resolves_via_external_id(): void
    {
        // The real call_done shape (2026-12-05 dev test): no external_crm_data,
        // contact.external_id = the lead id the scan launch set. This is the
        // path every live AgencyZoom call takes; the first dev test skipped it.
        $state = ['contacts_map' => ['86823289' => []]];
        $payload = ['contact' => ['external_id' => '86823289', 'user_id' => '']];
        $this->assertSame('86823289', agencyzoom_resolve_called_lead($state, $payload, 'client-x'));
    }

    #[Test]
    public function ecd_rows_without_crm_name_still_count(): void
    {
        $state = ['contacts_map' => ['5' => []]];
        $payload = ['contact' => ['external_crm_data' => [['crm_id' => '5']]]];
        $this->assertSame('5', agencyzoom_resolve_called_lead($state, $payload, 'client-x'));
    }

    // --- launch: building PB contacts from API lead + scanned row ----------

    #[Test]
    public function launch_contact_has_both_phones_address_and_lead_id(): void
    {
        $lead = ['id' => 86823295, 'firstname' => 'Luke', 'lastname' => 'Cage', 'email' => 'powercage@phoneburner.biz',
                 'phone' => '(716) 293-2368', 'secondaryPhone' => '(901) 295-4326',
                 'streetAddress' => '11 Wall St', 'city' => 'New York city', 'state' => 'New York', 'zip' => '', 'country' => 'USA'];
        $c = az_build_pb_contact('86823295', $lead, ['phone' => '(716) 293-2368', 'name' => 'Luke Cage']);
        $pb = $c['pb'] + pb_address_fields($c['address']); // as the launch file merges it
        $map = $c['map'];
        $this->assertSame('(716) 293-2368', $pb['phone']);
        $this->assertSame([['number' => '(901) 295-4326', 'phone_type' => '1', 'phone_label' => 'Secondary']], $pb['additional_phone']);
        $this->assertSame('86823295', $pb['external_id'], 'call_done resolves the lead via external_id');
        $this->assertSame([['crm_id' => '86823295', 'crm_name' => 'agencyzoom']], $pb['external_crm_data']);
        $this->assertSame('11 Wall St', $pb['address1']);
        $this->assertSame('NY', $pb['state']);
        $this->assertSame('86823295', $map['crm_identifier']);
        $this->assertSame('https://app.agencyzoom.com/lead/index?id=86823295', $map['record_url']);
    }

    #[Test]
    public function launch_contact_skips_a_duplicate_secondary_and_falls_back_to_scan(): void
    {
        $pb = az_build_pb_contact('1', ['phone' => '716-293-2368', 'secondaryPhone' => '(716) 293-2368'], ['phone' => 'x'])['pb'];
        $this->assertArrayNotHasKey('additional_phone', $pb, 'same number in both fields is dialed once');
        $pb = az_build_pb_contact('1', ['phone' => '(202) 555-0123', 'secondaryPhone' => '+12025550123'], ['phone' => 'x'])['pb'];
        $this->assertArrayNotHasKey('additional_phone', $pb, '+1 form of the same number is the same number (Codex)');

        // Lead missing from the API search: dial from the scanned row.
        $c = az_build_pb_contact('2', null, ['phone' => '(402) 226-6458', 'name' => 'Jamie Madrox', 'email' => 'j@x.biz']);
        $pb = $c['pb'] + pb_address_fields($c['address']);
        $this->assertSame('(402) 226-6458', $pb['phone']);
        $this->assertSame('Jamie', $pb['first_name']);
        $this->assertSame('Madrox', $pb['last_name']);
        $this->assertArrayNotHasKey('address1', $pb, 'no lead row → no address sent (never wipe PB data)');

        $this->assertNull(az_build_pb_contact('3', null, ['phone' => '']), 'no phone → not dialable');
    }
}

