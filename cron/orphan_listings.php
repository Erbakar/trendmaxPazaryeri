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

$db = $container->get(App\Core\Database::class);
$tenant = $container->get(App\Core\TenantContext::class);
$tenant->setStoreId($storeId);
$orphans = $container->get(App\Services\OrphanListings::class);
$report = ['at' => date(DATE_ATOM), 'store' => $storeId, 'apply' => $apply, 'marketplaces' => []];

foreach ($slugs as $slug) {
    if (!in_array($slug, App\Services\OrphanListings::SUPPORTED, true)) { fwrite(STDERR, "Desteklenmeyen: {$slug}\n"); continue; }
    $mp = $container->get(App\Models\Marketplace::class)->findBySlug($slug);
    if (!$mp) continue;
    $mid = (int)$mp['id'];
    $meta = [];
    if ($slug === 'trendyol') {
        $catalog = $container->get(App\Services\TrendyolCatalogSnapshot::class)->get(isset($opts['fresh']));
        $remote = $catalog['approved_inventory'] ?? [];
        $meta['catalog_age_sec'] = $catalog['snapshot_age'] ?? null;
    } else {
        $remote = array_map(static fn(array $r): array => ['barcode' => $r['barcode'], 'marketplace_sku' => $r['merchant_sku'],
            'marketplace_product_id' => $r['hb_sku'], 'stock' => $r['stock'] === null ? null : (int)$r['stock'], 'name' => $r['product_name']],
            $db->fetchAll('SELECT hb_sku, merchant_sku, barcode, stock, product_name FROM hb_listing_cache WHERE store_id = ? AND has_listing = 1', [$storeId]));
        $meta['cache_updated_at'] = $db->fetchOne('SELECT MAX(updated_at) AS t FROM hb_listing_cache WHERE store_id = ?', [$storeId])['t'] ?? null;
    }
    $found = $orphans->findUnowned($mid, $remote);
    $unowned = array_map(static fn(array $l): array => array_intersect_key($l, array_flip(['barcode', 'marketplace_sku', 'marketplace_product_id', 'stock', 'name'])), $found['unowned']);
    $registered = $apply ? $orphans->register($mid, $unowned) : 0;
    $report['marketplaces'][$slug] = $meta + ['remote_listings' => count($remote), 'without_stock' => $found['without_stock'],
        'owned' => $found['owned'], 'owned_unlinked' => $found['owned_unlinked'], 'unowned_with_stock' => count($unowned),
        'registered' => $registered, 'samples' => array_slice($unowned, 0, 15), 'all' => $unowned];
}

$file = BASE_PATH . '/storage/logs/orphan-scan-' . $storeId . '-' . date('Ymd-His') . '.json';
@file_put_contents($file, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
foreach ($report['marketplaces'] as &$m) unset($m['all']);
unset($m);
echo json_encode($report + ['file' => $file], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
