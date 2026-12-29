<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * purge_idle_client_tokens(): a browser unused for TOKEN_IDLE_DAYS loses every
 * stored token (Jeff, 2026-12-28). The invariants:
 *   1. Idle past the cutoff: every provider's file is deleted, marker removed.
 *   2. Used within the cutoff: untouched.
 *   3. Tokens with no marker yet (stored before this shipped): the clock starts
 *      now; nothing is deleted on the first run.
 *   4. Dry run changes nothing.
 *   5. CLI work (crons) never counts as use.
 */
final class IdleTokenPurgeTest extends TestCase
{
    private array $ids = [];

    private function id(): string
    {
        $id = 'idle-test-' . bin2hex(random_bytes(6));
        $this->ids[] = $id;
        return $id;
    }

    protected function tearDown(): void
    {
        foreach ($this->ids as $id) {
            foreach (CLIENT_ID_TOKEN_PROVIDERS as $prov) @unlink(client_token_path_raw($prov, $id));
            @unlink(client_id_last_used_path($id));
        }
        $this->ids = [];
    }

    private function seed(string $id, ?int $lastUsed): void
    {
        atomic_write_json(client_token_path_raw('pb', $id), ['pat' => 'p']);
        atomic_write_json(client_token_path_raw('hubspot', $id), ['access_token' => 'h']);
        if ($lastUsed !== null) {
            $m = client_id_last_used_path($id);
            ensure_dir_secure(dirname($m));
            touch($m, $lastUsed);
        }
    }

    #[Test]
    public function idle_browser_loses_every_token(): void
    {
        $id = $this->id();
        $this->seed($id, time() - (TOKEN_IDLE_DAYS + 1) * 86400);

        purge_idle_client_tokens();

        $this->assertFileDoesNotExist(client_token_path_raw('pb', $id));
        $this->assertFileDoesNotExist(client_token_path_raw('hubspot', $id));
        $this->assertFileDoesNotExist(client_id_last_used_path($id));
    }

    #[Test]
    public function recently_used_browser_is_untouched(): void
    {
        $id = $this->id();
        $this->seed($id, time() - (TOKEN_IDLE_DAYS - 1) * 86400);

        purge_idle_client_tokens();

        $this->assertFileExists(client_token_path_raw('pb', $id));
        $this->assertFileExists(client_token_path_raw('hubspot', $id));
    }

    #[Test]
    public function tokens_without_a_marker_start_the_clock_instead_of_being_purged(): void
    {
        $id = $this->id();
        $this->seed($id, null);
        $now = time();

        $stats = purge_idle_client_tokens($now);

        $this->assertGreaterThanOrEqual(1, $stats['clock_started']);
        $this->assertFileExists(client_token_path_raw('pb', $id));
        clearstatcache();
        $this->assertSame($now, filemtime(client_id_last_used_path($id)));

        // 31 days later with no use: now it goes.
        purge_idle_client_tokens($now + (TOKEN_IDLE_DAYS + 1) * 86400);
        $this->assertFileDoesNotExist(client_token_path_raw('pb', $id));
    }

    #[Test]
    public function dry_run_changes_nothing(): void
    {
        $idle = $this->id();
        $fresh = $this->id();
        $this->seed($idle, time() - (TOKEN_IDLE_DAYS + 5) * 86400);
        $this->seed($fresh, null);

        $stats = purge_idle_client_tokens(null, true);

        $this->assertGreaterThanOrEqual(1, $stats['purged']);
        $this->assertFileExists(client_token_path_raw('pb', $idle));
        $this->assertFileDoesNotExist(client_id_last_used_path($fresh));
    }

    #[Test]
    public function cli_access_does_not_count_as_use(): void
    {
        // PHPUnit runs under the CLI SAPI, like the keep-alive crons.
        $id = $this->id();
        $old = time() - (TOKEN_IDLE_DAYS + 1) * 86400;
        $this->seed($id, $old);

        load_pb_token($id);

        clearstatcache();
        $this->assertSame($old, filemtime(client_id_last_used_path($id)));
    }
}
