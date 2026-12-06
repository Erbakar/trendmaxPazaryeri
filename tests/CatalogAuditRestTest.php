<?php
declare(strict_types=1);

use App\Services\Catalog\CatalogAuditService;
use PHPUnit\Framework\TestCase;

final class CatalogAuditRestTest extends TestCase
{
    public function testCompletedPassRestsForTheConfiguredInterval(): void
    {
        self::assertFalse(CatalogAuditService::nextPassDue('complete', 900, 10800));
        self::assertFalse(CatalogAuditService::nextPassDue('complete', 10799, 10800));
        self::assertTrue(CatalogAuditService::nextPassDue('complete', 10800, 10800));
    }

    public function testFailedPassRetriesAfterFiveMinutes(): void
    {
        self::assertFalse(CatalogAuditService::nextPassDue('failed', 299, 10800));
        self::assertTrue(CatalogAuditService::nextPassDue('failed', 300, 10800));
    }

    public function testOldBehaviourAndUnknownElapsed(): void
    {
        self::assertTrue(CatalogAuditService::nextPassDue('complete', 900, 900));
        self::assertTrue(CatalogAuditService::nextPassDue('complete', 0, 0));
        self::assertTrue(CatalogAuditService::nextPassDue('complete', null, 10800));
    }

    public function testDefaultRestIsThreeHours(): void
    {
        self::assertSame(10800, CatalogAuditService::REST);
    }

    public function testCpuPacingKeepsShareUnderPercent(): void
    {
        self::assertSame(25, CatalogAuditService::CPU_PERCENT);
        // 10 sn CPU, 10 sn duvar: %25 için toplam 40 sn olmalı -> 30 sn bekle.
        self::assertSame(30_000_000, CatalogAuditService::pauseMicros(10.0, 10.0, 25, 60.0));
        // Pay zaten altında (2 sn CPU / 10 sn) -> beklemez.
        self::assertSame(0, CatalogAuditService::pauseMicros(2.0, 10.0, 25, 60.0));
        // Bekleme tick'in kalan süresini aşmaz.
        self::assertSame(5_000_000, CatalogAuditService::pauseMicros(10.0, 10.0, 25, 5.0));
        // 0 = eski davranış, kalan süre bitmişse beklemez.
        self::assertSame(0, CatalogAuditService::pauseMicros(10.0, 10.0, 0, 60.0));
        self::assertSame(0, CatalogAuditService::pauseMicros(10.0, 10.0, 25, -1.0));
    }
}
