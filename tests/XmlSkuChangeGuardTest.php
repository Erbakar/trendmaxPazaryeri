<?php
declare(strict_types=1);

use App\Services\Import\XmlSkuChangeGuard;
use PHPUnit\Framework\TestCase;

final class XmlSkuChangeGuardTest extends TestCase
{
    /** @return array<string, true> */
    private static function skus(string $prefix, int $from, int $to): array
    {
        $out = [];
        for ($i = $from; $i < $to; $i++) {
            $out[$prefix . $i] = true;
        }
        return $out;
    }

    /** @param array<string, true> $skus @return array<string, true> */
    private static function lower(array $skus): array
    {
        $out = [];
        foreach ($skus as $sku => $_) {
            $out[mb_strtolower($sku)] = true;
        }
        return $out;
    }

    public function testSupplierRenamingItsStockCodesIsBlocked(): void
    {
        // 24.11.2026: eski ARK… kodları kayboldu, aynı ürünler AZ… koduyla geldi.
        $profile = self::skus('ARK', 0, 30000);
        $feed = self::skus('AZ', 0, 35000) + self::skus('ARK', 0, 1000);
        $message = XmlSkuChangeGuard::assess($profile, $feed, self::lower($profile));
        self::assertNotNull($message);
        self::assertStringContainsString('29000', $message);
        self::assertStringContainsString('Hiçbir ürün değiştirilmedi', $message);
    }

    public function testNormalHourlyChurnIsAllowed(): void
    {
        $profile = self::skus('SKU', 0, 40000);
        // 95 ürün çıktı, 300 yeni ürün geldi — olağan tedarikçi değişimi
        $feed = self::skus('SKU', 95, 40000) + self::skus('NEW', 0, 300);
        self::assertNull(XmlSkuChangeGuard::assess($profile, $feed, self::lower($profile)));
    }

    public function testLargeAdditionWithoutLossIsAllowed(): void
    {
        $profile = self::skus('SKU', 0, 10000);
        $feed = $profile + self::skus('NEW', 0, 20000);
        self::assertNull(XmlSkuChangeGuard::assess($profile, $feed, self::lower($profile)));
    }

    public function testLargeRemovalWithoutNewCodesIsAllowed(): void
    {
        $profile = self::skus('SKU', 0, 10000);
        $feed = self::skus('SKU', 0, 4000);
        self::assertNull(XmlSkuChangeGuard::assess($profile, $feed, self::lower($profile)));
    }

    public function testFirstImportIsAllowed(): void
    {
        self::assertNull(XmlSkuChangeGuard::assess([], self::skus('SKU', 0, 50000), []));
    }

    public function testCodesKnownElsewhereInTheStoreAreNotNew(): void
    {
        // Kodlar başka profilde/elle zaten varsa mükerrer açılmaz (eşleşir) — durdurma.
        $profile = self::skus('OLD', 0, 5000);
        $feed = self::skus('Other', 0, 5000);
        $store = self::lower($profile) + self::lower($feed);
        self::assertNull(XmlSkuChangeGuard::assess($profile, $feed, $store));
    }

    public function testRunRefusesBeforeWritingWhenCodesChanged(): void
    {
        $source = file_get_contents(dirname(__DIR__) . '/app/Services/Import/XmlProfileImportService.php');
        $guard = strpos($source, 'XmlSkuChangeGuard::assess(');
        $process = strpos($source, '$result = $this->processFile(');
        self::assertNotFalse($guard);
        self::assertNotFalse($process);
        self::assertLessThan($process, $guard, 'Koruma, ürün yazılmadan önce çalışmalı.');
    }
}
