<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests for the client_id / rate-limit hardening (PR #296):
 *
 *   normalize_client_id($v)  — what get_client_id_or_fail() accepts
 *   rate_limit_ip_key($ip)   — per-IP key; IPv6 grouped by /64
 *   rate_limit_check($k, $n) — rolling one-minute window, denied requests
 *                              don't use up the budget
 *
 * rate_limit_check writes to server/public/cache (gitignored). Each test uses
 * a random key, so runs never collide with each other or real traffic.
 */
final class ClientIdAndRateLimitTest extends TestCase
{
    // ------------------------------------------------------------------------
    // normalize_client_id
    // ------------------------------------------------------------------------

    #[Test]
    public function real_client_ids_pass_unchanged(): void
    {
        $uuid = '3f2b8c1e-9d4a-4e6b-8a1f-0c2d3e4f5a6b';
        $this->assertSame($uuid, normalize_client_id($uuid));
        // background.js falls back to String(Date.now()) when randomUUID is missing.
        $this->assertSame('1796052636068', normalize_client_id('1796052636068'));
        $this->assertSame('1796052636068', normalize_client_id(1796052636068));
    }

    #[Test]
    public function stray_characters_are_stripped(): void
    {
        $this->assertSame('abc-123', normalize_client_id('abc/../-123'));
    }

    #[Test]
    public function unusable_values_are_rejected(): void
    {
        foreach ([null, '', '0', 0, false, '!!!', '../..', ['a'], ['client_id' => 'x']] as $v) {
            $this->assertNull(normalize_client_id($v), var_export($v, true));
        }
    }

    // ------------------------------------------------------------------------
    // rate_limit_ip_key
    // ------------------------------------------------------------------------

    #[Test]
    public function ipv4_is_keyed_by_the_full_address(): void
    {
        $this->assertSame('ip:203.0.113.7', rate_limit_ip_key('203.0.113.7'));
        $this->assertNotSame(rate_limit_ip_key('203.0.113.7'), rate_limit_ip_key('203.0.113.8'));
    }

    #[Test]
    public function ipv6_addresses_in_one_64_share_a_key(): void
    {
        $a = rate_limit_ip_key('2001:db8:1234:5678::1');
        $b = rate_limit_ip_key('2001:db8:1234:5678:ffff:ffff:ffff:ffff');
        $c = rate_limit_ip_key('2001:db8:1234:5679::1');
        $this->assertSame($a, $b);
        $this->assertNotSame($a, $c);
        $this->assertStringStartsWith('ip6:', $a);
    }

    #[Test]
    public function ipv4_mapped_ipv6_is_keyed_as_ipv4(): void
    {
        $this->assertSame('ip:203.0.113.7', rate_limit_ip_key('::ffff:203.0.113.7'));
        $this->assertNotSame(rate_limit_ip_key('::ffff:1.2.3.4'), rate_limit_ip_key('::ffff:203.0.113.7'));
    }

    #[Test]
    public function garbage_ip_gets_one_shared_bucket(): void
    {
        $this->assertSame('ip:unknown', rate_limit_ip_key(''));
        $this->assertSame('ip:unknown', rate_limit_ip_key('not-an-ip'));
    }

    // ------------------------------------------------------------------------
    // rate_limit_check
    // ------------------------------------------------------------------------

    #[Test]
    public function allows_up_to_the_limit_then_denies(): void
    {
        $key = 'test:' . bin2hex(random_bytes(8));
        for ($i = 1; $i <= 3; $i++) {
            $this->assertTrue(rate_limit_check($key, 3), "request $i");
        }
        $this->assertFalse(rate_limit_check($key, 3));
    }

    #[Test]
    public function denied_requests_do_not_use_up_the_budget(): void
    {
        $key = 'test:' . bin2hex(random_bytes(8));
        $this->assertTrue(rate_limit_check($key, 1));
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse(rate_limit_check($key, 1));
        }
        $file = __DIR__ . '/../server/public/cache/rl_' . hash('sha256', $key . ':' . basename($_SERVER['SCRIPT_FILENAME'] ?? 'global', '.php')) . '.txt';
        $this->assertFileExists($file);
        $this->assertCount(1, explode(',', trim((string)file_get_contents($file))), 'only the allowed request is recorded');
        @unlink($file);
    }
}
