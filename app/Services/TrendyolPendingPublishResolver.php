<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Database,TenantContext};
use App\Models\{MarketplaceProduct,StoreSetting};
use App\Services\Marketplace\{TrendyolService,TrendyolPublishReceipt,TrendyolExistingListing};

/** Repairs expired publish receipts using complete, read-only catalogue snapshots. */
final class TrendyolPendingPublishResolver
{
    /**
     * 05.12.2026: Mağaza 14'te 45 ürün kalıcı "kimlik çakışması"nda kaldı. Bu ürünler yüzünden
     * cron her 5 dakikada onaylı + onaysız bütün kataloğu okudu (sayfa başına 100 ürün, ~290 sn);
     * 04.12'de 286 tur, toplam ~21 saat. Yalnız süresi dolmuş (4 saatten eski) sonuçlar için tam
     * okuma artık en fazla RECHECK saniyede bir yapılır. Yeni bir gönderimin SUCCESS/FAILED sonucu
     * ve kullanıcının seçip gönderdiği ürünler eskisi gibi hemen okur.
     */
    public const RECHECK = 3600;
    /** Okuma başarısız olursa bir sonraki deneme bu kadar sonra. */
    public const RETRY_AFTER_FAILURE = 900;
    public const STAMP = 'trendyol_receipt_catalog_read_at';

    public function __construct(private readonly Database $db, private readonly TenantContext $tenant,
        private readonly MarketplaceProduct $listings, private readonly TrendyolService $trendyol,
        private readonly StoreSetting $settings) {}

    public static function recheckSeconds(): int
    {
        $minutes = function_exists('env') ? env('TRENDYOL_RECEIPT_CATALOG_MINUTES', null) : null;
        if ($minutes === null || $minutes === '' || !is_numeric($minutes)) return self::RECHECK;
        return max(0, (int)$minutes) * 60;
    }

    /** Tam katalog okunmalı mı? $fresh: yeni sonuç geldi; $expired: süresi dolmuş satır var. */
    public static function catalogDue(bool $fresh, bool $expired, bool $force, int $lastReadAt, int $now, int $recheck): bool
    {
        if (!$fresh && !$expired) return false;
        if ($fresh || $force || $recheck <= 0) return true;
        return $lastReadAt <= 0 || $lastReadAt > $now || $now - $lastReadAt >= $recheck;
    }

    /** @param bool $force kullanıcının başlattığı gönderim: süresi dolmuş satırlar için de hemen okur. */
    public function resolve(int $marketplaceId, array $rows, bool $force = false): array
    {
        $result=['checked'=>0,'approved'=>0,'rejected'=>0,'pending'=>0,'expired'=>0,'errors'=>[]];
        if (!$rows) return $result;
        $receipts=[]; $needCatalog=false; $expiredNeed=false; $attempted=0;
        foreach ($rows as $row) {
            if (TrendyolPublishReceipt::expired($row)) { $expiredNeed=true; continue; }
            $batch=substr($row['sync_error'],strlen('Batch kontrol bekliyor: '));
            if (array_key_exists($batch,$receipts) || $attempted>=20) continue;
            $attempted++;
            try {
                $receipts[$batch]=TrendyolPublishReceipt::states($this->trendyol->getBatchStatus($batch));
                foreach ($receipts[$batch] as $state) if (in_array($state['status'],['SUCCESS','FAILED'],true)) $needCatalog=true;
            } catch (\Throwable $e) { $receipts[$batch]=null; $result['errors'][]='Gönderim sonucu okunamadı: '.$e->getMessage(); }
        }
        $index=null;
        $recheck=self::recheckSeconds(); $now=time();
        if (self::catalogDue($needCatalog,$expiredNeed,$force,(int)$this->settings->getValue(self::STAMP,'0'),$now,$recheck)) {
            $this->settings->setValue(self::STAMP,(string)$now);
            try {
                // Failure or incomplete pagination must never turn listings into "absent".
                $approved=$this->trendyol->readProductCatalog(true,true);
                $unapproved=$this->trendyol->readProductCatalog(false,true);
            } catch (\Throwable $e) {
                $this->settings->setValue(self::STAMP,(string)($now-max(0,$recheck-self::RETRY_AFTER_FAILURE)));
                throw $e;
            }
            $index=TrendyolPublishReceipt::index($approved,$unapproved);
        } elseif ($expiredNeed) {
            // Süresi dolmuş satırlar bu turda "bekliyor" kalır; bir sonraki tam okumada çözülür.
            $result['catalog_deferred']=true;
        }
        $identityChecks=0;
        foreach ($rows as $row) {
            $expired=TrendyolPublishReceipt::expired($row);
            $batch=substr($row['sync_error'],strlen('Batch kontrol bekliyor: '));
            if (!$expired && !array_key_exists($batch,$receipts)) continue;
            $result['checked']++;
            $this->listings->update((int)$row['id'],['updated_at'=>date('Y-m-d H:i:s')]);
            $state=$receipts[$batch]['barcode:'.(string)$row['barcode']]
                ?? $receipts[$batch]['sku:'.(string)$row['sku']] ?? null;
            // An existing catalogue entry does not prove that a new price/stock update succeeded.
            if (!empty($row['is_listed'])) {
                if (($state['status'] ?? '') === 'SUCCESS') {
                    $this->listings->update((int)$row['id'], ['sync_error'=>null]); $result['approved']++;
                } elseif (($state['status'] ?? '') === 'FAILED') {
                    $this->listings->update((int)$row['id'], ['sync_error'=>mb_substr('Pazaryeri reddetti: '.$state['message'],0,500)]); $result['rejected']++;
                } elseif ($expired) {
                    $this->listings->update((int)$row['id'], ['sync_error'=>'Gönderim sonucu süresi dolmuş; stok/fiyat güncellemesi ayrıca doğrulanmalı.']); $result['expired']++;
                } else $result['pending']++;
                continue;
            }
            $match=$index===null ? [] : TrendyolPublishReceipt::match($row,$index);
            if (!empty($match['conflict'])) {
                // Catalogue pages can overlap during approval even when totals stay
                // constant. Confirm this barcode directly before leaving a receipt stuck.
                if ($identityChecks < 20) {
                    $identityChecks++;
                    try {
                        $direct=$this->trendyol->findProductsByBarcode((string)$row['barcode']);
                        $match=TrendyolPublishReceipt::match($row,TrendyolPublishReceipt::index(
                            $direct['approved']['content'] ?? [], $direct['unapproved']['content'] ?? []));
                    } catch (\Throwable $e) {
                        $result['errors'][]='Ürün #'.$row['product_id'].': doğrudan kimlik kontrolü başarısız: '.$e->getMessage();
                    }
                }
                if (!$match || !empty($match['conflict'])) {
                    // Keep the receipt eligible for a later check; never choose an
                    // ambiguous identity or permanently stop after a transient overlap.
                    $result['pending']++;
                    $result['errors'][]='Ürün #'.$row['product_id'].': kimlik çakışması; yeniden doğrulanacak';
                    continue;
                }
            }
            if ($match) {
                $owners=$this->db->fetchAll('SELECT DISTINCT p.id FROM products p
                    LEFT JOIN marketplace_products mp ON mp.product_id=p.id AND mp.store_id=p.store_id AND mp.marketplace_id=?
                    WHERE p.store_id=? AND (p.barcode=? OR mp.marketplace_barcode=?)',
                    [$marketplaceId,$this->tenant->currentStoreId(),$match['barcode'],$match['barcode']]);
                if ($owners && (count($owners)!==1 || (int)$owners[0]['id']!==(int)$row['product_id'])) {
                    $result['errors'][]='Ürün #'.$row['product_id'].': barkod başka yerel ürüne bağlı';
                    $this->listings->update((int)$row['id'],['sync_error'=>'Mevcut Trendyol kaydı — barkod başka yerel ürüne bağlı; eşleştirme kontrol edilmeli.']);
                    continue;
                }
                $state=TrendyolExistingListing::verified([$match['bucket']=>['content'=>[$match['content']]]],$row,$match['barcode']);
                if ($state===null) { $result['pending']++; continue; }
                if ($match['bucket']==='approved') {
                    $this->listings->update((int)$row['id'],$state+['last_synced_at'=>date('Y-m-d H:i:s')]);$result['approved']++;
                } elseif (($match['content']['status']??'')==='rejected') {
                    $this->listings->update((int)$row['id'],$state);$result['rejected']++;
                } else {
                    // Keep polling approval after the batch succeeds. Do not claim it is live.
                    $result['pending']++;
                }
                continue;
            }
            if (($state['status'] ?? '')==='FAILED') {
                $this->listings->update((int)$row['id'],['sync_error'=>mb_substr('Pazaryeri reddetti: '.$state['message'],0,500)]);$result['rejected']++;
            } elseif ($expired && $index!==null) {
                $this->listings->update((int)$row['id'],['sync_error'=>'Gönderim sonucu süresi dolmuş; ürün Trendyol kataloğunda bulunamadı. Yeniden gönderilebilir.']);$result['expired']++;
            } else $result['pending']++;
        }
        return $result;
    }
}
