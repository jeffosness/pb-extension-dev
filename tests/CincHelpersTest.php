<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/../server/public/api/crm/cinc/cinc_helpers.php';

/**
 * CINC site connections (GH #307). Locks in:
 *   - a site is identified by its canonical host, so "www.x.com" from the page
 *     and "x.com/dashboard/spa#..." from CINC's site/me are the same site
 *   - junk never becomes a host (or a token file name)
 *   - token responses: refresh_token only kept when CINC sent one, so a
 *     non-rotating refresh keeps the stored token (array_merge in the getter)
 *   - the getter never refreshes a disconnected or rejected site, and returns
 *     a fresh access token without calling CINC
 */
final class CincHelpersTest extends TestCase
{
    private array $siteKeys = [];

    protected function tearDown(): void
    {
        foreach ($this->siteKeys as $k) {
            clear_cinc_site_tokens($k);
            @unlink(cinc_site_token_path($k) . '.lock');
        }
    }

    private function site(string $host, array $tokens): string
    {
        $k = cinc_site_key($host);
        $this->siteKeys[] = $k;
        save_cinc_site_tokens($k, $tokens);
        return $k;
    }

    #[Test]
    public function normalizes_hosts_from_the_page_and_from_cinc(): void
    {
        $this->assertSame('rockonerealty.example', cinc_normalize_host('www.RockOneRealty.example'));
        $this->assertSame('rockonerealty.example', cinc_normalize_host('rockonerealty.example/dashboard/spa#settings/profile/profile/AGENT0'));
        $this->assertSame('rockonerealty.example', cinc_normalize_host('https://www.rockonerealty.example:443/dashboard/spa'));
        $this->assertSame('phoneburner.cincsandbox.com', cinc_normalize_host('phoneburner.cincsandbox.com.'));
        $this->assertSame(
            cinc_site_key((string)cinc_normalize_host('www.brokerage.example')),
            cinc_site_key((string)cinc_normalize_host('brokerage.example/dashboard/spa'))
        );
    }

    #[Test]
    public function rejects_anything_that_is_not_a_hostname(): void
    {
        foreach ([null, '', 'localhost', '../../etc/passwd', 'a b.com', 'x.com\\..\\y', '-bad.com', str_repeat('a', 250) . '.com', 123, ['x.com']] as $bad) {
            $this->assertNull(cinc_normalize_host($bad), var_export($bad, true));
        }
    }

    #[Test]
    public function token_path_only_accepts_a_site_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        cinc_site_token_path('../client');
    }

    #[Test]
    public function parses_token_responses(): void
    {
        $now = 1_000_000;
        $t = cinc_tokens_from_response([
            'access_token' => 'A', 'token_type' => 'bearer', 'expires_in' => 900,
            'refresh_token' => 'R', 'scope' => 'api:read api:update',
        ], $now);
        $this->assertSame(['access_token' => 'A', 'expires_at' => $now + 840, 'refreshed_at' => $now,
            'refresh_token' => 'R', 'scope' => 'api:read api:update'], $t);

        // A refresh that doesn't rotate: no refresh_token key, so merging keeps the old one.
        $r = cinc_tokens_from_response(['access_token' => 'B', 'expires_in' => 900], $now);
        $this->assertArrayNotHasKey('refresh_token', $r);
        $this->assertSame('R', array_merge(['refresh_token' => 'R'], $r)['refresh_token']);

        $this->assertNull(cinc_tokens_from_response(['error' => 'invalid_grant'], $now));
        $this->assertNull(cinc_tokens_from_response(null, $now));
    }

    #[Test]
    public function reads_the_site_and_roles_from_site_me(): void
    {
        $agent = ['id' => 'MM8047', 'roles' => ['Broker', 'agent'],
            'info' => ['url' => 'www.brokerage.example/dashboard/spa#settings/profile/profile/MM8047']];
        $this->assertSame($agent, cinc_me_agent(['agent' => $agent]));
        $this->assertSame($agent, cinc_me_agent($agent));
        $this->assertNull(cinc_me_agent(['paging' => []]));
        $this->assertSame('brokerage.example', cinc_site_host_from_agent($agent));
        $this->assertNull(cinc_site_host_from_agent(['id' => 'x']));
        $this->assertSame(['broker', 'agent'], cinc_agent_roles($agent));
        $this->assertSame(['owner'], cinc_agent_roles(['roles' => ['owner' => true, 'agent' => false]]));
        $this->assertSame(['broker'], cinc_agent_roles(['roles' => 'Broker']));
        $this->assertSame([], cinc_agent_roles(null));
    }

    #[Test]
    public function stores_one_connection_per_site(): void
    {
        $k = $this->site('one.cinc-test.example', ['refresh_token' => 'R1', 'site_host' => 'one.cinc-test.example']);
        $this->assertSame('R1', load_cinc_site_tokens($k)['refresh_token']);
        $this->assertNull(load_cinc_site_tokens(cinc_site_key('two.cinc-test.example')));
        if (DIRECTORY_SEPARATOR === '/') { // POSIX permissions only mean something on Linux/macOS
            $this->assertSame(0600, fileperms(cinc_site_token_path($k)) & 0777);
        }
        clear_cinc_site_tokens($k);
        $this->assertNull(load_cinc_site_tokens($k));
    }

    #[Test]
    public function getter_returns_a_fresh_token_without_refreshing(): void
    {
        $k = $this->site('fresh.cinc-test.example', [
            'access_token' => 'LIVE', 'refresh_token' => 'R', 'expires_at' => time() + 600, 'refreshed_at' => time(),
        ]);
        $reason = null;
        $this->assertSame('LIVE', cinc_get_access_token($k, $reason));
        $this->assertNull($reason);
    }

    #[Test]
    public function getter_never_refreshes_a_missing_or_rejected_site(): void
    {
        $reason = null;
        $this->assertNull(cinc_get_access_token(cinc_site_key('nobody.cinc-test.example'), $reason));
        $this->assertSame('not_connected', $reason);

        $k = $this->site('rejected.cinc-test.example', [
            'access_token' => 'OLD', 'refresh_token' => 'R', 'expires_at' => 0, 'needs_reconnect' => true,
        ]);
        $reason = null;
        $this->assertNull(cinc_get_access_token($k, $reason, true));
        $this->assertSame('needs_reconnect', $reason);
    }
}
