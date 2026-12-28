<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Guards added in the 2026-12-28 security sweep:
 *  - softphone_runtime_allowed(): softphone.php appends the user's PAT to the
 *    runtime URL, so only PhoneBurner's own softphone may receive it.
 *  - session_token_well_formed(): webhooks reject tokens a launch never minted.
 *  - daily_stats_file_path(): call_done.php built this path from raw payload
 *    fields, allowing writes outside daily_stats/.
 */
final class WebhookAndSoftphoneGuardsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/daily_stats_test_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($this->dir);
    }

    #[Test]
    public function accepts_the_real_prod_and_dev_runtime_urls(): void
    {
        $this->assertTrue(softphone_runtime_allowed('https://www.phoneburner.com/softphone/c3687a4fcd17437b16d6c31571b9ef96fce2af61/'));
        $this->assertTrue(softphone_runtime_allowed('https://www.phoneburner.com/softphone/d642dcb35bc4474e0159561acedb234e3b041c58/'));
    }

    public static function rejectedRuntimes(): array
    {
        return [
            'other host'        => ['https://evil.example/softphone/abcdef12/'],
            'lookalike host'    => ['https://www.phoneburner.com.evil.example/softphone/abcdef12/'],
            'plain http'        => ['http://www.phoneburner.com/softphone/abcdef12/'],
            'userinfo'          => ['https://www.phoneburner.com@evil.example/softphone/abcdef12/'],
            'other path'        => ['https://www.phoneburner.com/redirect?to=https://evil.example'],
            'query string'      => ['https://www.phoneburner.com/softphone/abcdef12/?next=https://evil.example'],
            'fragment'          => ['https://www.phoneburner.com/softphone/abcdef12/#x'],
            'traversal in path' => ['https://www.phoneburner.com/softphone/abcdef12/../../x'],
            'javascript'        => ['javascript:alert(1)'],
            'empty'             => [''],
        ];
    }

    #[Test]
    #[DataProvider('rejectedRuntimes')]
    public function rejects_anything_else(string $runtime): void
    {
        $this->assertFalse(softphone_runtime_allowed($runtime));
    }

    #[Test]
    public function config_can_add_a_local_origin(): void
    {
        $url = 'http://localhost:8080/softphone/abcdef12/';
        $this->assertFalse(softphone_runtime_allowed($url));
        $this->assertTrue(softphone_runtime_allowed($url, ['http://localhost:8080/']));
    }

    #[Test]
    public function session_token_shape(): void
    {
        $this->assertTrue(session_token_well_formed(bin2hex(random_bytes(16))));
        $this->assertFalse(session_token_well_formed('x'));
        $this->assertFalse(session_token_well_formed('../' . bin2hex(random_bytes(15))));
        $this->assertFalse(session_token_well_formed(strtoupper(bin2hex(random_bytes(16)))));
        $this->assertFalse(session_token_well_formed(null));
    }

    #[Test]
    public function daily_stats_path_accepts_real_values(): void
    {
        $p = daily_stats_file_path($this->dir, '2026-12-28', '673245032');
        $this->assertSame(realpath($this->dir) . DIRECTORY_SEPARATOR . '2026-12-28_673245032.json', $p);
    }

    #[Test]
    public function daily_stats_path_rejects_traversal_and_junk(): void
    {
        $this->assertNull(daily_stats_file_path($this->dir, '../', 'foo'));
        $this->assertNull(daily_stats_file_path($this->dir, '../../../.', '1'));
        $this->assertNull(daily_stats_file_path($this->dir, '2026-12-28', '1/../../x'));
        $this->assertNull(daily_stats_file_path($this->dir, '2026-12-28', ''));
        $this->assertNull(daily_stats_file_path($this->dir, '2026-12-2x', '1'));
    }
}
