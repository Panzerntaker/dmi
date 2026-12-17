<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Registration;
use PHPUnit\Framework\TestCase;

class PhoneNormalizationTest extends TestCase
{
    public function test_variant_representations_normalize_to_same_local_number(): void
    {
        $expected = '081234567890';
        foreach ([
            '081234567890',
            '81234567890',
            '+62 812-3456-7890',
            '+62 (0) 81234567890',
            '6281234567890',
            '0062 812 3456 7890',
        ] as $input) {
            $this->assertSame($expected, Registration::normalizePhone($input), $input);
        }
    }

    public function test_landline_and_empty_input(): void
    {
        $this->assertSame('0215551234', Registration::normalizePhone('+62 21 555 1234'));
        $this->assertSame('', Registration::normalizePhone('---'));
    }
}
