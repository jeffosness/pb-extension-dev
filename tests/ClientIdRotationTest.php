<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * rotate_client_id() and the forward records behind it (security sweep
 * 2026-12-28). The invariants:
 *   1. Every provider's token file moves to the new id; nothing is left under the old.
 *   2. Code still holding the OLD id (session files, queues, OAuth states)
 *      reads and writes the NEW id's tokens through *_token_path().
 *   3. The old id is retired: client_id_retired() is true (API endpoints refuse it).
 *   4. A retry with the same pair is "already"; a different new id is "conflict".
 *   5. A new id that already holds anything is refused ("new_in_use").
 *   6. A refresh that lands under the old id mid-rotation is not lost (newer wins).
 *   7. The PhoneBurner member link follows the rotation.
 */
final class ClientIdRotationTest extends TestCase
{
    private array $ids = [];
    private array $members = [];

    private function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $id = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
        $this->ids[] = $id;
        return $id;
    }

    protected function tearDown(): void
    {
        foreach ($this->ids as $id) {
            foreach (CLIENT_ID_TOKEN_PROVIDERS as $prov) {
                @unlink(client_token_path_raw($prov, $id));
            }
            $fwd = client_id_forward_path($id);
            if ($fwd) @unlink($fwd);
            @unlink(client_token_path_raw('agencyzoom', $id) . '.lock');
        }
        $idxPath = client_index_file_path();
        $idx = load_client_index();
        foreach ($this->ids as $id) unset($idx[$id]);
        file_put_contents($idxPath, json_encode($idx, JSON_PRETTY_PRINT));
        foreach ($this->members as $m) @unlink(user_settings_file_path($m));
        $this->ids = $this->members = [];
    }

    private function seedAllProviders(string $id): void
    {
        save_pb_token($id, 'pat-' . $id);
        save_hs_tokens($id, ['access_token' => 'hs-' . $id]);
        foreach (['close', 'apollo', 'forth', 'leapcrm', 'agencyzoom'] as $prov) {
            atomic_write_json(client_token_path_raw($prov, $id), ['token' => $prov . '-' . $id]);
        }
    }

    #[Test]
    public function moves_every_provider_and_retires_the_old_id(): void
    {
        $old = $this->uuid();
        $new = $this->uuid();
        $this->seedAllProviders($old);

        $r = rotate_client_id($old, $new);

        $this->assertSame('rotated', $r['status']);
        $this->assertEqualsCanonicalizing(CLIENT_ID_TOKEN_PROVIDERS, $r['moved']);
        $this->assertSame([], $r['failed']);
        foreach (CLIENT_ID_TOKEN_PROVIDERS as $prov) {
            $this->assertFileDoesNotExist(client_token_path_raw($prov, $old), "$prov left under the old id");
            $this->assertFileExists(client_token_path_raw($prov, $new), "$prov missing under the new id");
        }
        $this->assertTrue(client_id_retired($old));
        $this->assertFalse(client_id_retired($new));
        $this->assertSame($new, client_id_current($old));
        $this->assertSame('pat-' . $old, load_pb_token($new), 'token content moved unchanged');
    }

    #[Test]
    public function code_holding_the_old_id_reads_and_writes_the_new_one(): void
    {
        $old = $this->uuid();
        $new = $this->uuid();
        save_pb_token($old, 'pat-1');
        save_hs_tokens($old, ['access_token' => 'a1']);
        rotate_client_id($old, $new);

        // A webhook / logger / transcript retry still holding the old id.
        $this->assertSame('pat-1', load_pb_token($old));
        $this->assertSame('a1', load_hs_tokens($old)['access_token']);

        // A token refresh saved under the old id lands on the new id.
        save_hs_tokens($old, ['access_token' => 'a2']);
        $this->assertFileDoesNotExist(client_token_path_raw('hubspot', $old));
        $this->assertSame('a2', load_hs_tokens($new)['access_token']);
    }

    #[Test]
    public function retry_with_the_same_pair_is_already_and_another_pair_conflicts(): void
    {
        $old = $this->uuid();
        $new = $this->uuid();
        save_pb_token($old, 'pat');
        $this->assertSame('rotated', rotate_client_id($old, $new)['status']);
        $this->assertSame('already', rotate_client_id($old, $new)['status']);
        $this->assertSame('conflict', rotate_client_id($old, $this->uuid())['status']);
        // Someone else held the old id: the id it moved to is revoked, so
        // neither caller keeps the tokens.
        $this->assertNull(load_pb_token($new), 'conflict wipes the rotated tokens');
        $this->assertTrue(client_id_retired($old));
        $this->assertTrue(client_id_retired($new), 'the first target is refused at the API');

        // Only once, and a revoked id can't be reused as a target.
        $this->assertSame('conflict', rotate_client_id($old, $this->uuid())['status']);
        $this->assertSame('new_in_use', rotate_client_id($this->uuid(), $new)['status']);
    }

    #[Test]
    public function conflict_removes_the_first_targets_member_link(): void
    {
        $old = $this->uuid();
        $attacker = $this->uuid();
        $member = 'test' . bin2hex(random_bytes(4));
        $this->members[] = $member;
        save_user_profile($old, $member, ['username' => 'u']);
        save_pb_token($old, 'pat');
        rotate_client_id($old, $attacker);           // someone holding a copy rotates first
        rotate_client_id($old, $this->uuid());       // the real install arrives: conflict

        $this->assertArrayNotHasKey($attacker, load_client_index());
        $this->assertNotContains($attacker, load_user_settings($member)['client_ids']);
    }

    #[Test]
    public function refuses_a_new_id_that_already_holds_data(): void
    {
        $old = $this->uuid();
        $victim = $this->uuid();
        save_pb_token($old, 'attacker');
        save_pb_token($victim, 'victim');

        $this->assertSame('new_in_use', rotate_client_id($old, $victim)['status']);
        $this->assertSame('victim', load_pb_token($victim), 'victim token untouched');
        $this->assertFalse(client_id_retired($old));

        // A retired id can't be reused as a target either.
        $a = $this->uuid();
        $b = $this->uuid();
        save_pb_token($a, 'pat');
        rotate_client_id($a, $b);
        $this->assertSame('new_in_use', rotate_client_id($this->uuid(), $a)['status']);
    }

    #[Test]
    public function rejects_malformed_input(): void
    {
        $old = $this->uuid();
        $this->assertSame('invalid', rotate_client_id($old, 'not-a-uuid')['status']);
        $this->assertSame('invalid', rotate_client_id($old, strtoupper($this->uuid()))['status']);
        $this->assertSame('invalid', rotate_client_id($old, $old)['status']);
        $this->assertSame('invalid', rotate_client_id('', $this->uuid())['status']);
        $this->assertSame('invalid', rotate_client_id($old, '../' . $this->uuid())['status']);
        $this->assertFalse(client_id_retired($old));
    }

    #[Test]
    public function newer_file_wins_when_both_sides_exist(): void
    {
        $old = $this->uuid();
        $new = $this->uuid();
        atomic_write_json(client_token_path_raw('agencyzoom', $old), ['refresh_token' => 'older']);
        touch(client_token_path_raw('agencyzoom', $old), time() - 60);
        atomic_write_json(client_token_path_raw('agencyzoom', $new), ['refresh_token' => 'newer']);

        $this->assertTrue(client_id_move_token_file('agencyzoom', $old, $new));
        $this->assertFileDoesNotExist(client_token_path_raw('agencyzoom', $old));
        $data = json_decode((string)file_get_contents(client_token_path_raw('agencyzoom', $new)), true);
        $this->assertSame('newer', $data['refresh_token']);

        // And the other way round: a refresh that landed on the OLD side wins.
        atomic_write_json(client_token_path_raw('agencyzoom', $new), ['refresh_token' => 'stale']);
        touch(client_token_path_raw('agencyzoom', $new), time() - 60);
        atomic_write_json(client_token_path_raw('agencyzoom', $old), ['refresh_token' => 'fresh']);
        $this->assertTrue(client_id_move_token_file('agencyzoom', $old, $new));
        $data = json_decode((string)file_get_contents(client_token_path_raw('agencyzoom', $new)), true);
        $this->assertSame('fresh', $data['refresh_token']);
    }

    #[Test]
    public function reads_fall_back_to_the_old_file_until_it_has_moved(): void
    {
        $old = $this->uuid();
        $new = $this->uuid();
        save_pb_token($old, 'pat');
        // Forward record only (the state mid-rotation, before files move).
        atomic_write_json(client_id_forward_path($old), ['to' => $new, 'rotated_at' => date('c'), 'complete' => false]);
        $this->assertFalse(client_id_retired($old), 'old id still authenticates until the move finishes');
        // (The extension only switches to $new after the server answers, i.e.
        // after the files moved, so nothing reads by $new mid-rotation.)
        $this->assertSame('pat', load_pb_token($old));
    }

    #[Test]
    public function member_link_follows_the_rotation(): void
    {
        $old = $this->uuid();
        $new = $this->uuid();
        $member = 'test' . bin2hex(random_bytes(4));
        $this->members[] = $member;
        save_user_profile($old, $member, ['username' => 'u', 'email_address' => 'u@example.com']);
        save_pb_token($old, 'pat');

        rotate_client_id($old, $new);

        $this->assertSame($member, resolve_member_user_id_for_client($new));
        $this->assertSame($member, resolve_member_user_id_for_client($old));
        $this->assertContains($new, load_user_settings($member)['client_ids']);
    }

    #[Test]
    public function chained_rotations_resolve_to_the_latest_id(): void
    {
        $a = $this->uuid();
        $b = $this->uuid();
        $c = $this->uuid();
        save_pb_token($a, 'pat');
        rotate_client_id($a, $b);
        rotate_client_id($b, $c);
        $this->assertSame($c, client_id_current($a));
        $this->assertSame('pat', load_pb_token($a));
        $this->assertTrue(client_id_retired($b));
    }

    #[Test]
    public function an_id_with_nothing_stored_writes_no_record(): void
    {
        $old = $this->uuid();
        $new = $this->uuid();
        $r = rotate_client_id($old, $new);
        $this->assertSame('rotated', $r['status']);
        $this->assertSame([], $r['moved']);
        $this->assertFileDoesNotExist(client_id_forward_path($old), 'no junk records for empty ids');
    }

    #[Test]
    public function an_interrupted_rotation_is_finished_by_the_retry(): void
    {
        $old = $this->uuid();
        $new = $this->uuid();
        save_pb_token($old, 'pat');
        atomic_write_json(client_id_forward_path($old), ['to' => $new, 'rotated_at' => date('c'), 'complete' => false]);

        $r = rotate_client_id($old, $new);
        $this->assertSame('rotated', $r['status']);
        $this->assertSame(['pb'], $r['moved']);
        $this->assertFileExists(client_token_path_raw('pb', $new));
        $this->assertTrue(client_id_retired($old));
        $this->assertSame('already', rotate_client_id($old, $new)['status']);
    }

    #[Test]
    public function the_old_id_stops_resolving_after_the_grace_period(): void
    {
        $old = $this->uuid();
        $new = $this->uuid();
        save_pb_token($new, 'pat');
        atomic_write_json(client_id_forward_path($old), [
            'to' => $new, 'complete' => true,
            'rotated_at' => date('c', time() - CLIENT_ID_FOLLOW_GRACE - 3600),
        ]);
        $this->assertNull(load_pb_token($old), 'a stale session token no longer reaches the new tokens');
        $this->assertTrue(client_id_retired($old), 'still refused at the API');
        $this->assertSame('pat', load_pb_token($new));
    }

    #[Test]
    public function an_oauth_state_minted_before_rotation_is_refused(): void
    {
        $old = $this->uuid();
        $new = $this->uuid();
        save_pb_token($old, 'pat');
        $state = oauth_state_create($old, 'hubspot');
        rotate_client_id($old, $new);
        $this->assertNull(oauth_state_consume($state, 'hubspot'));
    }

    #[Test]
    public function a_revoked_id_reads_nothing_and_writes_go_nowhere(): void
    {
        $old = $this->uuid();
        $first = $this->uuid();
        save_pb_token($old, 'pat');
        rotate_client_id($old, $first);
        rotate_client_id($old, $this->uuid()); // conflict: $first revoked

        $this->assertNull(load_pb_token($first));
        save_hs_tokens($first, ['access_token' => 'resurrected']); // a refresh that was in flight
        $this->assertNull(load_hs_tokens($first), 'a late write under a revoked id is unreadable');
        $this->assertFileDoesNotExist(client_token_path_raw('hubspot', $first));
    }

    #[Test]
    public function a_failed_revoke_is_retried_on_the_next_conflict(): void
    {
        $old = $this->uuid();
        $first = $this->uuid();
        save_pb_token($old, 'pat');
        rotate_client_id($old, $first);
        // Simulate: marked contested but the revoke never landed.
        $rec = json_decode((string)file_get_contents(client_id_forward_path($old)), true);
        $rec['contested'] = true;
        atomic_write_json(client_id_forward_path($old), $rec);
        $this->assertFalse(client_id_retired($first));

        $this->assertSame('conflict', rotate_client_id($old, $this->uuid())['status']);
        $this->assertTrue(client_id_retired($first));
        $this->assertNull(load_pb_token($first));
    }

    #[Test]
    public function a_conflict_revokes_every_hop_of_a_chain(): void
    {
        $a = $this->uuid();
        $b = $this->uuid();
        $c = $this->uuid();
        save_pb_token($a, 'pat');
        rotate_client_id($a, $b);               // someone holding a copy of A...
        rotate_client_id($b, $c);               // ...hops again
        $this->assertSame('conflict', rotate_client_id($a, $this->uuid())['status']);
        $this->assertTrue(client_id_retired($b));
        $this->assertTrue(client_id_retired($c));
        $this->assertNull(load_pb_token($c));
    }

}
