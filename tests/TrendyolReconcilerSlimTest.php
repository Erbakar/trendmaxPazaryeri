<?php
declare(strict_types=1);

use App\Services\TrendyolListingReconciler;
use PHPUnit\Framework\TestCase;

/** 01.12.2026: tam katalog kayıtları bellekte tutulunca stok işi hosting bellek sınırında sonlandırılıyordu. */
final class TrendyolReconcilerSlimTest extends TestCase
{
    public function testKeepsOnlyWhatReconciliationAndStockObservationRead(): void
    {
        $slim = TrendyolListingReconciler::slim([
            'marketplace_sku' => 'ARK1', 'marketplace_product_id' => 'M1', 'barcode' => 'B1', 'price' => 86.0, 'stock' => 0,
            'name' => 'Kılıf', 'description' => str_repeat('x', 5000), 'images' => [['url' => 'u']], 'attributes' => [['name' => 'Renk']],
            'raw' => ['content' => ['title' => 'Kılıf', 'description' => str_repeat('x', 5000)],
                'variant' => ['barcode' => 'B1', 'onSale' => false, 'blacklisted' => true, 'blacklistReason' => 'Engelli', 'price' => ['salePrice' => 86]]],
        ]);
        self::assertSame(['marketplace_sku', 'marketplace_product_id', 'barcode', 'price', 'raw', 'stock'], array_keys($slim));
        self::assertSame(['onSale' => false, 'blacklisted' => true, 'blacklistReason' => 'Engelli'], $slim['raw']['variant']);
        self::assertSame(0, $slim['stock'], 'Sıfır stok korunur; "stok bilinmiyor" ile karışmaz');
        self::assertLessThan(400, strlen(serialize($slim)));
    }

    public function testMissingStockStaysMissingAndFlatRecordsKeepTheirFlags(): void
    {
        // Onaysız uç nokta düz kayıt döner: bayraklar ham kaydın kökündedir.
        $slim = TrendyolListingReconciler::slim(['barcode' => 'B2', 'price' => 10.0, 'raw' => ['barcode' => 'B2', 'onSale' => true, 'title' => 'x']]);
        self::assertArrayNotHasKey('stock', $slim, 'Stok alanı yoksa uydurulmaz');
        self::assertSame(['onSale' => true], $slim['raw']['variant']);
    }
}
