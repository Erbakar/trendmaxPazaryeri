<?php
declare(strict_types=1);
use App\Core\TenantContext;
use App\Models\PriceRule;
use App\Services\TrendyolCatalogSnapshot;
use PHPUnit\Framework\TestCase;

final class TrendyolCatalogSnapshotTest extends TestCase
{
    private string $dir;
    private int $now = 1_000_000;
    private int $reads = 0;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ty-snapshot-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) unlink($file);
        rmdir($this->dir);
    }

    private function snapshot(int $store, int $maxAge = 3600): TrendyolCatalogSnapshot
    {
        $tenant = new TenantContext();
        $tenant->setStoreId($store);
        return TrendyolCatalogSnapshot::forTest(function (): array {
            $this->reads++;
            return ['approved_inventory' => [['barcode' => '8690000000017', 'price' => 99.9]],
                'blocked_barcodes' => ['8690000000024' => 'Engelli ilan'], 'read' => $this->reads];
        }, $tenant, $this->dir, fn(): int => $this->now, $maxAge);
    }

    public function testReusesARecentReadAndRefreshesAfterMaxAge(): void
    {
        $first = $this->snapshot(14)->get();
        self::assertSame(1, $this->reads);
        self::assertSame(0, $first['snapshot_age']);

        $this->now += 3599;
        $cached = $this->snapshot(14)->get();
        self::assertSame(1, $this->reads, 'Within max age the catalogue must not be read again.');
        self::assertSame(3599, $cached['snapshot_age']);
        self::assertSame(99.9, $cached['approved_inventory'][0]['price']);
        self::assertTrue(isset($cached['blocked_barcodes']['8690000000024']), 'Numeric barcodes keep working as keys.');

        $this->now += 1;
        self::assertSame(2, $this->snapshot(14)->get()['read']);
    }

    public function testManualSyncAlwaysReadsFresh(): void
    {
        $this->snapshot(14)->get();
        $this->snapshot(14)->get(true);
        self::assertSame(2, $this->reads);
    }

    public function testStoresDoNotShareSnapshots(): void
    {
        $this->snapshot(1)->get();
        $this->snapshot(14)->get();
        self::assertSame(2, $this->reads);
    }

    public function testCorruptOrIncompleteFilesAreIgnored(): void
    {
        file_put_contents($this->dir . '/trendyol-catalog-14.json', '{"read_at":' . $this->now . ',"store":14,"result":{"blocked_barcodes":[]}}');
        $this->snapshot(14)->get();
        self::assertSame(1, $this->reads);
        file_put_contents($this->dir . '/trendyol-catalog-14.json', 'not json');
        $this->snapshot(14)->get();
        self::assertSame(2, $this->reads);
    }

    public function testZeroMaxAgeDisablesTheCache(): void
    {
        $this->snapshot(14, 0)->get();
        $this->snapshot(14, 0)->get();
        self::assertSame(2, $this->reads);
    }

    public function testFailedReadIsNotCached(): void
    {
        $tenant = new TenantContext();
        $tenant->setStoreId(14);
        $failing = TrendyolCatalogSnapshot::forTest(static fn(): array => throw new RuntimeException('timeout'), $tenant, $this->dir, fn(): int => $this->now);
        try { $failing->get(); self::fail('Expected the read error.'); } catch (RuntimeException) {}
        $this->snapshot(14)->get();
        self::assertSame(1, $this->reads);
    }

    public function testPickBestFollowsFindBestRuleOrder(): void
    {
        $rules = [
            ['id' => 1, 'apply_to' => 'all', 'reference_id' => null, 'priority' => 1, 'is_active' => 1],
            ['id' => 2, 'apply_to' => 'category', 'reference_id' => 7, 'priority' => 1, 'is_active' => 1],
            ['id' => 3, 'apply_to' => 'product', 'reference_id' => 42, 'priority' => 5, 'is_active' => 1],
            ['id' => 4, 'apply_to' => 'product', 'reference_id' => 42, 'priority' => 9, 'is_active' => 1],
            ['id' => 5, 'apply_to' => 'category', 'reference_id' => 8, 'priority' => 2, 'is_active' => 1],
        ];
        self::assertSame(3, PriceRule::pickBest($rules, 42, 7)['id']);
        self::assertSame(2, PriceRule::pickBest($rules, 43, 7)['id']);
        self::assertSame(5, PriceRule::pickBest($rules, 43, 8)['id']);
        self::assertSame(1, PriceRule::pickBest($rules, 43, null)['id']);
        self::assertSame(1, PriceRule::pickBest($rules, 43, 99)['id']);
        self::assertFalse(PriceRule::pickBest([], 43, 7));
        self::assertFalse(PriceRule::pickBest([['id' => 9, 'apply_to' => 'category', 'reference_id' => 7, 'is_active' => 1]], 43, null));
    }
}
