<?php
declare(strict_types=1);

use App\Services\Sync\StockSyncService;
use PHPUnit\Framework\TestCase;

/**
 * 01.12.2026: 22 bin kalemlik Hepsiburada stok gönderiminde birkaç parça hata alınca hiçbir kayıt
 * "gönderildi" diye damgalanmadı; aynı 22 bin stok her 16 dakikada yeniden gönderildi.
 * Artık her parça kendi sonucuyla damgalanır.
 */
final class StockSyncChunkStampTest extends TestCase
{
    public function testCleanChunkIsStampedEvenWhenAnotherChunkFailed(): void
    {
        $keys = ['B1|S1|H1', 'B2|S2|H2'];
        self::assertSame($keys, StockSyncService::confirmedKeys(['success' => 2, 'failed' => 0, 'errors' => []], $keys, []));
    }

    public function testChunkThatWasNotAcceptedIsNeverStamped(): void
    {
        $keys = ['B1|S1|H1', 'B2|S2|H2'];
        self::assertSame([], StockSyncService::confirmedKeys(['success' => 0, 'failed' => 2, 'errors' => [['error' => 'zaman aşımı']]], $keys, []));
    }

    public function testPartialChunkWithoutItemDetailStampsNothing(): void
    {
        // Hangi kalemin hatalı olduğu bilinmiyorsa hiçbiri damgalanmaz: stok pazaryerinde eski kalmasın.
        $keys = ['B1|S1|H1', 'B2|S2|H2'];
        self::assertSame([], StockSyncService::confirmedKeys(['success' => 1, 'failed' => 1, 'errors' => [['error' => 'bilinmiyor']]], $keys, []));
    }

    public function testPartialChunkStampsOnlyItemsNotReportedAsFailed(): void
    {
        $keys = ['B1|S1|H1', 'B2|S2|H2', 'B3|S3|H3'];
        self::assertSame(['B1|S1|H1', 'B3|S3|H3'],
            StockSyncService::confirmedKeys(['success' => 2, 'failed' => 1, 'errors' => [['merchantSku' => 's2']]], $keys, ['s2']));
    }

    public function testChunkRejectedForTooManyRequestsIsRetried(): void
    {
        // 01.12.2026: 23 parçanın 7'si üç denemede de 429 aldı; 7.000 stok bir tur gecikti.
        $rejected = ['success' => 0, 'failed' => 1000, 'errors' => [['error' => \App\Services\Marketplace\AbstractMarketplace::RATE_LIMIT_ERROR]]];
        self::assertTrue(StockSyncService::isRateLimited($rejected));
    }

    public function testOtherFailuresAndAcceptedChunksAreNotRetried(): void
    {
        self::assertFalse(StockSyncService::isRateLimited(['success' => 0, 'failed' => 1000, 'errors' => [['error' => 'API hatası (400): geçersiz']]]));
        self::assertFalse(StockSyncService::isRateLimited(['success' => 1000, 'failed' => 0, 'errors' => []]));
        // Kısmen kabul edilen parça yeniden gönderilmez: kabul edilen kalemler iki kez gitmesin.
        self::assertFalse(StockSyncService::isRateLimited(['success' => 400, 'failed' => 600, 'errors' => [['error' => 'HTTP 429']]]));
    }
}
