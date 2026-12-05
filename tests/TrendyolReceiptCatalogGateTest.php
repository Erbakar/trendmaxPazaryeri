<?php
declare(strict_types=1);
use App\Services\TrendyolPendingPublishResolver as R;
use PHPUnit\Framework\TestCase;

final class TrendyolReceiptCatalogGateTest extends TestCase
{
    private const NOW = 2_000_000;

    public function testNothingToResolveNeverReads(): void
    {
        self::assertFalse(R::catalogDue(false, false, true, 0, self::NOW, 3600));
    }

    public function testFreshReceiptResultsAlwaysRead(): void
    {
        self::assertTrue(R::catalogDue(true, false, false, self::NOW - 10, self::NOW, 3600));
        self::assertTrue(R::catalogDue(true, true, false, self::NOW - 10, self::NOW, 3600));
    }

    public function testExpiredOnlyReadsAtMostOncePerInterval(): void
    {
        self::assertTrue(R::catalogDue(false, true, false, 0, self::NOW, 3600), 'First read is never deferred.');
        self::assertFalse(R::catalogDue(false, true, false, self::NOW - 300, self::NOW, 3600));
        self::assertFalse(R::catalogDue(false, true, false, self::NOW - 3599, self::NOW, 3600));
        self::assertTrue(R::catalogDue(false, true, false, self::NOW - 3600, self::NOW, 3600));
    }

    public function testUserPublishAndDisabledIntervalReadImmediately(): void
    {
        self::assertTrue(R::catalogDue(false, true, true, self::NOW - 60, self::NOW, 3600));
        self::assertTrue(R::catalogDue(false, true, false, self::NOW - 60, self::NOW, 0));
    }

    public function testStampInTheFutureDoesNotBlockForever(): void
    {
        self::assertTrue(R::catalogDue(false, true, false, self::NOW + 600, self::NOW, 3600));
    }
}
