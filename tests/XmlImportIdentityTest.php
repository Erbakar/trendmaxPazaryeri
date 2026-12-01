<?php
declare(strict_types=1);

use App\Core\{Container, Database, TenantContext};
use App\Models\{Product, XmlProfile};
use App\Services\Import\XmlProfileImportService;
use PHPUnit\Framework\TestCase;

/**
 * 30.11.2026 canlı verisinde görülen üç içe aktarma hatası, gerçek veritabanında:
 * XML'de iki kez geçen stok kodu, Türkçe harfli stok kodu ve toplu stok kodu değişikliği.
 */
final class XmlImportIdentityTest extends TestCase
{
    private static function feed(array $items): string
    {
        $xml = '<Products>';
        foreach ($items as [$code, $name, $stock, $price]) {
            $xml .= '<Product><Code>' . htmlspecialchars($code) . '</Code><Name>' . htmlspecialchars($name)
                . '</Name><Stock>' . $stock . '</Stock><Price>' . $price . '</Price></Product>';
        }
        return $xml . '</Products>';
    }

    public function testRepeatedCodesTurkishLettersAndRenamedCatalogue(): void
    {
        if (getenv('TRENDMAX_LOCAL_INTEGRATION') !== '1') $this->markTestSkipped('Local DB required.');
        $env = $_ENV;
        foreach (file(BASE_PATH . '/.env', FILE_IGNORE_NEW_LINES) as $line) {
            if (!str_contains($line, '=') || str_starts_with(trim($line), '#')) continue;
            [$k, $v] = explode('=', $line, 2);
            $_ENV[trim($k)] = trim($v, " \t\"'");
        }
        if (($_ENV['DB_NAME'] ?? '') !== 'trendmax_local' || ($_ENV['DB_HOST'] ?? '') !== '127.0.0.1') throw new RuntimeException('Local DB only.');

        $c = new Container([]);
        $db = $c->get(Database::class);
        $tenant = $c->get(TenantContext::class);
        $products = $c->get(Product::class);
        $file = null;
        $sid = 0;
        try {
            $db->query('INSERT INTO stores(name,slug) VALUES(?,?)', ['Import identity', 'imp-' . bin2hex(random_bytes(6))]);
            $sid = (int) $db->lastInsertId();
            $tenant->setStoreId($sid);
            $dir = BASE_PATH . '/storage/xmlprofiles';
            if (!is_dir($dir)) mkdir($dir, 0700, true);
            $file = tempnam($dir, 'identity-test-');
            $pid = $c->get(XmlProfile::class)->create(['name' => 'Identity', 'direction' => 'import', 'source_type' => 'file',
                'source_url' => basename($file), 'format' => 'generic', 'is_active' => 1, 'update_existing' => 1, 'update_prices' => 1, 'update_stock' => 1,
                'field_mapping_json' => json_encode(['item_tag' => 'Product', 'sku' => 'Code', 'name' => 'Name', 'stock' => 'Stock', 'price' => 'Price', 'cost' => 'Price'])]);
            $import = $c->get(XmlProfileImportService::class);

            // İlk yükleme: panelde Türkçe harfli kod, bir de sonradan XML'den çıkacak ürün.
            file_put_contents($file, self::feed([
                ['SMR718', 'Rakam Mum', 56, '25.20'],
                ['Avn-TopaçSet', 'Tornavida Seti', 7, '90'],
                ['GIDECEK-1', 'Listeden çıkacak', 4, '10'],
            ]));
            $first = $import->run($pid);
            self::assertTrue($first['ok'], $first['message']);
            self::assertSame(3, $first['created']);
            $mum = $products->findBySku('SMR718');
            $set = $products->findBySku('Avn-TopaçSet');
            $gone = $products->findBySku('GIDECEK-1');

            // Tedarikçi: aynı kodu ikinci kez (başka ad ve fiyatla) veriyor, Türkçe harfi düzleştiriyor, bir ürünü çıkarıyor.
            $second = self::feed([
                ['SMR718', 'Rakam Mum', 56, '25.20'],
                ['Avn-TopacSet', 'Tornavida Seti', 9, '90'],
                ['SMR718', 'Parti Malzemesi Rakam', 56, '32.40'],
            ]);
            file_put_contents($file, $second);
            $run = $import->run($pid);
            self::assertTrue($run['ok'], $run['message']);
            self::assertSame(0, $run['created'], 'Hiçbir satır yeni ürün açmamalı');
            self::assertStringContainsString('1 stok kodu birden fazla kez geçiyor', $run['message']);
            self::assertStringContainsString('XML’den kaldırılan 1 ürünün stoğu sıfırlandı', $run['message']);

            $mum = $products->find((int) $mum['id']);
            self::assertSame('Rakam Mum', $mum['name'], 'İlk satır geçerli; ikinci tedarikçinin satırı üzerine yazmaz');
            self::assertSame(25.20, (float) $mum['base_price']);

            $set = $products->find((int) $set['id']);
            self::assertSame(9, (int) $set['stock_qty'], 'Veritabanının eşleştirdiği ürün "XML\'de yok" sayılıp sıfırlanmaz');
            self::assertSame(0, (int) $set['missing_stock']);
            self::assertSame('Avn-TopacSet', $set['sku'], 'Kodun yazımı XML ile aynı tutulur');

            self::assertSame(0, (int) $products->find((int) $gone['id'])['stock_qty'], 'Gerçekten kaldırılan ürünün stoğu sıfırlanır');

            // Aynı XML bir kez daha: artık hiçbir şey değişmez (saatlik gidip gelme biter).
            $again = $import->run($pid);
            self::assertSame(0, $again['updated'], $again['message']);
            self::assertSame(0, $again['created']);
            self::assertSame(0, $again['removed_stock_zeroed']);
            self::assertSame(9, (int) $products->find((int) $set['id'])['stock_qty']);

            // Toplu stok kodu değişikliği: onaysız koşum hiçbir şey yazmadan durur.
            $old = [];
            $new = [];
            for ($i = 0; $i < 700; $i++) {
                $old[] = ['ARK' . $i, 'Kılıf ' . $i, 5, '50'];
                $new[] = ['AZ01868314' . $i, 'Kılıf ile Uyumlu ' . $i, 100, '55'];
            }
            file_put_contents($file, self::feed($old));
            self::assertTrue($import->run($pid, 'manual', true)['ok']);
            $before = (int) $db->fetchOne('SELECT COUNT(*) n FROM products WHERE store_id=?', [$sid])['n'];
            $stocked = (int) $db->fetchOne('SELECT COUNT(*) n FROM products WHERE store_id=? AND stock_qty>0', [$sid])['n'];
            file_put_contents($file, self::feed($new));
            $blocked = $import->run($pid, 'cron');
            self::assertFalse($blocked['ok']);
            self::assertTrue($blocked['sku_change']);
            self::assertStringContainsString('Hiçbir ürün değiştirilmedi', $blocked['message']);
            self::assertSame($before, (int) $db->fetchOne('SELECT COUNT(*) n FROM products WHERE store_id=?', [$sid])['n'], 'Mükerrer ürün açılmadı');
            self::assertSame($stocked, (int) $db->fetchOne('SELECT COUNT(*) n FROM products WHERE store_id=? AND stock_qty>0', [$sid])['n'], 'İlanlı ürünlerin stoğu sıfırlanmadı');
        } finally {
            if ($file && is_file($file)) unlink($file);
            if ($sid > 0) {
                foreach (['xml_profile_logs', 'products', 'xml_profiles', 'categories', 'brands'] as $table) {
                    try { $db->query("DELETE FROM {$table} WHERE store_id=?", [$sid]); } catch (Throwable) {}
                }
                try { $db->query('DELETE FROM stores WHERE id=?', [$sid]); } catch (Throwable) {}
            }
            $tenant->clear();
            $_ENV = $env;
        }
    }
}
