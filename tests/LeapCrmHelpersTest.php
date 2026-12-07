<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests for the pure logic in the Leap CRM helpers (GH #292):
 *
 *   leapcrm_api_key_shape_ok($key)          — what we accept before calling Leap
 *   leapcrm_key_check_outcome($code, $json) — Leap's answer → saved or which error
 *
 * leapcrm_validate_key_or_fail() and leapcrm_api_get_json() make network calls
 * and are exercised end-to-end via manual testing against a live account.
 */
final class LeapCrmHelpersTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../server/public/api/crm/leapcrm/leapcrm_helpers.php';
    }

    // ------------------------------------------------------------------------
    // leapcrm_api_key_shape_ok
    // ------------------------------------------------------------------------

    #[Test]
    public function accepts_a_jwt_shaped_key(): void
    {
        $this->assertTrue(leapcrm_api_key_shape_ok('eyJ0eXAiOiJKV1QifQ.eyJzdWIiOiIxIn0.abc-DEF_123'));
    }

    #[Test]
    public function rejects_keys_that_could_break_the_header_or_are_not_tokens(): void
    {
        $this->assertFalse(leapcrm_api_key_shape_ok(''));
        $this->assertFalse(leapcrm_api_key_shape_ok("abc\r\nX-Injected: 1"));
        $this->assertFalse(leapcrm_api_key_shape_ok('abc def'));
        $this->assertFalse(leapcrm_api_key_shape_ok(str_repeat('a', 4097)));
    }

    // ------------------------------------------------------------------------
    // leapcrm_key_check_outcome
    // ------------------------------------------------------------------------

    #[Test]
    public function a_2xx_with_a_data_list_means_the_key_works(): void
    {
        // Shape captured from a live GET /workflow/stages?limit=1 (Dec 2026),
        // trimmed to the fields that matter.
        $json = ['data' => [['code' => '803231434', 'name' => 'Lead']], 'status' => 200];
        $this->assertNull(leapcrm_key_check_outcome(200, $json));
        $this->assertNull(leapcrm_key_check_outcome(200, ['data' => []]));
    }

    #[Test]
    public function a_2xx_we_do_not_recognize_is_not_saved_and_not_retryable(): void
    {
        $out = leapcrm_key_check_outcome(200, ['something' => 'else']);
        $this->assertSame('unexpected_response', $out['code']);
        $this->assertFalse($out['transient']);
        $this->assertSame('unexpected_response', leapcrm_key_check_outcome(200, null)['code']);
    }

    #[Test]
    public function a_401_is_a_rejected_key(): void
    {
        // Live 401 body for a bad key: {"message":"Unauthenticated."}
        $out = leapcrm_key_check_outcome(401, ['message' => 'Unauthenticated.']);
        $this->assertSame(401, $out['http']);
        $this->assertSame('unauthorized', $out['code']);
        $this->assertFalse($out['transient']);
    }

    #[Test]
    public function a_403_is_a_permission_problem_not_a_bad_key(): void
    {
        $out = leapcrm_key_check_outcome(403, null);
        $this->assertSame('forbidden', $out['code']);
        $this->assertStringContainsString('admin', $out['message']);
    }

    #[Test]
    public function rate_limits_and_outages_are_retryable(): void
    {
        $this->assertSame('rate_limited', leapcrm_key_check_outcome(429, null)['code']);
        foreach ([0, 500, 503] as $code) {
            $out = leapcrm_key_check_outcome($code, null);
            $this->assertSame('upstream_error', $out['code'], "http $code");
            $this->assertTrue($out['transient'], "http $code");
        }
    }
}
