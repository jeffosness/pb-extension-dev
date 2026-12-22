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

    /** Calls the fake token endpoint received, for assertions. */
    private array $posts = [];

    protected function setUp(): void
    {
        $GLOBALS['cinc_test_credentials'] = ['test-client', 'test-secret'];
        $this->posts = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['cinc_test_credentials'], $GLOBALS['cinc_token_post']);
        foreach ($this->siteKeys as $k) {
            clear_cinc_site_tokens($k);
            @unlink(cinc_site_token_path($k) . '.lock');
        }
    }

    /** Make CINC's token endpoint answer $status / $body for every call. */
    private function tokenEndpoint(int $status, ?array $body): void
    {
        $GLOBALS['cinc_token_post'] = function (array $fields) use ($status, $body) {
            $this->posts[] = $fields;
            return [['http_code' => $status, 'raw_body' => json_encode($body)], $body];
        };
    }

    /** A connected site whose access token is due for refresh. */
    private function dueSite(string $host, array $extra = []): string
    {
        return $this->site($host, $extra + [
            'access_token' => 'OLD', 'refresh_token' => 'R1', 'scope' => 'api:read',
            'expires_at' => time() - 1, 'access_expires_at' => time() - 1, 'refreshed_at' => time() - 900,
            'site_host' => $host, 'connected_by' => ['member_user_id' => '42'],
        ]);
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
        $this->assertSame(['access_token' => 'A', 'expires_at' => $now + 840, 'access_expires_at' => $now + 900, 'refreshed_at' => $now,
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
    public function the_login_email_comes_from_username_as_site_me_returns_it(): void
    {
        // GET site/me as captured on the sandbox (2026-12-22): no info block.
        $me = ['agent' => ['username' => 'Broker@Brokerage.example', 'id' => 'MM8047C09C4A644AC4A065877A52E1FB85', 'roles' => ['broker', 'agent']]];
        $agent = cinc_me_agent($me);
        $this->assertSame('broker@brokerage.example', cinc_agent_email($agent));
        $this->assertNull(cinc_site_host_from_agent($agent), 'site/me carries no URL; the host comes from the agent record or a lead');
        // The fuller agent record: username may not be an email, contact email is.
        $this->assertSame('b@brokerage.example', cinc_agent_email(['username' => 'bob', 'info' => ['contact' => ['email' => 'b@brokerage.example']]]));
        $this->assertNull(cinc_agent_email(['username' => 'bob']));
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
        $this->tokenEndpoint(200, ['access_token' => 'NEW', 'expires_in' => 900]);
        $reason = null;
        $this->assertNull(cinc_get_access_token($k, $reason, true));
        $this->assertSame('needs_reconnect', $reason);
        $this->assertSame([], $this->posts, 'a rejected site is never refreshed by a live request');
    }

    #[Test]
    public function refresh_stores_a_rotated_refresh_token_and_keeps_the_site_fields(): void
    {
        $k = $this->dueSite('rotate.cinc-test.example');
        $this->tokenEndpoint(200, ['access_token' => 'NEW', 'refresh_token' => 'R2', 'expires_in' => 900]);
        $reason = null;
        $this->assertSame('NEW', cinc_get_access_token($k, $reason));
        $t = load_cinc_site_tokens($k);
        $this->assertSame('R2', $t['refresh_token']);
        $this->assertSame('rotate.cinc-test.example', $t['site_host']);
        $this->assertSame('42', $t['connected_by']['member_user_id']);
        $this->assertSame('refresh_token', $this->posts[0]['grant_type']);
        $this->assertSame('R1', $this->posts[0]['refresh_token']);
        $this->assertSame('api:read', $this->posts[0]['scope']);
    }

    #[Test]
    public function refresh_without_rotation_keeps_the_stored_refresh_token(): void
    {
        $k = $this->dueSite('norotate.cinc-test.example');
        $this->tokenEndpoint(200, ['access_token' => 'NEW', 'expires_in' => 900]);
        $this->assertSame('NEW', cinc_get_access_token($k));
        $this->assertSame('R1', load_cinc_site_tokens($k)['refresh_token']);
    }

    #[Test]
    public function invalid_grant_marks_the_site_for_reconnect(): void
    {
        $k = $this->dueSite('grant.cinc-test.example');
        $this->tokenEndpoint(400, ['error' => 'invalid_grant']);
        $reason = null;
        $this->assertNull(cinc_get_access_token($k, $reason));
        $this->assertSame('refresh_rejected', $reason);
        $this->assertTrue(load_cinc_site_tokens($k)['needs_reconnect']);
    }

    #[Test]
    public function bad_client_credentials_never_mark_a_site(): void
    {
        // invalid_client is OUR config, not the site's token: one typo in
        // config.php must not make every brokerage reconnect.
        $k = $this->dueSite('client.cinc-test.example');
        $this->tokenEndpoint(401, ['error' => 'invalid_client']);
        $reason = null;
        $this->assertNull(cinc_get_access_token($k, $reason));
        $this->assertSame('misconfigured', $reason);
        $this->assertEmpty(load_cinc_site_tokens($k)['needs_reconnect'] ?? false);
    }

    #[Test]
    public function a_transient_failure_backs_off_instead_of_hammering_cinc(): void
    {
        $k = $this->dueSite('outage.cinc-test.example');
        $this->tokenEndpoint(503, null);
        $reason = null;
        $this->assertNull(cinc_get_access_token($k, $reason));
        $this->assertSame('refresh_failed', $reason);
        $t = load_cinc_site_tokens($k);
        $this->assertEmpty($t['needs_reconnect'] ?? false);
        $this->assertSame(503, $t['last_refresh_error']['status']);

        // The next request inside the backoff window doesn't call CINC again.
        $reason = null;
        $this->assertNull(cinc_get_access_token($k, $reason));
        $this->assertSame('refresh_failed', $reason);
        $this->assertCount(1, $this->posts);
    }

    #[Test]
    public function a_failed_refresh_keeps_serving_a_still_valid_access_token(): void
    {
        // Due for refresh (expires_at passed) but not actually expired yet.
        $k = $this->dueSite('stillvalid.cinc-test.example', ['access_expires_at' => time() + 50]);
        $this->tokenEndpoint(503, null);
        $reason = null;
        $this->assertSame('OLD', cinc_get_access_token($k, $reason));
        $this->assertNull($reason);
    }

    #[Test]
    public function the_cron_retry_heals_a_site_marked_by_mistake(): void
    {
        $k = $this->dueSite('heal.cinc-test.example', ['needs_reconnect' => true]);
        $this->tokenEndpoint(200, ['access_token' => 'NEW', 'expires_in' => 900]);
        $reason = null;
        $this->assertSame('NEW', cinc_get_access_token($k, $reason, true, true));
        $this->assertFalse(load_cinc_site_tokens($k)['needs_reconnect']);
    }

    #[Test]
    public function connect_requires_the_same_email_or_the_same_company_domain(): void
    {
        $site = 'brokerage.example';
        // Same address (any case), whatever the site.
        $this->assertTrue(cinc_emails_same_owner('Jeff@PhoneBurner.com', 'jeff@phoneburner.com', 'phoneburner.cincsandbox.com'));
        $this->assertTrue(cinc_emails_same_owner('broker@gmail.com', 'broker@gmail.com', $site));
        // A brokerage's shared PhoneBurner login and its broker, on the site's own domain.
        $this->assertTrue(cinc_emails_same_owner('help@brokerage.example', 'tj@brokerage.example', $site));
        $this->assertTrue(cinc_emails_same_owner('help@brokerage.example', 'tj@brokerage.example', 'homes.brokerage.example'));
        // A shared domain that ISN'T the site's: strangers, wherever the provider
        // is (no list of free providers has to be complete).
        $this->assertFalse(cinc_emails_same_owner('someone@yahoo.co.uk', 'broker@yahoo.co.uk', $site));
        $this->assertFalse(cinc_emails_same_owner('a@other.example', 'b@other.example', $site));
        // Free providers never count, even if a site lived on one.
        $this->assertFalse(cinc_emails_same_owner('someone@gmail.com', 'broker@gmail.com', 'gmail.com'));
        // Different domains, look-alikes, junk.
        $this->assertFalse(cinc_emails_same_owner('a@brokerage.example', 'b@other.example', $site));
        $this->assertFalse(cinc_emails_same_owner('a@evil.brokerage.example', 'b@brokerage.example', $site));
        $this->assertFalse(cinc_emails_same_owner('a@notbrokerage.example', 'b@notbrokerage.example', $site));
        $this->assertFalse(cinc_emails_same_owner('', 'b@brokerage.example', $site));
        $this->assertFalse(cinc_emails_same_owner('a@example', 'b@example', $site));
    }

    #[Test]
    public function the_site_lock_is_reentrant(): void
    {
        $k = cinc_site_key('lock.cinc-test.example');
        $this->siteKeys[] = $k;
        $inner = cinc_with_site_lock($k, fn () => cinc_with_site_lock($k, fn () => 'inner ran'), 1);
        $this->assertSame('inner ran', $inner);
    }
}
