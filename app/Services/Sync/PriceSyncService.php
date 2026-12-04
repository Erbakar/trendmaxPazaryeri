<?php
/**
 * OzyConnect Panel — PriceSyncService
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
use App\Models\Product;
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

final class PriceSyncService
{
    /** Trendyol dışındaki pazaryerlerine fiyat bu büyüklükte parçalarla gider; her parça ayrı damgalanır. */
    private const CHUNK_SIZE = 1000;
    /** Hız sınırına takılan parça için yeniden denemeden önceki beklemeler (saniye). */
    private const RATE_LIMIT_WAITS = [30, 60];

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
        private readonly \App\Services\XmlLinkedPrices $linkedPrices,
    ) {}

    /**
     * Tüm aktif pazaryerlerine fiyat senkronizasyonu
     */
    public function syncAll(string $triggeredBy = 'cron'): array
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
            try {
                // Credential kontrolü - encrypted key yoksa atla
                if (!$this->hasRequiredCredentials($mp['slug'], $mp)) {
                    $this->logger->info("Fiyat sync atlandı - {$mp['slug']} credential eksik", 'PriceSync');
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
     * Belirli pazaryerine fiyat senkronizasyonu
     *
     * @return array{sent: int, skipped: int, failed: int}
     */
    public function syncMarketplace(int $marketplaceId, string $slug, string $triggeredBy = 'manual'): array
    {
        $logId = $this->syncLogModel->start($marketplaceId, 'price', $triggeredBy);
        $result = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []];

        try {
            // Newly approved listings must be matched before selecting sync targets.
            // This also reads the real remote price so rejected or externally changed
            // prices are retried rather than skipped using an HTTP acceptance stamp.
            $linkedPrices=[];$approved=[];$observed=[];
            if ($slug === 'trendyol') {
                // Katalog en fazla saatte bir okunur; elle başlatılan senkron her zaman taze okur.
                $observed=$this->catalog->get($triggeredBy === 'manual');
                $approved=array_column($observed['approved_inventory'],null,'barcode');
                $linkedPrices=$this->linkedPrices->all($marketplaceId);
            }
            $mpProducts = $this->mpProductModel->getActiveForMarketplace($marketplaceId);
            // Ürünler tek sorguyla, fiyat kuralları ve ayarlar bu iş boyunca bir kez okunur.
            $products = $this->productModel->findManyByIds(array_column($mpProducts, 'product_id'));
            $this->priceEngine->beginBatch($marketplaceId);

            $batchItems = [];
            $batchMap = [];

            foreach ($mpProducts as $mp) {
                $product = $products[(int) $mp['product_id']] ?? null;
                if ($product === null) {
                    $result['skipped']++;
                    continue;
                }

                $price = $this->priceEngine->calculatePrice($product, $marketplaceId);
                $linkedBarcode=(string)($mp['marketplace_barcode']??$product['barcode']??'');
                if(isset($linkedPrices[$linkedBarcode])){$price['sale_price']=$linkedPrices[$linkedBarcode]['salePrice'];$price['list_price']=$linkedPrices[$linkedBarcode]['listPrice'];}
                $lastSent = (float) ($mp['last_price_sent'] ?? 0);

                // Fiyat değişmemişse atla
                if (abs($price['sale_price'] - $lastSent) < 0.01) {
                    $result['skipped']++;
                    continue;
                }

                $mpProductId = (string) ($mp['marketplace_product_id'] ?? '');
                $barcode = (string) ($mp['marketplace_barcode'] ?? $product['barcode'] ?? '');
                $sku = (string) ($mp['marketplace_sku'] ?? $mp['internal_sku'] ?? '');

                // Pazaryerleri ürünü farklı anahtarla tanır (n11 stok kodu, HB SKU,
                // Trendyol barkod). En az biri varsa gönderim yapılabilir.
                if ($barcode === '' && $sku === '' && $mpProductId === '') {
                    $result['skipped']++;
                    continue;
                }
                $mapKey = implode('|', [$barcode, $sku, $mpProductId]);
                if (isset($batchMap[$mapKey])) {
                    // Aynı ilan iki kez gönderilmez; parça–anahtar eşleşmesi de bire bir kalır.
                    $result['skipped']++;
                    continue;
                }

                $calculatedStock = max(0, (int) $product['stock_qty'] - (int) $mp['stock_offset']);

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
                    'price' => $price['sale_price'],
                    'stock' => $calculatedStock,
                ];
            }

            // Old approved barcodes may have only an XML stock link, with no local listing row.
            // Reuse their verified source for prices only when this store explicitly opted in.
            $queued=array_fill_keys(array_column($batchItems,'barcode'),true);
            foreach($linkedPrices as$barcode=>$price){
                $remote=$approved[$barcode]??null;
                if(!$remote||isset($queued[$barcode])||isset($observed['blocked_barcodes'][$barcode]))continue;
                if(abs((float)$remote['price']-$price['salePrice'])<.011)continue;
                $batchItems[]=$price;$queued[$barcode]=true;
            }
            if (!empty($batchItems)) {
                if ($slug !== 'trendyol' && $this->isSuspiciousMassZeroStock($batchItems)) {
                    $message = 'Fiyat sync engellendi: payload icinde cok sayida urun 0 stok tasiyor. Once yerel stoklari kontrol edin.';
                    $result['failed'] = count($batchItems);
                    $result['errors'][] = ['error' => $message];
                    $this->syncLogModel->finish($logId, 'failed', count($mpProducts), 0, $result['failed'], $result['errors']);
                    $this->logger->error("Fiyat sync korumasi ({$slug}): {$message}", 'PriceSync');
                    return $result;
                }

                // Trendyol tek istekte gider (kendi içinde böler; gerçek fiyat sonraki katalog okumasında
                // doğrulanır). Diğer pazaryerlerinde liste parçalara bölünür ve HER PARÇA KENDİ SONUCUYLA
                // damgalanır: 01–02.12.2026'da 6.557 kalemlik Hepsiburada fiyat gönderiminde iki parça
                // "çok sık istek" (429) reddi alınca hiçbir fiyat damgalanmadı ve aynı 6.557 fiyat her
                // 30 dakikada yeniden gönderildi; reddedilen 1.557 ilanın fiyatı hiç güncellenmedi.
                $keysByItem = array_keys($batchMap);
                $chunked = $slug !== 'trendyol';
                $chunks = $chunked ? array_chunk($batchItems, self::CHUNK_SIZE) : [$batchItems];
                $keyChunks = $chunked ? array_chunk($keysByItem, self::CHUNK_SIZE) : [$keysByItem];
                $apiResult = ['success' => 0, 'failed' => 0, 'errors' => []];
                $stampKeys = [];
                foreach ($chunks as $index => $chunk) {
                    $chunkResult = $this->sendPrice($slug, $chunk);
                    foreach (self::RATE_LIMIT_WAITS as $waitSeconds) {
                        if (!$chunked || !StockSyncService::isRateLimited($chunkResult)) {
                            break;
                        }
                        $this->logger->warning("Fiyat sync ({$slug}): çok sık istek, {$waitSeconds} sn bekleniyor", 'PriceSync');
                        sleep($waitSeconds);
                        $chunkResult = $this->sendPrice($slug, $chunk);
                    }
                    $apiResult['success'] += (int) ($chunkResult['success'] ?? 0);
                    $apiResult['failed']  += (int) ($chunkResult['failed'] ?? 0);
                    $chunkErrors = $chunkResult['errors'] ?? [];
                    foreach ($chunkErrors as $error) {
                        $apiResult['errors'][] = $error;
                    }
                    $chunkFailedKeys = $this->extractFailedKeys($chunkErrors);
                    foreach (StockSyncService::confirmedKeys($chunkResult, $keyChunks[$index] ?? [], $chunkFailedKeys) as $key) {
                        $stampKeys[] = $key;
                    }
                }

                $result['sent'] = $apiResult['success'];
                $result['failed'] = $apiResult['failed'];
                $result['errors'] = $apiResult['errors'] ?? [];

                // KRİTİK: Bu istekte SADECE FİYAT gönderildi. Eskiden burada
                // last_stock_sent de damgalanıyordu; stok senkronu ardından
                // "değişiklik yok" görüp hiçbir şey göndermiyor, pazaryerindeki
                // stok güncellenmiyordu. Artık yalnız fiyat damgalanır.
                $failedKeys = $this->extractFailedKeys($apiResult['errors'] ?? []);
                foreach ($stampKeys as $key) {
                    $this->mpProductModel->updateLastSent($batchMap[$key]['mp_id'], null, $batchMap[$key]['price']);
                }

                foreach ($batchMap as $key => $info) {
                    if ($failedKeys !== [] && $this->keyIsFailed($key, $failedKeys)) {
                        $this->mpProductModel->setSyncError(
                            $info['mp_id'],
                            mb_substr('Fiyat gönderilemedi: ' . $this->firstErrorFor($key, $apiResult['errors'] ?? []), 0, 500)
                        );
                    }
                }
            }

            $status = $result['failed'] > 0 ? 'partial' : 'success';
            $this->syncLogModel->finish($logId, $status, count($mpProducts), $result['sent'], $result['failed']);

        } catch (\Throwable $e) {
            $this->syncLogModel->finish($logId, 'failed', 0, 0, 1, [['error' => $e->getMessage()]]);
            $this->logger->error("Fiyat sync hatası ({$slug}): " . $e->getMessage(), 'PriceSync');
            throw $e;
        } finally {
            $this->priceEngine->endBatch();
        }

        return $result;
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
     * Bir fiyat listesini pazaryerine gönderir.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function sendPrice(string $slug, array $items): array
    {
        return match ($slug) {
            'trendyol'    => $this->trendyolService->updatePrice(array_map(
                static fn(array $item): array => ['barcode'=>$item['barcode'], 'salePrice'=>$item['salePrice'], 'listPrice'=>$item['listPrice']],
                $items
            )),
            'n11'         => $this->n11Service->updatePrice($items),
            'hepsiburada' => $this->hepsiburadaService->updatePrice($items),
            'pazarama'    => $this->pazaramaService->updatePrice($items),
            'pttavm'      => $this->pttavmService->updatePrice($items),
            'ciceksepeti' => $this->ciceksepetiService->updatePrice($items),
            'idefix'      => $this->idefixService->updatePrice($items),
            'amazon'      => $this->amazonService->updatePrice($items),
            'shopify'     => $this->shopifyService->updatePrice($items),
            'woocommerce' => $this->wooCommerceService->updatePrice($items),
            'opencart'    => $this->openCartService->updatePrice($items),
            default       => ['success' => 0, 'failed' => count($items), 'errors' => []],
        };
    }

    /**
     * @param array<int, string> $failedKeys
     */
    private function keyIsFailed(string $batchKey, array $failedKeys): bool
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

    /**
     * Trendyol gibi fiyat ve stok ayni endpointten giden pazaryerlerinde
     * toplu sifir stok kazasini durdurur.
     */
    private function isSuspiciousMassZeroStock(array $items): bool
    {
        $total = count($items);
        if ($total < 10) {
            return false;
        }

        $zero = 0;
        foreach ($items as $item) {
            if ((int) ($item['quantity'] ?? 0) <= 0) {
                $zero++;
            }
        }

        return $zero === $total || ($zero / $total) >= 0.90;
    }
}
