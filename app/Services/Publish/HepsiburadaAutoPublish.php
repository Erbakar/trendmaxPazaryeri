<?php
declare(strict_types=1);
namespace App\Services\Publish;

use App\Core\{Database,TenantContext};
use App\Models\{Marketplace,StoreSetting};
use App\Services\{EntitlementService,ProductPublishService};

/**
 * Trendyol'da satışta olup Hepsiburada'ya hiç gitmemiş ürünleri küçük partilerle Hepsiburada'ya gönderir.
 *
 * 05.12.2026: Trendyol'a yeni ürünü katalog denetimi otomatik gönderiyor, Hepsiburada'ya ise yalnız elle
 * yapılan toplu gönderim gönderiyordu. Bu yüzden TY 15.723 / HB 12.187 ilan farkı açılmıştı; 1.415 ürün
 * Hepsiburada'ya hiç gönderilmemişti. Bu iş paneldeki "Yalnız Trendyol'da satışta olanlar, Hepsiburada'ya
 * henüz gitmemiş" toplu gönderimiyle aynı gönderim yolunu (ProductPublishService::publishProducts) kullanır.
 *
 * Seçim kuralları:
 *  - Ürün Trendyol'da satışta (Trendyol kalite kontrolünden geçmiş).
 *  - Gönderilecek stok > 0: stoksuz ürün yeni ilan olarak açılmaz.
 *  - Hepsiburada'da satışta ya da sonucu beklenen bir kaydı yok.
 *  - Daha önce hata aldıysa (eksik özellik, red) RETRY saat geçmeden yeniden denenmez.
 *  - Hiç denenmemiş ürünler önce.
 *
 * Yük: mağaza başına en fazla INTERVAL dakikada bir, en fazla LIMIT ürün. Yalnız
 * HB_AUTO_PUBLISH_STORES içinde yazan mağazalarda çalışır (varsayılan: hiçbiri).
 */
final class HepsiburadaAutoPublish
{
    public const INTERVAL_MINUTES = 180;
    public const LIMIT = 100;
    public const RETRY_HOURS = 72;
    public const CHUNK = 50;
    public const STAMP = 'hb_auto_publish_at';

    public function __construct(private readonly Database $db, private readonly TenantContext $tenant,
        private readonly StoreSetting $settings, private readonly Marketplace $marketplaces,
        private readonly EntitlementService $entitlements, private readonly ProductPublishService $publish) {}

    private static function envInt(string $key, int $default, int $min): int
    {
        $value = function_exists('env') ? env($key, null) : null;
        if ($value === null || $value === '' || !is_numeric($value)) return $default;
        return max($min, (int)$value);
    }

    /** @return list<int> HB_AUTO_PUBLISH_STORES="14" ya da "1,14" */
    public static function stores(?string $raw = null): array
    {
        $raw ??= function_exists('env') ? (string)(env('HB_AUTO_PUBLISH_STORES', '') ?? '') : '';
        $ids = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $part) {
            if (ctype_digit($part) && (int)$part > 0) $ids[(int)$part] = (int)$part;
        }
        return array_values($ids);
    }

    public static function intervalSeconds(): int { return self::envInt('HB_AUTO_PUBLISH_MINUTES', self::INTERVAL_MINUTES, 15) * 60; }
    public static function limit(): int { return min(500, self::envInt('HB_AUTO_PUBLISH_LIMIT', self::LIMIT, 1)); }
    public static function retryHours(): int { return self::envInt('HB_AUTO_PUBLISH_RETRY_HOURS', self::RETRY_HOURS, 1); }

    public static function due(int $lastRunAt, int $now, int $interval): bool
    {
        return $lastRunAt <= 0 || $lastRunAt > $now || $now - $lastRunAt >= $interval;
    }

    /** Ürün seçimi (parametreler: store, ty, hb, retryHours, limit sırasıyla adlı). */
    public const CANDIDATES_SQL = "SELECT p.id
          FROM products p
          JOIN marketplace_products ty ON ty.store_id = p.store_id AND ty.product_id = p.id
               AND ty.marketplace_id = :ty AND ty.is_listed = 1
          LEFT JOIN marketplace_products hb ON hb.store_id = p.store_id AND hb.product_id = p.id
               AND hb.marketplace_id = :hb
         WHERE p.store_id = :store AND p.is_active = 1 AND COALESCE(p.is_archived, 0) = 0
           AND NOT (p.xml_profile_id IS NOT NULL AND p.missing_stock = 1)
           AND p.stock_qty - GREATEST(0, COALESCE(hb.stock_offset, 0)) > 0
           AND NOT EXISTS (SELECT 1 FROM products c WHERE c.store_id = p.store_id AND c.parent_id = p.id AND c.is_archived = 0)
           AND (hb.id IS NULL OR (
                COALESCE(hb.is_listed, 0) = 0
                AND COALESCE(hb.is_active, 1) = 1
                AND COALESCE(hb.sync_error, '') NOT LIKE 'Batch kontrol bekliyor%'
                AND (hb.sync_error IS NULL OR hb.sync_error = ''
                     OR COALESCE(hb.last_synced_at, hb.updated_at) < NOW() - INTERVAL :retry HOUR)))
         ORDER BY (hb.id IS NULL) DESC, COALESCE(hb.last_synced_at, hb.updated_at) ASC, p.id ASC
         LIMIT :lim";

    /** @return array<string,mixed> */
    /** @param bool $dry yalnız sayar: hiçbir şey göndermez, damga yazmaz. */
    public function tick(float $deadline, bool $force = false, bool $dry = false): array
    {
        $store = $this->tenant->currentStoreId();
        if (!$dry && !in_array($store, self::stores(), true)) return ['skipped' => 'not_enabled'];
        $now = time();
        if (!$force && !$dry && !self::due((int)$this->settings->getValue(self::STAMP, '0'), $now, self::intervalSeconds())) {
            return ['skipped' => 'not_due'];
        }
        $ty = $this->marketplaces->findBySlug('trendyol');
        $hb = $this->marketplaces->findBySlug('hepsiburada');
        if (!$ty || !$hb || empty($hb['is_active']) || !$this->entitlements->canAccessMarketplace((int)$hb['id'])
            || !$this->entitlements->canAccessModule('products')) {
            return ['skipped' => 'no_hepsiburada'];
        }
        $sql = str_replace([':retry', ':lim'], [(string)self::retryHours(), (string)($dry ? 100000 : self::limit())], self::CANDIDATES_SQL);
        $ids = array_map(static fn(array $r): int => (int)$r['id'],
            $this->db->fetchAll($sql, ['ty' => (int)$ty['id'], 'hb' => (int)$hb['id'], 'store' => $store]));

        if ($dry) {
            // Deneme: sınırsız sayar; bir turda gidecek olan yine LIMIT kadardır.
            $never = $ids === [] ? 0 : (int)($this->db->fetchOne('SELECT COUNT(*) n FROM marketplace_products WHERE store_id=? AND marketplace_id=? AND product_id IN ('
                .implode(',', $ids).')', [$store, (int)$hb['id']])['n'] ?? 0);
            return ['dry' => true, 'candidates' => count($ids), 'never_tried' => count($ids) - $never, 'retry' => $never,
                'per_run' => self::limit(), 'sample' => array_slice($ids, 0, 10)];
        }
        // Damga gönderimden önce yazılır: gönderim yarıda kesilse de bir sonraki deneme aralık kadar bekler.
        $this->settings->setValue(self::STAMP, (string)$now);

        $out = ['candidates' => count($ids), 'sent' => 0, 'success' => 0, 'processing' => 0, 'failed' => 0,
            'skipped' => 0, 'errors' => []];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            if (microtime(true) > $deadline) { $out['stopped'] = 'deadline'; break; }
            $result = $this->publish->publishProducts($chunk, (int)$hb['id']);
            $out['sent'] += count($chunk);
            foreach (['success', 'processing', 'failed', 'skipped'] as $k) $out[$k] += (int)($result[$k] ?? 0);
            foreach ((array)($result['errors'] ?? []) as $error) {
                if (count($out['errors']) >= 5) break;
                $out['errors'][] = mb_substr((string)(is_array($error) ? ($error['error'] ?? '') : $error), 0, 160);
            }
        }
        return $out;
    }
}
