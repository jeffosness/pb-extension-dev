<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests for the pure logic in the Leap CRM helpers (GH #292):
 *
 *   leapcrm_company_id_from_users($json) — GET /company/users → company id
 *
 * leapcrm_validate_key_or_fail() and leapcrm_api_get_json() make network calls
 * and are exercised end-to-end via manual dev testing against a live account.
 */
final class LeapCrmHelpersTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../server/public/api/crm/leapcrm/leapcrm_helpers.php';
    }

    #[Test]
    public function company_id_comes_from_the_first_user_that_has_one(): void
    {
        // Shape captured from a live GET /company/users?limit=1 (Nov 2026),
        // scrubbed to the fields this function reads.
        $json = [
            'data' => [
                ['id' => 10, 'company_id' => 8700, 'group' => ['id' => 2, 'name' => 'admin']],
            ],
            'meta'   => ['pagination' => ['total' => 11]],
            'status' => 200,
        ];
        $this->assertSame(8700, leapcrm_company_id_from_users($json));
    }

    #[Test]
    public function skips_users_without_a_company_id(): void
    {
        $json = ['data' => [['id' => 1], ['id' => 2, 'company_id' => '42']]];
        $this->assertSame(42, leapcrm_company_id_from_users($json));
    }

    #[Test]
    public function zero_when_no_users_or_unexpected_shape(): void
    {
        $this->assertSame(0, leapcrm_company_id_from_users(['data' => []]));
        $this->assertSame(0, leapcrm_company_id_from_users(['error' => ['message' => 'Unauthenticated']]));
        $this->assertSame(0, leapcrm_company_id_from_users(null));
        $this->assertSame(0, leapcrm_company_id_from_users('not json'));
    }
}
