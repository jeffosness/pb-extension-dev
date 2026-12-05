<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * pb_mask_shape() feeds the dev-only pb_payload_capture log (utils.php). It must
 * keep the SHAPE of a PhoneBurner payload (keys, nesting, types, lengths) and
 * drop every value, so no PII reaches api.log.
 */
final class PbMaskShapeTest extends TestCase
{
    #[Test]
    public function keeps_keys_and_shape_but_no_values(): void
    {
        $out = pb_mask_shape([
            'status'     => 'Not Interested',
            'call_id'    => 3140523459,
            'connected'  => '1',
            'call_notes' => ['(646) 362-7327 -- They are Not Yet Interested.', 'disposition notes', 'third'],
            'contact'    => ['first_name' => 'Jean', 'email' => 'jeangirl@phoneburner.biz', 'external_id' => ''],
            'flag'       => true,
            'nothing'    => null,
        ]);
        $this->assertSame('Xxx Xxxxxxxxxx', $out['status']);
        $this->assertSame(9999999999, $out['call_id']);
        $this->assertSame('9', $out['connected']);
        $this->assertCount(2, $out['call_notes'], 'lists cut to 2 items');
        $this->assertSame('xxxxxxxxxxx xxxxx', $out['call_notes'][1], 'length + spacing survive');
        $this->assertSame('', $out['contact']['external_id'], 'blank vs null matters');
        $this->assertTrue($out['flag']);
        $this->assertNull($out['nothing']);

        $json = json_encode($out);
        foreach (['Jean', 'jeangirl', 'phoneburner', '646', 'Interested'] as $pii) {
            $this->assertStringNotContainsString($pii, $json);
        }
    }

    #[Test]
    public function masks_every_script_not_just_latin(): void
    {
        // Codex found uncased scripts survived a Lu/Ll-only mask.
        $json = json_encode(pb_mask_shape(['n' => ['王小明', 'محمد', 'שלום', 'José Müller', '٣٤٥']]), JSON_UNESCAPED_UNICODE);
        foreach (['王', '明', 'محمد', 'שלום', 'José', 'Müller', '٣'] as $pii) {
            $this->assertStringNotContainsString($pii, $json);
        }
    }

    #[Test]
    public function long_strings_are_cut(): void
    {
        $this->assertSame(str_repeat('x', 60) . '…', pb_mask_shape(str_repeat('a', 200)));
    }
}
