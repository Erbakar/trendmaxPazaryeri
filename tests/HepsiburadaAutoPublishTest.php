<?php
declare(strict_types=1);

use App\Services\Publish\HepsiburadaAutoPublish;
use PHPUnit\Framework\TestCase;

final class HepsiburadaAutoPublishTest extends TestCase
{
    public function testStoresAreOptIn(): void
    {
        self::assertSame([], HepsiburadaAutoPublish::stores(''));
        self::assertSame([14], HepsiburadaAutoPublish::stores('14'));
        self::assertSame([1, 14], HepsiburadaAutoPublish::stores(' 1, 14;14 '));
        self::assertSame([14], HepsiburadaAutoPublish::stores('abc,0,-3,14'));
    }

    public function testRunsAtMostOncePerInterval(): void
    {
        $now = 1_800_000_000;
        self::assertTrue(HepsiburadaAutoPublish::due(0, $now, 10800));
        self::assertFalse(HepsiburadaAutoPublish::due($now - 10799, $now, 10800));
        self::assertTrue(HepsiburadaAutoPublish::due($now - 10800, $now, 10800));
        // Saat geri giderse (gelecekteki damga) iş takılı kalmaz.
        self::assertTrue(HepsiburadaAutoPublish::due($now + 60, $now, 10800));
    }

    public function testDefaultsAreLight(): void
    {
        self::assertSame(180, HepsiburadaAutoPublish::INTERVAL_MINUTES);
        self::assertSame(100, HepsiburadaAutoPublish::LIMIT);
        self::assertSame(72, HepsiburadaAutoPublish::RETRY_HOURS);
    }

    public function testSelectionNeverPicksStocklessOrAlreadySentProducts(): void
    {
        $sql = HepsiburadaAutoPublish::CANDIDATES_SQL;
        self::assertStringContainsString('ty.is_listed = 1', $sql);
        self::assertStringContainsString('p.stock_qty - GREATEST(0, COALESCE(hb.stock_offset, 0)) > 0', $sql);
        self::assertStringContainsString('p.missing_stock = 1', $sql);
        self::assertStringContainsString("NOT LIKE 'Batch kontrol bekliyor%'", $sql);
        self::assertStringContainsString('COALESCE(hb.is_listed, 0) = 0', $sql);
        self::assertStringContainsString('COALESCE(hb.is_active, 1) = 1', $sql);
        self::assertStringContainsString('ORDER BY (hb.id IS NULL) DESC', $sql);
    }
}
