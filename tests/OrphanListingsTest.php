<?php
declare(strict_types=1);

use App\Core\{Container,Database,TenantContext};
use App\Models\{Marketplace,MarketplaceProduct,Product,XmlProfile};
use App\Services\CryptoService;
use App\Services\Marketplace\{AbstractMarketplace,TrendyolService};
use App\Services\OrphanListings;
use App\Services\Sync\StockSyncService;
use PHPUnit\Framework\TestCase;

/**
 * 16.12.2026: Hepsiburada'da panelde olmayan ARK26731 ilanına sipariş geldi. Ürün panelden
 * silinince ilan son stokla açık kalıyordu. Silinen ürünün ilanı kaydedilir ve 0'lanır.
 * Yerel veritabanı (geri alınan işlem) ve Trendyol fixture'ı; dış API yok.
 */
final class OrphanListingsTest extends TestCase
{
    /** Canlıda migration elle uygulanmadı: tablo ilk stok turunda (işlem dışında) kendiliğinden kurulur. */
    public function testMissingTableIsCreatedOutsideTransactionsOnly(): void
    {
        if (getenv('TRENDMAX_LOCAL_INTEGRATION') !== '1') $this->markTestSkipped('Local DB only.');
        foreach (file(BASE_PATH . '/.env', FILE_IGNORE_NEW_LINES) as $l) {
            if (str_contains($l, '=') && !str_starts_with(trim($l), '#')) { [$k, $v] = explode('=', $l, 2); $_ENV[trim($k)] = trim($v, " \t\"'"); }
        }
        if (($_ENV['DB_NAME'] ?? '') !== 'trendmax_local' || ($_ENV['DB_HOST'] ?? '') !== '127.0.0.1') throw new RuntimeException('Only local test DB.');
        $c = new Container([]); $db = $c->get(Database::class); $tenant = $c->get(TenantContext::class);
        $exists = static fn(): bool => (bool)$db->fetchOne("SHOW TABLES LIKE 'marketplace_orphan_listings'");
        $db->query('DROP TABLE IF EXISTS marketplace_orphan_listings');
        try {
            $db->query('INSERT INTO stores(name,slug) VALUES(?,?)', ['Table bootstrap', 'orphan-boot-' . bin2hex(random_bytes(6))]);
            $sid = (int)$db->lastInsertId(); $tenant->setStoreId($sid);
            $pid = $c->get(Product::class)->create(['sku' => 'BOOT', 'barcode' => 'BOOT', 'name' => 'Boot', 'stock_qty' => 1]);
            $c->get(MarketplaceProduct::class)->create(['product_id' => $pid, 'marketplace_id' => 2, 'is_listed' => 1, 'marketplace_sku' => 'BOOT']);

            // İşlem içinde silme: tablo kurulmaz (implicit commit olmaz), silme yine de yapılır.
            $db->beginTransaction();
            self::assertTrue($c->get(Product::class)->delete($pid));
            self::assertTrue($db->getConnection()->inTransaction());
            $db->rollBack();
            self::assertFalse($exists());

            // Stok işinin okuması işlem dışında: tabloyu kurar, boş liste döner.
            self::assertSame([], $c->get(OrphanListings::class)->pending(2, 'hepsiburada'));
            self::assertTrue($exists());

            // Silme de işlem dışında tablo yoksa kurup kaydeder.
            $db->query('DROP TABLE marketplace_orphan_listings');
            self::assertTrue($c->get(Product::class)->delete($pid));
            self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) n FROM marketplace_orphan_listings WHERE store_id=?', [$sid])['n']);
            $db->query('DELETE FROM marketplace_orphan_listings WHERE store_id=?', [$sid]);
            $db->query('DELETE FROM stores WHERE id=?', [$sid]);
        } finally {
            $tenant->clear();
            OrphanListings::ensureTable($db);
        }
    }

    public function testDeletedProductListingsAreZeroedOnceAndNeverWhenARelistedProductOwnsThem(): void
    {
        if (getenv('TRENDMAX_LOCAL_INTEGRATION') !== '1') $this->markTestSkipped('Local DB and loopback fixture only.');
        foreach (file(BASE_PATH . '/.env', FILE_IGNORE_NEW_LINES) as $l) {
            if (str_contains($l, '=') && !str_starts_with(trim($l), '#')) { [$k, $v] = explode('=', $l, 2); $_ENV[trim($k)] = trim($v, " \t\"'"); }
        }
        if (($_ENV['DB_NAME'] ?? '') !== 'trendmax_local' || ($_ENV['DB_HOST'] ?? '') !== '127.0.0.1') throw new RuntimeException('Only local test DB.');
        $c = new Container([]); $db = $c->get(Database::class); $db->beginTransaction();
        try {
            $tenant = $c->get(TenantContext::class);
            $db->query('INSERT INTO stores(name,slug) VALUES(?,?)', ['Other tenant', 'orphan-other-' . bin2hex(random_bytes(6))]);
            $other = (int)$db->lastInsertId();
            $db->query('INSERT INTO stores(name,slug) VALUES(?,?)', ['Orphan test', 'orphan-' . bin2hex(random_bytes(6))]);
            $sid = (int)$db->lastInsertId();

            // Başka mağazanın silinen ürünü bu mağazanın kayıtlarına karışmaz.
            $tenant->setStoreId($other);
            $foreign = $c->get(Product::class)->create(['sku' => 'FOREIGN', 'barcode' => 'FOREIGN', 'name' => 'Foreign', 'stock_qty' => 3]);
            $c->get(MarketplaceProduct::class)->create(['product_id' => $foreign, 'marketplace_id' => 2, 'is_listed' => 1, 'marketplace_sku' => 'FOREIGN']);
            $c->get(Product::class)->delete($foreign);

            $tenant->setStoreId($sid);
            $db->query("INSERT INTO store_marketplaces(store_id,marketplace_id,status) VALUES(?,1,'active')", [$sid]);
            $crypto = $c->get(CryptoService::class);
            $c->get(Marketplace::class)->saveStoreConfig(1, ['is_enabled' => 1, 'api_key_encrypted' => $crypto->encrypt('local-test-key'),
                'api_secret_encrypted' => $crypto->encrypt('local-test-secret'), 'extra_config_json' => '{"supplier_id":"999"}']);
            $ty = $c->get(TrendyolService::class);
            (new ReflectionProperty(AbstractMarketplace::class, 'baseUrl'))->setValue($ty, 'http://127.0.0.1:8091/integration');

            $products = $c->get(Product::class); $mps = $c->get(MarketplaceProduct::class); $orphans = $c->get(OrphanListings::class);

            // Satıştaki ürün: Trendyol (barkod) ve Hepsiburada (HB SKU) ilanı var.
            $gone = $products->create(['sku' => 'GONE', 'barcode' => 'TPTGONE', 'name' => 'Gone', 'stock_qty' => 5]);
            $mps->create(['product_id' => $gone, 'marketplace_id' => 1, 'is_listed' => 1, 'marketplace_barcode' => 'STOCK-ONLY', 'last_stock_sent' => 5]);
            $mps->create(['product_id' => $gone, 'marketplace_id' => 2, 'is_listed' => 1, 'marketplace_sku' => 'GONE-HB', 'marketplace_product_id' => 'HBV1', 'last_stock_sent' => 5]);
            // Hiç yayınlanmamış ürün: ilanı yok, kayıt açılmaz.
            $draft = $products->create(['sku' => 'DRAFT', 'barcode' => 'DRAFT', 'name' => 'Draft', 'stock_qty' => 5]);
            $mps->create(['product_id' => $draft, 'marketplace_id' => 2, 'is_listed' => 0]);

            self::assertTrue($products->delete($gone));
            self::assertTrue($products->delete($draft));
            $rows = $db->fetchAll('SELECT * FROM marketplace_orphan_listings WHERE store_id=? ORDER BY marketplace_id', [$sid]);
            self::assertCount(2, $rows);
            self::assertSame(['STOCK-ONLY', 'GONE', ''], [$rows[0]['barcode'], $rows[0]['marketplace_sku'], $rows[0]['marketplace_product_id']]);
            self::assertSame(['TPTGONE', 'GONE-HB', 'HBV1'], [$rows[1]['barcode'], $rows[1]['marketplace_sku'], $rows[1]['marketplace_product_id']]);
            self::assertSame(0, (int)$db->fetchOne('SELECT COUNT(*) n FROM marketplace_orphan_listings WHERE store_id=? AND product_sku=?', [$sid, 'DRAFT'])['n']);
            self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) n FROM marketplace_orphan_listings WHERE store_id=?', [$other])['n']);

            // XML profilinin "Ürünleri Sil" yolu da kaydeder.
            $profile = $c->get(XmlProfile::class)->create(['name' => 'Feed', 'direction' => 'import', 'source_type' => 'url', 'source_url' => 'https://example.com/f.xml']);
            $fromXml = $products->create(['sku' => 'XMLGONE', 'barcode' => 'XMLGONE', 'name' => 'Xml', 'xml_profile_id' => $profile, 'stock_qty' => 2]);
            $mps->create(['product_id' => $fromXml, 'marketplace_id' => 2, 'is_listed' => 1, 'marketplace_sku' => 'XMLGONE']);
            Product::captureOrphanListings($db, $sid, [], $profile);
            $db->query('DELETE FROM products WHERE xml_profile_id=? AND store_id=?', [$profile, $sid]);

            // Ürün XML'den geri geldi ve aynı HB stok koduyla yeniden ilanlandı: 0 GÖNDERİLMEZ.
            $back = $products->create(['sku' => 'GONE-HB', 'barcode' => 'NEWBARCODE', 'name' => 'Back', 'stock_qty' => 9]);
            $mps->create(['product_id' => $back, 'marketplace_id' => 2, 'is_listed' => 1, 'marketplace_sku' => 'GONE-HB']);
            // Başka stok koduyla ama aynı HB SKU'ya eşleştirilmiş canlı ilan da sahibidir.
            $orphans->register(2, [['barcode' => 'OTHERBAR', 'marketplace_sku' => 'OLDCODE', 'marketplace_product_id' => 'HBVLIVE', 'stock' => 3]]);
            $matched = $products->create(['sku' => 'NEWCODE', 'barcode' => 'NEWBAR', 'name' => 'Matched', 'stock_qty' => 3]);
            $mps->create(['product_id' => $matched, 'marketplace_id' => 2, 'is_listed' => 1, 'marketplace_sku' => 'NEWCODE', 'marketplace_product_id' => 'hbvlive']);
            $pending = $orphans->pending(2, 'hepsiburada');
            self::assertSame(['XMLGONE'], array_column($pending, 'marketplace_sku'));
            self::assertNotNull($db->fetchOne('SELECT zeroed_at FROM marketplace_orphan_listings WHERE store_id=? AND marketplace_sku=?', [$sid, 'OLDCODE'])['zeroed_at']);
            self::assertSame(['id' => '', 'marketplace_product_id' => '', 'hbSku' => '', 'sku' => 'XMLGONE', 'barcode' => 'XMLGONE', 'quantity' => 0], OrphanListings::item($pending[0]));
            $superseded = $db->fetchOne('SELECT * FROM marketplace_orphan_listings WHERE store_id=? AND marketplace_sku=?', [$sid, 'GONE-HB']);
            self::assertNotNull($superseded['zeroed_at']);
            self::assertStringContainsString('yeniden ilan', (string)$superseded['last_error']);
            self::assertSame([], $orphans->pending(2, 'n11'), 'Yalnız fiyatsız stok gönderen pazaryerleri');

            // Hepsiburada sonucu: kabul edilen kapanır, ötekisi bir saat sonra yeniden denenir.
            $orphans->markSent([(int)$pending[0]['id']], 'HTTP 500');
            self::assertSame([], $orphans->pending(2, 'hepsiburada'), 'Az önce gönderilen hemen tekrar gitmez');
            $db->query('UPDATE marketplace_orphan_listings SET sent_at = NOW() - INTERVAL 2 HOUR WHERE id=?', [$pending[0]['id']]);
            self::assertCount(1, $orphans->pending(2, 'hepsiburada'));
            $orphans->markZeroed([(int)$pending[0]['id']]);
            self::assertSame([], $orphans->pending(2, 'hepsiburada'));
            self::assertSame(['open' => 0, 'zeroed' => 3, 'gave_up' => 0], $orphans->summary(2));

            // Trendyol: stok işi sahipsiz ilana yalnız {barcode, quantity:0} gönderir (fixture başka
            // alan görürse 400 döner); kayıt makbuz kabul görünce kapanır.
            $result = $c->get(StockSyncService::class)->syncMarketplace(1, 'trendyol');
            self::assertSame(0, $result['failed'], json_encode($result));
            $ty = $db->fetchOne('SELECT * FROM marketplace_orphan_listings WHERE store_id=? AND marketplace_id=1', [$sid]);
            self::assertSame(1, (int)$ty['attempts']); self::assertNotNull($ty['sent_at']);
            self::assertSame('accepted', $db->fetchOne('SELECT status FROM trendyol_stock_receipts WHERE store_id=? AND barcode=?', [$sid, 'STOCK-ONLY'])['status']);
            self::assertSame([], $orphans->pending(1, 'trendyol'));
            self::assertNotNull($db->fetchOne('SELECT zeroed_at FROM marketplace_orphan_listings WHERE id=?', [$ty['id']])['zeroed_at']);
            self::assertSame(0, $c->get(StockSyncService::class)->syncMarketplace(1, 'trendyol')['sent'], 'Kapanan ilan yeniden gönderilmez');

            // Aynı ilan yeniden ilanlanıp tekrar silinirse kayıt baştan açılır.
            $again = $products->create(['sku' => 'GONE2', 'barcode' => 'TPTGONE2', 'name' => 'Again', 'stock_qty' => 1]);
            $mps->create(['product_id' => $again, 'marketplace_id' => 1, 'is_listed' => 1, 'marketplace_barcode' => 'STOCK-ONLY', 'marketplace_sku' => 'GONE']);
            $products->delete($again);
            $re = $db->fetchOne('SELECT * FROM marketplace_orphan_listings WHERE id=?', [$ty['id']]);
            self::assertNull($re['zeroed_at']); self::assertSame(0, (int)$re['attempts']);

            // Tarama: yalnız paneldeki hiçbir ürüne bağlanamayan stoklu ilanlar.
            $found = $orphans->findUnowned(2, [
                ['barcode' => 'X1', 'marketplace_sku' => 'ARK26731', 'marketplace_product_id' => 'HBV9', 'stock' => 4],
                ['barcode' => 'X2', 'marketplace_sku' => 'GONE-HB', 'marketplace_product_id' => 'HBV8', 'stock' => 4],
                ['barcode' => 'newbarcode', 'marketplace_sku' => 'OTHER', 'marketplace_product_id' => 'HBV7', 'stock' => 4],
                ['barcode' => 'X3', 'marketplace_sku' => 'SOLD-OUT', 'marketplace_product_id' => 'HBV6', 'stock' => 0],
            ]);
            self::assertSame(['ARK26731'], array_column($found['unowned'], 'marketplace_sku'));
            self::assertSame([1, 1, 1], [$found['owned'], $found['owned_unlinked'], $found['without_stock']]);
            self::assertSame(1, $orphans->register(2, $found['unowned']));
            self::assertSame(['ARK26731'], array_column($orphans->pending(2, 'hepsiburada'), 'marketplace_sku'));
        } finally {
            $tenant->clear();
            $db->rollBack();
        }
    }
}
