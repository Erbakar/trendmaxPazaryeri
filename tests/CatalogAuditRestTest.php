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
}
