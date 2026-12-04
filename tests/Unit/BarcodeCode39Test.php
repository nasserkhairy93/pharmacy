<?php

namespace Tests\Unit;

use App\Services\Barcode;
use App\Services\PharmacyException;
use PHPUnit\Framework\TestCase;

/** The Code 39 table and the SVG it turns into. */
class BarcodeCode39Test extends TestCase
{
    public function test_every_character_is_a_valid_code39_pattern(): void
    {
        $this->assertTrue(Barcode::patternsOk(), 'each pattern must be 9 elements with 3 wide');
    }

    public function test_a_full_code_draws_five_bars_per_character(): void
    {
        $svg = Barcode::code39('6221001234567', 2, 44);
        $this->assertStringContainsString('<svg', $svg);
        // 13 digits plus the start and stop stars, five bars each, plus the white background
        $this->assertSame(15 * 5 + 1, substr_count($svg, '<rect'));
    }

    public function test_a_short_or_odd_code_is_refused(): void
    {
        $this->expectException(PharmacyException::class);
        Barcode::sanitize('12');
    }

    public function test_letters_go_upper_case_and_spaces_go_away(): void
    {
        $this->assertSame('AB-12', Barcode::sanitize(' ab-12 '));
    }
}
