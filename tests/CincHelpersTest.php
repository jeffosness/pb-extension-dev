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
        unset($GLOBALS['cinc_test_credentials'], $GLOBALS['cinc_token_post'], $GLOBALS['cinc_http']);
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

    /** Make CINC's API answer by path: ['site/agents/MM1' => [200, [...]], ...]. */
    private function cincApi(array $byPath): void
    {
        $GLOBALS['cinc_http'] = function (string $method, string $path) use ($byPath) {
            [$code, $json] = $byPath[$path] ?? [404, null];
            return [$code, $json, json_encode($json), ['http_code' => $code]];
        };
    }

    private const ME = ['username' => 'b@brokerage.example', 'id' => 'MM1234567', 'roles' => ['broker']];

    private function agentRec(?string $url): array
    {
        return ['agent' => ['id' => 'MM1234567', 'info' => ['url' => $url, 'contact' => ['email' => 'b@brokerage.example']]]];
    }

    private function leadsPage(?string $url): array
    {
        return ['paging' => ['count' => 1], 'leads' => [['id' => 'MMLEAD1', 'info' => ['url' => $url]]]];
    }

    #[Test]
    public function only_cinc_dashboard_links_count_as_the_site_address(): void
    {
        $this->assertSame('brokerage.example', cinc_dashboard_link_host('www.brokerage.example/dashboard/spa#settings/profile/profile/MM1'));
        $this->assertSame('brokerage.example', cinc_dashboard_link_host('https://brokerage.example/dashboard/spa#leads/details/MM2'));
        // A lead's own website, a profile link, a bare host: never the site.
        $this->assertNull(cinc_dashboard_link_host('https://victim.example/'));
        $this->assertNull(cinc_dashboard_link_host('victim.example'));
        $this->assertNull(cinc_dashboard_link_host('victim.example/listings/dashboard/x'));
        $this->assertNull(cinc_dashboard_link_host(null));
    }

    #[Test]
    public function discovers_the_site_from_the_agent_record_and_a_lead(): void
    {
        // Agent record and lead agree.
        $this->cincApi([
            'site/agents/MM1234567' => [200, $this->agentRec('www.brokerage.example/dashboard/spa#settings/profile/profile/MM1234567')],
            'site/leads?limit=1'    => [200, $this->leadsPage('brokerage.example/dashboard/spa#leads/details/MMLEAD1')],
        ]);
        [$host, $source, , $rec] = cinc_discover_site_host('T', self::ME, 'bare');
        $this->assertSame(['brokerage.example', 'agent'], [$host, $source]);
        $this->assertSame('b@brokerage.example', cinc_agent_email($rec));

        // Agent record missing: the lead answers.
        $this->cincApi(['site/leads?limit=1' => [200, $this->leadsPage('brokerage.example/dashboard/spa#leads/details/MMLEAD1')]]);
        [$host, $source] = cinc_discover_site_host('T', self::ME, 'bare');
        $this->assertSame(['brokerage.example', 'lead'], [$host, $source]);
    }

    #[Test]
    public function discovery_fails_closed_on_disagreement_or_nothing_usable(): void
    {
        // The two CINC sources name different sites: refuse rather than guess.
        $this->cincApi([
            'site/agents/MM1234567' => [200, $this->agentRec('brokerage.example/dashboard/spa#settings/x')],
            'site/leads?limit=1'    => [200, $this->leadsPage('other.example/dashboard/spa#leads/details/MMLEAD1')],
        ]);
        [$host, $source, $diag] = cinc_discover_site_host('T', self::ME, 'bare');
        $this->assertSame([null, 'conflict'], [$host, $source]);
        $this->assertTrue($diag['disagree']);

        // Non-dashboard URLs only, and no leads: no site.
        $this->cincApi([
            'site/agents/MM1234567' => [200, $this->agentRec('https://my-personal-site.example/')],
            'site/leads?limit=1'    => [200, ['paging' => ['count' => 0], 'leads' => []]],
        ]);
        [$host, $source, $diag] = cinc_discover_site_host('T', self::ME, 'bare');
        $this->assertSame([null, 'none'], [$host, $source]);
        $this->assertSame(0, $diag['leads_count']);

        // A non-string id never reaches the agents endpoint.
        $this->cincApi([]);
        [, , $diag] = cinc_discover_site_host('T', ['id' => 12345], 'bare');
        $this->assertFalse($diag['agent_id_ok']);
        $this->assertArrayNotHasKey('agent_status', $diag);
    }

    /** Made-up lead in the captured shape (docs/crm-payloads/cinc); 555 numbers only. */
    private const LEAD_ID = 'MM00000000000000000000000000000001';

    private function lead(array $over = []): array
    {
        return array_replace_recursive([
            'id' => self::LEAD_ID,
            'info' => [
                'status' => 'unworked',
                'contact' => [
                    'first_name' => 'Pat', 'last_name' => 'Example', 'email' => 'pat@example.com',
                    'phone_numbers' => ['cell_phone' => '2025550101'],
                    'mailing_address' => ['street' => '1 Main St', 'city' => 'Austin', 'state' => 'TX', 'postal_or_zip' => '78701'],
                ],
            ],
            'labels' => [],
        ], $over);
    }

    #[Test]
    public function lead_ids_must_have_the_cinc_shape(): void
    {
        $this->assertTrue(cinc_is_lead_id(self::LEAD_ID));
        $this->assertTrue(cinc_is_lead_id('mm8ff6b4ba87c244c18955c46aa9ec8566'));
        foreach (['labels', 'MM123', '../site/agents', self::LEAD_ID . 'X', 'ZZ0000000000000000000000000000000G', null, 123] as $bad) {
            $this->assertFalse(cinc_is_lead_id($bad), var_export($bad, true));
        }
    }

    #[Test]
    public function normalizes_a_lead_for_the_dial_session(): void
    {
        $l = $this->lead(['info' => ['contact' => ['phone_numbers' => ['home_phone' => '(512) 555-0100', 'work_phone' => '1-202-555-0101']]]]);
        $ok = cinc_normalize_lead($l)['ok'];
        $this->assertSame(self::LEAD_ID, $ok['id']);
        $this->assertSame(['Pat', 'Example', 'pat@example.com'], [$ok['first_name'], $ok['last_name'], $ok['email']]);
        // Cell first; home next as an OBJECT (PB drops bare strings); work is
        // the same number as cell in another format, so it's listed once.
        $this->assertSame('2025550101', $ok['phone']);
        $this->assertSame([['number' => '(512) 555-0100', 'phone_type' => '1', 'phone_label' => 'Home']], $ok['additional']);
        $this->assertSame(['address1' => '1 Main St', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78701'], $ok['address']);
        $this->assertNull($ok['automation_allowed']);
        // Wrapped in "lead" (single-lead response) normalizes the same.
        $this->assertSame($ok, cinc_normalize_lead(cinc_lead_from_response(['lead' => $l]))['ok']);
        // CINC's automation flag is reported, not acted on.
        $this->assertFalse(cinc_normalize_lead($this->lead(['regulations' => ['allows_phone_automation' => false]]))['ok']['automation_allowed']);
    }

    #[Test]
    public function do_not_call_labels_are_recognized(): void
    {
        foreach (['DO NOT CALL', 'Minor - Do not call', 'do_not_call', 'Do.Not.Call', "Don't Call", 'DNC', 'DNC list', 'DNC_list', 'No Calls', 'No-call', 'Do Not Contact', 'Do Not Phone', "Don\u{2019}t Call", "Do\u{00A0}Not\u{00A0}Call"] as $name) {
            $this->assertTrue(cinc_label_means_dnc($name), $name);
            $this->assertSame(['skip' => 'dnc'], cinc_normalize_lead($this->lead(['labels' => [['id' => 'L1', 'name' => $name]]])), $name);
        }
        foreach (['Call back Friday', 'Bad phone number disconnected', 'X: Has a Realtor', 'Phone number is disconnected.', 'Nocturnal', 'Seconds', 'No call back yet'] as $name) {
            $this->assertFalse(cinc_label_means_dnc($name), $name);
        }
    }

    #[Test]
    public function the_do_not_call_check_fails_closed(): void
    {
        // CINC leaves `labels` out when a lead has none (captured): dialable.
        $noLabels = $this->lead();
        unset($noLabels['labels']);
        $this->assertArrayHasKey('ok', cinc_normalize_lead($noLabels));
        // Present but not a list, or in a shape we don't know: never dialed.
        $this->assertSame(['skip' => 'dnc_unknown'], cinc_normalize_lead($this->lead(['labels' => 'DO NOT CALL'])));
        $this->assertSame(['skip' => 'dnc_unknown'], cinc_normalize_lead($this->lead(['labels' => [['id' => 'L1', 'title' => 'DO NOT CALL']]])));
        // Plain string labels are understood.
        $this->assertSame(['skip' => 'dnc'], cinc_normalize_lead($this->lead(['labels' => ['DO NOT CALL']])));
        $this->assertArrayHasKey('ok', cinc_normalize_lead($this->lead(['labels' => ['Hot lead']])));
    }

    #[Test]
    public function skips_leads_that_cannot_be_dialed(): void
    {
        $this->assertSame(['skip' => 'trash'], cinc_normalize_lead($this->lead(['info' => ['status' => 'trash']])));
        $this->assertSame(['skip' => 'no_phone'], cinc_normalize_lead($this->lead(['info' => ['contact' => ['phone_numbers' => ['cell_phone' => '']]]])));
        $this->assertSame(['skip' => 'bad_lead'], cinc_normalize_lead(['id' => '../x']));
        $this->assertSame(['skip' => 'bad_lead'], cinc_normalize_lead(null));
    }

    #[Test]
    public function the_login_email_comes_from_username_as_site_me_returns_it(): void
    {
        // GET site/me as captured on the sandbox (2026-12-22): no info block.
        $me = ['agent' => ['username' => 'Broker@Brokerage.example', 'id' => 'MM00000000000000000000000000000002', 'roles' => ['broker', 'agent']]];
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

    #[Test]
    public function launch_email_must_be_on_the_sites_domain(): void
    {
        $this->assertTrue(cinc_email_on_site('agent@rockonerealty.example', 'rockonerealty.example'));
        $this->assertTrue(cinc_email_on_site('Agent@RockOneRealty.example', 'www.rockonerealty.example'));
        $this->assertTrue(cinc_email_on_site('agent@brokerage.example', 'homes.brokerage.example'));
        $this->assertFalse(cinc_email_on_site('agent@gmail.com', 'rockonerealty.example'), 'free mail never counts');
        $this->assertFalse(cinc_email_on_site('agent@otherbrokerage.example', 'rockonerealty.example'));
        $this->assertFalse(cinc_email_on_site('agent@realty.example', 'rockonerealty.example'), 'suffix without a dot boundary');
        $this->assertFalse(cinc_email_on_site('agent@evil.rockonerealty.example.attacker.example', 'rockonerealty.example'));
        $this->assertFalse(cinc_email_on_site('', 'rockonerealty.example'));
        $this->assertFalse(cinc_email_on_site('no-at-sign', 'rockonerealty.example'));
    }
}
