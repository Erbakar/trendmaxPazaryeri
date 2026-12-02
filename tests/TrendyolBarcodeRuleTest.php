<?php
declare(strict_types=1);

use App\Services\Marketplace\TrendyolProductRules;
use PHPUnit\Framework\TestCase;

final class TrendyolBarcodeRuleTest extends TestCase
{
    public function testBarcodeWithCharactersTrendyolRejectsIsStoppedBeforeTheBatch(): void
    {
        foreach (['TPT8,2644,36', 'TPTCml-2012/3', 'AB 12', 'A+B', 'A&B', 'A;B', 'A*B', 'A%B'] as $barcode) {
            $errors = TrendyolProductRules::errors(['barcode' => $barcode], []);
            $this->assertCount(1, $errors, $barcode);
            $this->assertStringContainsString($barcode, $errors[0]);
        }
    }

    public function testOrdinaryBarcodesPass(): void
    {
        foreach (['8690000000012', 'TPTARB068683140920272', 'Esk-4157.5_A', ' 8690000000012 ', '', 'ÇĞ-12'] as $barcode) {
            $this->assertSame([], TrendyolProductRules::errors(['barcode' => $barcode], []), $barcode);
        }
    }
}
