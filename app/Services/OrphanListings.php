<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;
use App\Core\TenantContext;

/**
 * Panelden silinen ürünlerin pazaryerinde açık kalan ilanları.
 *
 * 16.12.2026: Ürün silinince marketplace_products satırı FK CASCADE ile gidiyor, pazaryerindeki
 * ilan ise son gönderilen stokla satışta kalıyordu. Hepsiburada'da panelde olmayan ARK26731
 * ilanına sipariş geldi ve iptal edildi. Artık ilanın anahtarları silmeden hemen önce
 * kaydedilir; stok işi bu ilanlara 0 gönderir.
 *
 * KURALLAR:
 *  - Yalnız stok gönderilir, asla fiyat. Bu yüzden yalnız stok gönderimi fiyatsız olan
 *    pazaryerlerinde çalışır (SUPPORTED).
 *  - Aynı barkod / satıcı stok kodu / pazaryeri ürün kimliği panelde yeniden canlı bir ilana
 *    bağlıysa (ürün XML'den geri geldi) ya da Trendyol stok bağlantısıyla yönetiliyorsa 0
 *    GÖNDERİLMEZ; kayıt "yerine yenisi geldi" diye kapatılır.
 *  - Hepsiburada'da sonuç gönderimde belli olur. Trendyol'da istek kuyruğa alınır; kayıt
 *    trendyol_stock_receipts 0 için kabul/onay görünce kapanır, görmezse RESEND_MINUTES
 *    sonra yeniden denenir (en fazla MAX_ATTEMPTS).
 */
final class OrphanListings
{
    public const SUPPORTED = ['trendyol', 'hepsiburada'];
    public const RESEND_MINUTES = 60;
    public const MAX_ATTEMPTS = 5;
    private const LIMIT = 2000;
    private const SUPERSEDED = 'Panelde yeniden ilan var; 0 gönderilmedi';

    /**
     * database/migrations/20261216_marketplace_orphan_listings.sql ile aynı tablo. Canlıda migration
     * phpMyAdmin'den elle uygulanıyordu; tablo yoksa ilk kullanımda kendisi oluşturulur.
     */
    public const TABLE_SQL = "CREATE TABLE IF NOT EXISTS `marketplace_orphan_listings` (
        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        `store_id` INT UNSIGNED NOT NULL,
        `marketplace_id` INT UNSIGNED NOT NULL,
        `barcode` VARCHAR(100) NOT NULL DEFAULT '',
        `marketplace_sku` VARCHAR(200) NOT NULL DEFAULT '',
        `marketplace_product_id` VARCHAR(200) NOT NULL DEFAULT '',
        `product_sku` VARCHAR(200) NOT NULL DEFAULT '',
        `last_stock_sent` INT NULL,
        `source` VARCHAR(20) NOT NULL DEFAULT 'deleted',
        `detected_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `sent_at` DATETIME NULL,
        `zeroed_at` DATETIME NULL,
        `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
        `last_error` VARCHAR(500) NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_orphan_listing` (`store_id`, `marketplace_id`, `barcode`, `marketplace_sku`(150), `marketplace_product_id`(100)),
        KEY `ix_orphan_pending` (`store_id`, `marketplace_id`, `zeroed_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    /**
     * CREATE TABLE açık işlemi sessizce onaylar (implicit commit); işlem içindeyken kurulmaz,
     * çağıran hatayı görür. Stok işi işlem dışında çalışır ve tabloyu ilk turda kurar.
     */
    public static function ensureTable(Database $db): bool
    {
        if ($db->getConnection()->inTransaction()) return false;
        $db->query(self::TABLE_SQL);
        return true;
    }

    private static function missingTable(\PDOException $e): bool
    {
        return $e->getCode() === '42S02' && str_contains($e->getMessage(), 'marketplace_orphan_listings');
    }

    public function __construct(private readonly Database $db, private readonly TenantContext $tenant) {}

    /**
     * Silmeden ÖNCE çağrılır: ürünlerin (ya da bir XML profilinin bütün ürünlerinin) pazaryeri
     * ilanlarını kaydeder. Aynı ilan yeniden silinirse kaydı baştan açılır.
     *
     * @param array<int, int|string> $productIds
     */
    public static function capture(Database $db, int $storeId, array $productIds = [], ?int $xmlProfileId = null): int
    {
        try {
            return self::captureOnce($db, $storeId, $productIds, $xmlProfileId);
        } catch (\PDOException $e) {
            if (!self::missingTable($e) || !self::ensureTable($db)) throw $e;
            return self::captureOnce($db, $storeId, $productIds, $xmlProfileId);
        }
    }

    private static function captureOnce(Database $db, int $storeId, array $productIds, ?int $xmlProfileId): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn(int $id): bool => $id > 0)));
        if ($ids === [] && $xmlProfileId === null) return 0;
        $where = $xmlProfileId !== null
            ? 'p.xml_profile_id = ?'
            : 'p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $params = array_merge([$storeId], $xmlProfileId !== null ? [$xmlProfileId] : $ids);
        return $db->query(
            "INSERT INTO marketplace_orphan_listings
                (store_id, marketplace_id, barcode, marketplace_sku, marketplace_product_id, product_sku, last_stock_sent, source)
             SELECT mp.store_id, mp.marketplace_id,
                    COALESCE(NULLIF(mp.marketplace_barcode, ''), p.barcode, ''),
                    COALESCE(NULLIF(mp.marketplace_sku, ''), p.sku, ''),
                    COALESCE(mp.marketplace_product_id, ''),
                    COALESCE(p.sku, ''), mp.last_stock_sent, 'deleted'
               FROM marketplace_products mp
               JOIN products p ON p.id = mp.product_id AND p.store_id = mp.store_id
              WHERE mp.store_id = ? AND {$where}
                AND (mp.is_listed = 1 OR mp.last_stock_sent > 0)
             ON DUPLICATE KEY UPDATE zeroed_at = NULL, sent_at = NULL, attempts = 0, last_error = NULL,
                    detected_at = NOW(), source = VALUES(source), last_stock_sent = VALUES(last_stock_sent)",
            $params
        )->rowCount();
    }

    /**
     * Daha önce silinmiş ürünlerin ilanlarını (tarama sonucu) kaydeder. Tarama ilanı hâlâ stoklu
     * gördüğü için kapanmış kayıt da yeniden açılır.
     *
     * @param array<int, array{barcode?:string, marketplace_sku?:string, marketplace_product_id?:string, stock?:int|null}> $listings
     */
    public function register(int $marketplaceId, array $listings, string $source = 'scan'): int
    {
        $sid = $this->tenant->currentStoreId();
        $count = 0;
        foreach ($listings as $l) {
            $count += $this->db->query(
                "INSERT INTO marketplace_orphan_listings
                    (store_id, marketplace_id, barcode, marketplace_sku, marketplace_product_id, last_stock_sent, source)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE zeroed_at = NULL, sent_at = NULL, attempts = 0, last_error = NULL,
                    last_stock_sent = VALUES(last_stock_sent)",
                [$sid, $marketplaceId, (string)($l['barcode'] ?? ''), (string)($l['marketplace_sku'] ?? ''),
                 (string)($l['marketplace_product_id'] ?? ''), isset($l['stock']) ? (int)$l['stock'] : null, $source]
            )->rowCount() > 0 ? 1 : 0;
        }
        return $count;
    }

    /**
     * Tarama: pazaryerinde stoklu görünen ama paneldeki HİÇBİR ürüne (eşleşmeli ya da değil)
     * bağlanamayan ilanlar. Eşleşme bilerek geniş tutulur — barkod, stok kodu ve pazaryeri
     * kimliği birbirleriyle de karşılaştırılır; şüphede ilan "sahipli" sayılır ve 0 gönderilmez.
     *
     * @param array<int, array{barcode?:string, marketplace_sku?:string, marketplace_product_id?:string, stock?:int|null}> $remote
     * @return array{unowned: array<int, array<string, mixed>>, owned_unlinked: int, owned: int, without_stock: int}
     */
    public function findUnowned(int $marketplaceId, array $remote): array
    {
        $sid = $this->tenant->currentStoreId();
        $norm = static fn($v): string => mb_strtolower(trim((string)$v));
        $linked = $any = [];
        foreach ($this->db->fetchAll('SELECT marketplace_sku, marketplace_barcode, marketplace_product_id FROM marketplace_products WHERE store_id = ? AND marketplace_id = ?', [$sid, $marketplaceId]) as $r) {
            foreach ($r as $v) if (($k = $norm($v)) !== '') $linked[$k] = true;
        }
        foreach ($this->db->fetchAll('SELECT sku, barcode FROM products WHERE store_id = ?', [$sid]) as $r) {
            foreach ($r as $v) if (($k = $norm($v)) !== '') $any[$k] = true;
        }
        foreach ($this->db->fetchAll('SELECT barcode, marketplace_sku FROM marketplace_stock_links WHERE store_id = ? AND marketplace_id = ?', [$sid, $marketplaceId]) as $r) {
            foreach ($r as $v) if (($k = $norm($v)) !== '') $linked[$k] = true;
        }
        $out = ['unowned' => [], 'owned_unlinked' => 0, 'owned' => 0, 'without_stock' => 0];
        foreach ($remote as $l) {
            if ((int)($l['stock'] ?? 0) <= 0) { $out['without_stock']++; continue; }
            $keys = array_filter(array_map($norm, [$l['barcode'] ?? '', $l['marketplace_sku'] ?? '', $l['marketplace_product_id'] ?? '']), static fn(string $k): bool => $k !== '');
            if ($keys === []) continue;
            $isLinked = $isAny = false;
            foreach ($keys as $k) { $isLinked = $isLinked || isset($linked[$k]); $isAny = $isAny || isset($any[$k]); }
            if ($isLinked) { $out['owned']++; continue; }
            if ($isAny) { $out['owned_unlinked']++; continue; }
            $out['unowned'][] = $l;
        }
        return $out;
    }

    /**
     * 0 gönderilecek ilanlar. Önce Trendyol makbuzlarını işler ve yerine yenisi gelenleri kapatır.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pending(int $marketplaceId, string $slug): array
    {
        if (!in_array($slug, self::SUPPORTED, true)) return [];
        try {
            return $this->pendingRows($marketplaceId, $slug);
        } catch (\PDOException $e) {
            if (!self::missingTable($e) || !self::ensureTable($this->db)) throw $e;
            return [];   // Yeni tablo boştur; gönderilecek bir şey yok.
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function pendingRows(int $marketplaceId, string $slug): array
    {
        $sid = $this->tenant->currentStoreId();

        if ($slug === 'trendyol') {
            $this->db->query(
                "UPDATE marketplace_orphan_listings o
                   JOIN trendyol_stock_receipts r ON r.store_id = o.store_id AND r.barcode = o.barcode COLLATE utf8mb4_bin
                    SET o.zeroed_at = NOW(), o.last_error = NULL
                  WHERE o.store_id = ? AND o.marketplace_id = ? AND o.zeroed_at IS NULL AND o.sent_at IS NOT NULL
                    AND r.quantity = 0 AND r.status IN ('accepted', 'confirmed')",
                [$sid, $marketplaceId]
            );
        }

        // Her koşul ayrı alt sorguda: kendi dizinini kullanır (mp: store+barkod, store+stok kodu,
        // pazaryeri ürün kimliği; products: barkod, store+sku). Tek alt sorguda OR'lanınca dizin
        // kullanılamıyor, açık kayıt başına mağazanın bütün ilanları taranıyordu.
        $live = "(o.barcode <> '' AND EXISTS (SELECT 1 FROM marketplace_products mp
                    WHERE mp.store_id = o.store_id AND mp.marketplace_barcode = o.barcode AND mp.marketplace_id = o.marketplace_id))
              OR (o.barcode <> '' AND EXISTS (SELECT 1 FROM products p JOIN marketplace_products mp ON mp.product_id = p.id
                    WHERE p.barcode = o.barcode AND p.store_id = o.store_id AND mp.marketplace_id = o.marketplace_id))
              OR (o.marketplace_sku <> '' AND EXISTS (SELECT 1 FROM marketplace_products mp
                    WHERE mp.store_id = o.store_id AND mp.marketplace_sku = o.marketplace_sku AND mp.marketplace_id = o.marketplace_id))
              OR (o.marketplace_sku <> '' AND EXISTS (SELECT 1 FROM products p JOIN marketplace_products mp ON mp.product_id = p.id
                    WHERE p.store_id = o.store_id AND p.sku = o.marketplace_sku AND mp.marketplace_id = o.marketplace_id))
";
        if ($slug === 'trendyol') {
            $live .= " OR EXISTS (SELECT 1 FROM marketplace_stock_links l
                                   WHERE l.store_id = o.store_id AND l.marketplace_id = o.marketplace_id
                                     AND l.barcode = o.barcode COLLATE utf8mb4_bin)";
        }
        $this->db->query(
            "UPDATE marketplace_orphan_listings o SET o.zeroed_at = NOW(), o.last_error = ?
              WHERE o.store_id = ? AND o.marketplace_id = ? AND o.zeroed_at IS NULL AND ({$live})",
            [self::SUPERSEDED, $sid, $marketplaceId]
        );
        $this->supersedeByRemoteId($sid, $marketplaceId);

        return $this->db->fetchAll(
            "SELECT o.* FROM marketplace_orphan_listings o
              WHERE o.store_id = ? AND o.marketplace_id = ? AND o.zeroed_at IS NULL AND o.attempts < ?
                AND (o.sent_at IS NULL OR o.sent_at < NOW() - INTERVAL " . self::RESEND_MINUTES . " MINUTE)
                AND (o.barcode <> '' OR o.marketplace_sku <> '' OR o.marketplace_product_id <> '')
              ORDER BY o.id LIMIT " . self::LIMIT,
            [$sid, $marketplaceId, self::MAX_ATTEMPTS]
        );
    }

    /**
     * Pazaryeri ürün kimliği (HB SKU) dizinli olmayabilir: kayıt başına değil, açık kayıtların
     * kimlikleri tek sorguyla (en fazla bir mağaza taraması) aranır.
     */
    private function supersedeByRemoteId(int $sid, int $marketplaceId): void
    {
        $open = $this->db->fetchAll(
            "SELECT id, marketplace_product_id FROM marketplace_orphan_listings
              WHERE store_id = ? AND marketplace_id = ? AND zeroed_at IS NULL AND marketplace_product_id <> ''",
            [$sid, $marketplaceId]
        );
        if ($open === []) return;
        $live = [];
        foreach (array_chunk(array_values(array_unique(array_column($open, 'marketplace_product_id'))), 500) as $chunk) {
            foreach ($this->db->fetchAll(
                'SELECT marketplace_product_id FROM marketplace_products WHERE store_id = ? AND marketplace_id = ? AND marketplace_product_id IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')',
                array_merge([$sid, $marketplaceId], $chunk)
            ) as $row) $live[mb_strtolower((string)$row['marketplace_product_id'])] = true;
        }
        $ids = [];
        foreach ($open as $row) if (isset($live[mb_strtolower((string)$row['marketplace_product_id'])])) $ids[] = (int)$row['id'];
        if ($ids !== []) $this->update($ids, 'zeroed_at = NOW(), last_error = ?', [self::SUPERSEDED]);
    }

    /** StockSyncService'in gönderim kalemi: yalnız stok 0. */
    public static function item(array $row): array
    {
        $remoteId = (string)$row['marketplace_product_id'];
        return ['id' => $remoteId, 'marketplace_product_id' => $remoteId, 'hbSku' => $remoteId,
                'sku' => (string)$row['marketplace_sku'], 'barcode' => (string)$row['barcode'], 'quantity' => 0];
    }

    /** @param array<int, int> $ids */
    public function markSent(array $ids, ?string $error = null): void
    {
        $this->update($ids, 'sent_at = NOW(), attempts = attempts + 1, last_error = ?', [$error === null ? null : mb_substr($error, 0, 500)]);
    }

    /** @param array<int, int> $ids */
    public function markZeroed(array $ids): void
    {
        $this->update($ids, 'sent_at = NOW(), attempts = attempts + 1, zeroed_at = NOW(), last_error = NULL', []);
    }

    /** @return array{open:int, zeroed:int, gave_up:int} */
    public function summary(int $marketplaceId): array
    {
        $row = $this->db->fetchOne(
            'SELECT SUM(zeroed_at IS NULL AND attempts < ?) AS open_count, SUM(zeroed_at IS NOT NULL) AS zeroed,
                    SUM(zeroed_at IS NULL AND attempts >= ?) AS gave_up
               FROM marketplace_orphan_listings WHERE store_id = ? AND marketplace_id = ?',
            [self::MAX_ATTEMPTS, self::MAX_ATTEMPTS, $this->tenant->currentStoreId(), $marketplaceId]
        ) ?: [];
        return ['open' => (int)($row['open_count'] ?? 0), 'zeroed' => (int)($row['zeroed'] ?? 0), 'gave_up' => (int)($row['gave_up'] ?? 0)];
    }

    private function update(array $ids, string $set, array $params): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->db->query(
                "UPDATE marketplace_orphan_listings SET {$set} WHERE store_id = ? AND id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')',
                array_merge($params, [$this->tenant->currentStoreId()], $chunk)
            );
        }
    }
}
