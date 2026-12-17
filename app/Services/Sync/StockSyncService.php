<?php
/**
 * OzyConnect Panel — StockSyncService
 *
 * @package    OzyConnect
 * @author     OziyWeb <oziyweb@hotmail.com>
 * @copyright  © 2025 OziyWeb. Tüm Hakları Saklıdır.
 * @license    Proprietary
 * @version    1.0.0
 * @since      2025-01-01
 * @link       https://www.oziyweb.com.tr
 */
declare(strict_types=1);

namespace App\Services\Sync;

use App\Core\Logger;
use App\Models\Marketplace;
use App\Models\MarketplaceProduct;
use App\Models\SyncLog;
use App\Services\Marketplace\TrendyolService;
use App\Services\Marketplace\N11Service;
use App\Services\Marketplace\HepsiburadaService;
use App\Services\Marketplace\PazaramaService;
use App\Services\Marketplace\PttavmService;
use App\Services\Marketplace\CiceksepetiService;
use App\Services\Marketplace\AmazonService;
use App\Services\Marketplace\IdefixService;
use App\Services\Marketplace\ShopifyService;
use App\Services\Marketplace\WooCommerceService;
use App\Services\Marketplace\OpenCartService;
use App\Services\PriceRuleEngine;
use App\Models\Product;

final class StockSyncService
{
    public function __construct(
        private readonly Marketplace $marketplaceModel,
        private readonly MarketplaceProduct $mpProductModel,
        private readonly Product $productModel,
        private readonly SyncLog $syncLogModel,
        private readonly TrendyolService $trendyolService,
        private readonly N11Service $n11Service,
        private readonly HepsiburadaService $hepsiburadaService,
        private readonly PazaramaService $pazaramaService,
        private readonly PttavmService $pttavmService,
        private readonly CiceksepetiService $ciceksepetiService,
        private readonly AmazonService $amazonService,
        private readonly IdefixService $idefixService,
        private readonly ShopifyService $shopifyService,
        private readonly WooCommerceService $wooCommerceService,
        private readonly OpenCartService $openCartService,
        private readonly PriceRuleEngine $priceEngine,
        private readonly Logger $logger,
        private readonly \App\Core\TenantContext $tenant,
        private readonly \App\Services\TrendyolCatalogSnapshot $catalog,
        private readonly \App\Services\XmlStockLinks $stockLinks,
        private readonly \App\Services\OrphanListings $orphans,
    ) {}

    /**
     * Tüm aktif pazaryerlerine stok senkronizasyonu
     */
    public function syncAll(string $triggeredBy = 'cron', ?int $onlyMarketplaceId = null): array
    {
        // Faz 4 — FAIL-CLOSED + entitlement (per-store).
        $storeId = $this->tenant->currentStoreId();
        $marketplaces = $this->marketplaceModel->getActiveForStore($storeId);
        
        if (empty($marketplaces)) {
            return [
                'message' => 'Aktif pazaryeri bulunamadı',
                'marketplaces' => [],
            ];
        }
        
        $results = [];

        foreach ($marketplaces as $mp) {
            if ($onlyMarketplaceId !== null && (int)$mp['id'] !== $onlyMarketplaceId) continue;
            try {
                // Credential kontrolü - encrypted key yoksa atla
                if (!$this->hasRequiredCredentials($mp['slug'], $mp)) {
                    $this->logger->info("Stok sync atlandı - {$mp['slug']} credential eksik", 'StockSync');
                    continue;
                }
                
                $results[$mp['slug']] = $this->syncMarketplace((int) $mp['id'], $mp['slug'], $triggeredBy);
            } catch (\Throwable $e) {
                $results[$mp['slug']] = [
                    'sent' => 0,
                    'skipped' => 0,
                    'failed' => 1,
                    'errors' => [['error' => $e->getMessage()]],
                ];
            }
        }

        return $results;
    }

    /**
     * Pazaryerinin gerekli credential'larının olup olmadığını kontrol et
     */
    private function hasRequiredCredentials(string $slug, array $mp): bool
    {
        $hasApiKey = !empty($mp['api_key_encrypted']);
        $hasApiSecret = !empty($mp['api_secret_encrypted']);

        return match ($slug) {
            'trendyol' => $hasApiKey && $hasApiSecret,
            'n11' => $hasApiKey && $hasApiSecret,
            'hepsiburada' => $hasApiSecret,
            'pazarama' => $hasApiKey && $hasApiSecret,
            'pttavm' => $hasApiSecret,
            'ciceksepeti' => $hasApiKey,
            'amazon' => $hasApiKey,
            'idefix' => $hasApiKey,
            'shopify' => $hasApiSecret,
            'woocommerce' => $hasApiKey && $hasApiSecret,
            'opencart' => $hasApiSecret,
            default => false,
        };
    }

    /**
     * Belirli pazaryerine stok senkronizasyonu (sadece değişenler)
     *
     * @return array{sent: int, skipped: int, failed: int, errors: array}
     */
    public function syncMarketplace(int $marketplaceId, string $slug, string $triggeredBy = 'manual'): array
    {
        $logId = $this->syncLogModel->start($marketplaceId, 'stock', $triggeredBy);

        $result = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []];

        try {
            // Re-read actual stock, including previously rejected async updates.
            $blocked = [];
            $linkedItems = [];
            if ($slug === 'trendyol') {
                // Katalog en fazla saatte bir okunur; elle başlatılan senkron her zaman taze okur.
                $remote = $this->catalog->get($triggeredBy === 'manual');
                $blocked = $remote['blocked_barcodes'];
                $this->stockLinks->refreshLegacyStock();
                $linkedItems = $this->stockLinks->items($marketplaceId);
            }

            // Stoğu değişen ürünleri al
            $changedProducts = $this->mpProductModel->getStockChanged($marketplaceId);
            // Panelden silinen ürünlerin pazaryerinde açık kalan ilanları: 0 gönderilir.
            $orphanRows = $this->pendingOrphans($marketplaceId, $slug);

            if (empty($changedProducts) && empty($linkedItems) && empty($orphanRows)) {
                $this->syncLogModel->finish($logId, 'success', 0, 0);
                return $result;
            }

            // Fiyat yalnız Trendyol dışındaki pazaryerlerinde stokla birlikte gider. Ürünler tek
            // sorguyla okunur (eskiden kalem başına bir sorgu atılıyordu). Trendyol'da ürün satırı
            // getStockChanged'in JOIN'inden zaten gelir.
            $products = $slug === 'trendyol' ? [] : $this->productModel->findManyByIds(array_column($changedProducts, 'product_id'));
            $this->priceEngine->beginBatch($marketplaceId);

            // Batch halinde gönder
            $batchItems = [];
            $batchMap = []; // barcode → mpProduct id eşleştirmesi

            foreach ($changedProducts as $mp) {
                $mpProductId = (string) ($mp['marketplace_product_id'] ?? '');
                $barcode = (string) ($mp['marketplace_barcode'] ?? $mp['barcode'] ?? '');
                $sku = (string) ($mp['marketplace_sku'] ?? $mp['internal_sku'] ?? '');

                // Pazaryerleri ürünü farklı anahtarla tanır: n11 stok kodu (sku),
                // Hepsiburada HB SKU / satıcı stok kodu, Trendyol barkod. Bunlardan
                // en az biri varsa gönderilebilir.
                if ($barcode === '' && $sku === '' && $mpProductId === '') {
                    $result['skipped']++;
                    continue;
                }
                $mapKey = $this->batchKey($barcode, $sku, $mpProductId);
                if (isset($batchMap[$mapKey])) {
                    // Aynı ilan iki kez gönderilmez; parça–anahtar eşleşmesi de bire bir kalır.
                    $result['skipped']++;
                    continue;
                }

                $product = $slug === 'trendyol' ? null : ($products[(int) $mp['product_id']] ?? null);
                if ($slug !== 'trendyol' && $product === null) {
                    $result['skipped']++;
                    continue;
                }

                $calculatedStock = max(0, (int) $mp['calculated_stock']);
                if ($slug === 'trendyol') {
                    $calculatedStock = \App\Services\Marketplace\TrendyolProductRules::quantity($calculatedStock);
                    if (($calculatedStock > 0 && isset($blocked[$barcode]))
                        || ($mp['last_stock_sent'] !== null && (int)$mp['last_stock_sent'] === $calculatedStock)) {
                        $result['skipped']++;
                        continue;
                    }
                }
                $price = $slug === 'trendyol' ? ['sale_price'=>0,'list_price'=>0] : $this->priceEngine->calculatePrice($product, $marketplaceId);

                $batchItems[] = [
                    'id'        => $mpProductId,
                    'marketplace_product_id' => $mpProductId,
                    'hbSku'     => $mpProductId,
                    'sku'       => $sku,
                    'barcode'   => $barcode,
                    'quantity'  => $calculatedStock,
                    'salePrice' => $price['sale_price'],
                    'listPrice' => $price['list_price'],
                ];

                $batchMap[$mapKey] = [
                    'mp_id' => (int) $mp['id'],
                    'stock' => $calculatedStock,
                    'price' => $price['sale_price'],
                ];
            }

            if ($slug === 'trendyol') {
                // A legacy barcode may have no local marketplace_products row.
                // The source link takes precedence over stale legacy-card stock.
                $byBarcode = array_column($batchItems, null, 'barcode');
                foreach ($linkedItems as $item) $byBarcode[(string)$item['barcode']] = $item;
                $batchItems = array_values($byBarcode);
            }
            $orphanIds = [];
            foreach ($orphanRows as $row) {
                $item = \App\Services\OrphanListings::item($row);
                $mapKey = $this->batchKey($item['barcode'], $item['sku'], $item['marketplace_product_id']);
                if (isset($batchMap[$mapKey]) || ($slug === 'trendyol' && ($item['barcode'] === '' || isset($byBarcode[$item['barcode']])))) {
                    continue;   // Aynı ilan bu turda zaten canlı bir üründen gidiyor.
                }
                $batchItems[] = $item;
                $batchMap[$mapKey] = ['orphan_id' => (int) $row['id'], 'stock' => 0, 'price' => null];
                $orphanIds[] = (int) $row['id'];
                if ($slug === 'trendyol') $byBarcode[$item['barcode']] = $item;
            }
            if (empty($batchItems)) {
                $this->syncLogModel->finish($logId, 'success', count($changedProducts), 0);
                return $result;
            }

            // This is a delta, not the entire catalogue: every changed item can
            // legitimately be sold out. Do not block zero-only stock updates.

            // Pazaryerine gönder. Trendyol tek istekte gider (kendi içinde böler ve sonucu
            // sonraki katalog okumasında doğrulanır). Diğer pazaryerlerinde liste parçalara
            // bölünür ve HER PARÇA KENDİ SONUCUYLA damgalanır: 01.12.2026'da 22 bin kalemlik
            // Hepsiburada gönderiminde tek parçanın hatası bütün gönderimi "damgalanmamış"
            // bıraktı ve aynı 22 bin stok her turda yeniden gönderildi.
            $keysByItem = array_keys($batchMap);
            $chunks = $slug === 'trendyol' ? [$batchItems] : array_chunk($batchItems, self::CHUNK_SIZE);
            $keyChunks = $slug === 'trendyol' ? [$keysByItem] : array_chunk($keysByItem, self::CHUNK_SIZE);
            $apiResult = ['success' => 0, 'failed' => 0, 'errors' => []];
            $zeroedOrphans = [];
            foreach ($chunks as $index => $chunk) {
                $chunkResult = $this->sendStock($slug, $chunk);
                // 01.12.2026: Hepsiburada 23 parçanın 7'sini "çok sık istek" (429) diye reddetti ve
                // 7.000 stok bir sonraki tura kaldı. Reddedilen parça bekleyip yeniden denenir.
                foreach (self::RATE_LIMIT_WAITS as $waitSeconds) {
                    if ($slug === 'trendyol' || !self::isRateLimited($chunkResult)) {
                        break;
                    }
                    $this->logger->warning("Stok sync ({$slug}): çok sık istek, {$waitSeconds} sn bekleniyor", 'StockSync');
                    sleep($waitSeconds);
                    $chunkResult = $this->sendStock($slug, $chunk);
                }
                $apiResult['success'] += (int) ($chunkResult['success'] ?? 0);
                $apiResult['failed']  += (int) ($chunkResult['failed'] ?? 0);
                $chunkErrors = $chunkResult['errors'] ?? [];
                foreach ($chunkErrors as $error) {
                    $apiResult['errors'][] = $error;
                }
                if ($slug === 'trendyol') {
                    $apiResult['pending'] = $chunkResult['pending'] ?? 0;
                    $apiResult['batch_ids'] = $chunkResult['batch_ids'] ?? [];
                    // Trendyol only acknowledges a queued request. Its next catalogue read
                    // confirms the applied stock; never stamp queue acceptance as completion.
                    continue;
                }
                $failedKeys = $this->extractFailedKeys($chunkErrors);
                foreach (self::confirmedKeys($chunkResult, $keyChunks[$index] ?? [], $failedKeys) as $key) {
                    if (isset($batchMap[$key]['orphan_id'])) {
                        $zeroedOrphans[] = $batchMap[$key]['orphan_id'];
                        continue;
                    }
                    // Fiyat bu istekte gönderilmedi — yalnız stok damgalanır.
                    $this->mpProductModel->updateLastSent($batchMap[$key]['mp_id'], $batchMap[$key]['stock'], null);
                }
            }

            $result['sent'] = $apiResult['success'];
            $result['failed'] = $apiResult['failed'];
            $result['errors'] = $apiResult['errors'];
            if ($slug === 'trendyol') {
                $result['pending'] = $apiResult['pending'] ?? 0;
                $result['batch_ids'] = $apiResult['batch_ids'] ?? [];
            }

            $this->recordOrphans($orphanIds, $zeroedOrphans, $apiResult);

            $failedKeys = $this->extractFailedKeys($apiResult['errors'] ?? []);
            foreach ($batchMap as $key => $info) {
                if (isset($info['orphan_id'])) continue;
                if ($failedKeys !== [] && $this->keyIsFailed((string) $key, $failedKeys)) {
                    $this->mpProductModel->setSyncError(
                        $info['mp_id'],
                        mb_substr('Stok gönderilemedi: ' . $this->firstErrorFor((string) $key, $apiResult['errors'] ?? []), 0, 500)
                    );
                }
            }

            $status = $result['failed'] > 0 ? 'partial' : 'success';
            $this->syncLogModel->finish($logId, $status, count($batchItems), $result['sent'], $result['failed'], $result['errors']);

            $this->logger->info(
                "Stok sync ({$slug}): {$result['sent']} gönderildi, {$result['failed']} hatalı",
                'StockSync'
            );

        } catch (\Throwable $e) {
            $this->syncLogModel->finish($logId, 'failed', 0, 0, 1, [['error' => $e->getMessage()]]);
            $this->logger->error("Stok sync hatası ({$slug}): " . $e->getMessage(), 'StockSync');
            throw $e;
        } finally {
            $this->priceEngine->endBatch();
        }

        return $result;
    }

    /** @return array<int, array<string, mixed>> */
    private function pendingOrphans(int $marketplaceId, string $slug): array
    {
        try {
            return $this->orphans->pending($marketplaceId, $slug);
        } catch (\PDOException $e) {
            // Migration uygulanmadan önce stok işi durmasın.
            if ($e->getCode() !== '42S02') throw $e;
            return [];
        }
    }

    /**
     * Sahipsiz ilanların sonucu: Hepsiburada'da kabul edilen kapanır; Trendyol'da istek kuyruğa
     * alındığı için yalnız "gönderildi" yazılır, kapanış stok makbuzu görülünce olur.
     *
     * @param array<int, int> $orphanIds
     * @param array<int, int> $zeroed
     */
    private function recordOrphans(array $orphanIds, array $zeroed, array $apiResult): void
    {
        if ($orphanIds === []) return;
        if ($zeroed !== []) $this->orphans->markZeroed($zeroed);
        $rest = array_values(array_diff($orphanIds, $zeroed));
        if ($rest === []) return;
        $error = null;
        if ((int) ($apiResult['success'] ?? 0) === 0 && empty($apiResult['pending']) && !empty($apiResult['errors'])) {
            $first = $apiResult['errors'][0];
            $error = is_array($first) ? (string) ($first['error'] ?? json_encode($first, JSON_UNESCAPED_UNICODE)) : (string) $first;
        }
        $this->orphans->markSent($rest, $error);
    }

    /** Trendyol dışındaki pazaryerlerine tek istekte gönderilen en fazla kalem. */
    private const CHUNK_SIZE = 1000;
    /** Hız sınırına takılan parça için yeniden denemeden önceki beklemeler (saniye). */
    private const RATE_LIMIT_WAITS = [30, 60];

    /**
     * Parçanın tamamı pazaryerinin hız sınırına takıldıysa true: hiçbir kalem kabul edilmedi,
     * biraz bekleyip aynı parçayı yeniden göndermek güvenlidir.
     */
    public static function isRateLimited(array $apiResult): bool
    {
        if ((int) ($apiResult['success'] ?? 0) > 0 || !empty($apiResult['pending'])) {
            return false;
        }
        foreach ($apiResult['errors'] ?? [] as $error) {
            $text = is_array($error) ? (string) ($error['error'] ?? '') : (string) $error;
            if (str_contains($text, 'HTTP 429')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Bir parçanın sonucuna göre "gönderildi" diye damgalanabilecek kayıtlar.
     * Hiçbiri kabul edilmediyse hiçbiri; hata yoksa hepsi; hata varsa yalnız hatalı
     * olduğu bilinmeyenler — hangi kalemin hatalı olduğu bilinmiyorsa hiçbiri
     * (hatalı kaydı damgalamak stoğun pazaryerinde eski kalmasına yol açar).
     *
     * @param array<string, mixed> $apiResult
     * @param array<int, string|int> $keys
     * @param array<int, string> $failedKeys
     * @return array<int, string|int>
     */
    public static function confirmedKeys(array $apiResult, array $keys, array $failedKeys): array
    {
        if ((int) ($apiResult['success'] ?? 0) <= 0) {
            return [];
        }
        if ((int) ($apiResult['failed'] ?? 0) === 0) {
            return array_values($keys);
        }
        if ($failedKeys === []) {
            return [];
        }
        return array_values(array_filter($keys, static fn($key): bool => !self::keyMatches((string) $key, $failedKeys)));
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function sendStock(string $slug, array $items): array
    {
        return match ($slug) {
            'trendyol'    => $this->trendyolService->updateStock(array_map(
                static fn(array $item): array => ['barcode'=>$item['barcode'], 'quantity'=>$item['quantity']],
                $items
            )),
            'n11'         => $this->n11Service->updateStock($items),
            'hepsiburada' => $this->hepsiburadaService->updateStock($items),
            'pazarama'    => $this->pazaramaService->updateStock($items),
            'pttavm'      => $this->pttavmService->updateStock($items),
            'ciceksepeti' => $this->ciceksepetiService->updateStock($items),
            'idefix'      => $this->idefixService->updateStock($items),
            'amazon'      => $this->amazonService->updateStock($items),
            'shopify'     => $this->shopifyService->updateStock($items),
            'woocommerce' => $this->wooCommerceService->updateStock($items),
            'opencart'    => $this->openCartService->updateStock($items),
            default       => ['success' => 0, 'failed' => count($items), 'errors' => [['error' => 'Desteklenmeyen pazaryeri']]],
        };
    }

    /**
     * Batch eşleştirme anahtarı — barkod/sku/pazaryeri ürün id birlikte tutulur.
     */
    private function batchKey(string $barcode, string $sku, string $mpProductId): string
    {
        return implode('|', [$barcode, $sku, $mpProductId]);
    }

    /**
     * API hatalarından SKU/barkod listesi çıkar.
     *
     * @param array<int, mixed> $errors
     * @return array<int, string>
     */
    private function extractFailedKeys(array $errors): array
    {
        $keys = [];
        foreach ($errors as $error) {
            if (!is_array($error)) {
                continue;
            }
            foreach (['sku', 'barcode', 'stockCode', 'merchantSku'] as $field) {
                $value = trim((string) ($error[$field] ?? ''));
                if ($value !== '') {
                    $keys[] = $value;
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @param array<int, string> $failedKeys
     */
    private function keyIsFailed(string $batchKey, array $failedKeys): bool
    {
        return self::keyMatches($batchKey, $failedKeys);
    }

    /**
     * @param array<int, string> $failedKeys
     */
    private static function keyMatches(string $batchKey, array $failedKeys): bool
    {
        $parts = array_filter(explode('|', $batchKey));
        foreach ($failedKeys as $failed) {
            foreach ($parts as $part) {
                if (strcasecmp($part, $failed) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<int, mixed> $errors
     */
    private function firstErrorFor(string $batchKey, array $errors): string
    {
        $parts = array_filter(explode('|', $batchKey));
        foreach ($errors as $error) {
            if (!is_array($error)) {
                continue;
            }
            foreach (['sku', 'barcode', 'stockCode', 'merchantSku'] as $field) {
                $value = trim((string) ($error[$field] ?? ''));
                if ($value === '') {
                    continue;
                }
                foreach ($parts as $part) {
                    if (strcasecmp($part, $value) === 0) {
                        return (string) ($error['error'] ?? 'Bilinmeyen hata');
                    }
                }
            }
        }

        return 'Bilinmeyen hata';
    }

}
