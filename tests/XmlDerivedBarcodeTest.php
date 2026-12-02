<?php
declare(strict_types=1);

use App\Services\Import\XmlProfileImportService;
use App\Services\Marketplace\TrendyolProductRules;
use PHPUnit\Framework\TestCase;

final class XmlDerivedBarcodeTest extends TestCase
{
    public function testStockCodeCharactersMarketplacesRefuseBecomeDashes(): void
    {
        $cases = ['8,2644,36' => '8-2644-36', 'Cml-2012/3' => 'Cml-2012-3', 'Esk-4157/2.5' => 'Esk-4157-2.5',
            ' AB  12 ' => 'AB-12', 'A+B&C' => 'A-B-C', 'ARK54363' => 'ARK54363', '/x/' => 'x', '' => ''];
        foreach ($cases as $sku => $expected) {
            $barcode = XmlProfileImportService::barcodeFromSku((string) $sku);
            $this->assertSame($expected, $barcode);
            $this->assertTrue(TrendyolProductRules::barcodeAccepted('TPT' . $barcode));
        }
    }
}
