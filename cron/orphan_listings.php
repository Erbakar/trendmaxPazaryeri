<?php
declare(strict_types=1);
// Panelde ürünü olmayan ama pazaryerinde stoklu görünen ilanları bulur (bkz. App\Services\OrphanListings).
// Kullanım (elle, cron DEĞİL):
//   php cron/orphan_listings.php --store=14                 → yalnız sayar, storage/logs/orphan-scan-*.json yazar
//   php cron/orphan_listings.php --store=14 --apply         → bulunanları 0 gönderilmek üzere kaydeder
//   --marketplace=trendyol|hepsiburada (varsayılan ikisi)   --fresh: Trendyol kataloğunu önbellek yerine taze oku
// Kaydedilenlere 0'ı normal stok işi (cron/sync_stock.php) gönderir. Hepsiburada listesi hb_listing_cache'ten okunur:
// "Hepsiburada'dan Yenile" ne zaman yapıldıysa o kadar günceldir (çıktıdaki cache_updated_at).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
@set_time_limit(0); ini_set('memory_limit', '512M');
define('BASE_PATH', dirname(__DIR__)); require BASE_PATH . '/public/index.php';
$container = $GLOBALS['container'];
$opts = getopt('', ['store:', 'apply', 'fresh', 'marketplace:']);
$storeId = (int)($opts['store'] ?? 0);
if ($storeId <= 0) { fwrite(STDERR, "--store=N gerekli\n"); exit(2); }
$slugs = isset($opts['marketplace']) ? [(string)$opts['marketplace']] : App\Services\OrphanListings::SUPPORTED;
$apply = isset($opts['apply']);

$container->get(App\Core\TenantContext::class)->setStoreId($storeId);
$report = $container->get(App\Services\OrphanScan::class)->run($storeId, $slugs, $apply, isset($opts['fresh']));
foreach ($report['marketplaces'] as &$m) unset($m['all']);
unset($m);
echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
