<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\TenantContext;

/**
 * Trendyol ilan listesinin son okumasını kısa süre saklar.
 *
 * 04.12.2026: Her stok ve fiyat işi mağazanın bütün ilan listesini (mağaza 14'te ~330 sayfa)
 * Trendyol'dan yeniden okuyordu. Stok işi ortalama 297 sn, fiyat işi 395 sn sürüyor, ikisi de
 * çoğunlukla hiçbir şey göndermeden bitiyordu; üst üste binen işler hosting'in CPU sınırını
 * aşıp panelde 503'e yol açtı.
 *
 * Okuma artık en fazla MAX_AGE saniyede bir yapılır (TRENDYOL_CATALOG_MAX_AGE_MINUTES ile
 * değiştirilebilir). Aradaki işler son okumanın sonucunu (engelli barkodlar, onaylı ilanların
 * fiyatı) kullanır. Trendyol'a gönderilen ama henüz katalogda görülmeyen değişiklikler
 * damgalanmadığı için aradaki işlerde yeniden gönderilir; doğrulama bir sonraki okumada olur.
 * Elle başlatılan senkron her zaman taze okur.
 */
final class TrendyolCatalogSnapshot
{
    public const MAX_AGE = 3600;

    /** @var \Closure(): array */
    private \Closure $read;
    private string $directory;
    /** @var \Closure(): int */
    private \Closure $clock;
    private int $maxAge;

    public function __construct(TrendyolListingReconciler $reconciler, private readonly TenantContext $tenant)
    {
        $this->read = static fn(): array => $reconciler->run(true, true);
        $this->directory = BASE_PATH . '/storage/cache';
        $this->clock = static fn(): int => time();
        $this->maxAge = self::configuredMaxAge();
    }

    /** Test kurulumu: okuma, klasör ve saat dışarıdan verilir. */
    public static function forTest(callable $read, TenantContext $tenant, string $directory, callable $clock, int $maxAge = self::MAX_AGE): self
    {
        $snapshot = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $snapshot->tenant = $tenant;
        $snapshot->read = \Closure::fromCallable($read);
        $snapshot->directory = $directory;
        $snapshot->clock = \Closure::fromCallable($clock);
        $snapshot->maxAge = $maxAge;
        return $snapshot;
    }

    public static function configuredMaxAge(): int
    {
        $minutes = function_exists('env') ? env('TRENDYOL_CATALOG_MAX_AGE_MINUTES', null) : null;
        if ($minutes === null || $minutes === '' || !is_numeric($minutes)) return self::MAX_AGE;
        return max(0, (int)$minutes) * 60;
    }

    /**
     * Mutabakat sonucu (TrendyolListingReconciler::run(true, true) biçiminde) ve
     * 'snapshot_age' (saniye; 0 = bu çağrıda okundu).
     */
    public function get(bool $fresh = false): array
    {
        $file = $this->directory . '/trendyol-catalog-' . $this->tenant->currentStoreId() . '.json';
        if (!$fresh && ($cached = $this->load($file)) !== null) return $cached;

        // Aynı mağazanın stok ve fiyat işi aynı anda eskimiş kayıt görürse ikisi birden
        // okumasın: ikincisi bekler, sonra birincinin yazdığını kullanır.
        if (!is_dir($this->directory)) @mkdir($this->directory, 0775, true);
        $lock = fopen($file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if ($lock !== false) fclose($lock);
            return ($this->read)() + ['snapshot_age' => 0];
        }
        try {
            if (!$fresh && ($cached = $this->load($file)) !== null) return $cached;
            $startedAt = ($this->clock)();
            $result = ($this->read)();
            $this->save($file, $startedAt, $result);
            return $result + ['snapshot_age' => 0];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function load(string $file): ?array
    {
        if ($this->maxAge <= 0 || !is_file($file)) return null;
        $data = json_decode((string)@file_get_contents($file), true);
        if (!is_array($data) || !isset($data['read_at'], $data['store'], $data['result']) || !is_array($data['result'])) return null;
        if ((int)$data['store'] !== $this->tenant->currentStoreId()) return null;
        $age = ($this->clock)() - (int)$data['read_at'];
        if ($age < 0 || $age >= $this->maxAge) return null;
        foreach (['approved_inventory', 'blocked_barcodes'] as $key) if (!isset($data['result'][$key]) || !is_array($data['result'][$key])) return null;
        return $data['result'] + ['snapshot_age' => $age];
    }

    private function save(string $file, int $readAt, array $result): void
    {
        $json = json_encode(['read_at' => $readAt, 'store' => $this->tenant->currentStoreId(), 'result' => $result], JSON_UNESCAPED_UNICODE);
        if ($json === false) return;
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $json) === false || !@rename($tmp, $file)) @unlink($tmp);
    }
}
