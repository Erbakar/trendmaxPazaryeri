<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Container;
use App\Core\Database;
use App\Models\Marketplace;

/**
 * Panelde ürünü olmayan ama pazaryerinde stoklu görünen ilanları bulur (cron/orphan_listings.php ve
 * panelin sayım ekranı ortak kullanır). $apply=false iken hiçbir şey yazmaz, yalnız rapor üretir.
 * Trendyol listesi stok/fiyat işinin katalog önbelleğinden, Hepsiburada'nınki hb_listing_cache'ten okunur.
 */
final class OrphanScan
{
    public function __construct(private readonly Container $container) {}

    /**
     * @param list<string> $slugs
     * @return array<string, mixed> Rapor; 'marketplaces'.{slug}.'all' bütün listeyi taşır.
     */
    public function run(int $storeId, array $slugs, bool $apply, bool $fresh = false): array
    {
        $db = $this->container->get(Database::class);
        $orphans = $this->container->get(OrphanListings::class);
        $report = ['at' => date(DATE_ATOM), 'store' => $storeId, 'apply' => $apply, 'marketplaces' => []];
        foreach ($slugs as $slug) {
            if (!in_array($slug, OrphanListings::SUPPORTED, true)) continue;
            $mp = $this->container->get(Marketplace::class)->findBySlug($slug);
            if (!$mp) continue;
            $mid = (int)$mp['id'];
            $meta = [];
            if ($slug === 'trendyol') {
                $catalog = $this->container->get(TrendyolCatalogSnapshot::class)->get($fresh);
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
        return $report + ['file' => basename($file)];
    }
}
