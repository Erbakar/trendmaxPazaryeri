<?php
declare(strict_types=1);

namespace App\Services\Import;

/**
 * Tedarikçi stok kodlarını toplu değiştirdiğinde XML içe aktarımı durdurur.
 *
 * Ürünler (mağaza, stok kodu) ile eşleştiği için kodların değişmesi, mevcut ürünlerin
 * stoğunu sıfırlayıp aynı ürünleri yeni kayıt olarak açar: ilanlar eski kayıtlarda
 * kalır, yeni kayıtlar pazaryerine bağlı olmaz. 24.11.2026'da bir koşum bu şekilde
 * 35.708 mükerrer ürün açtı. Böyle bir değişiklik ancak açık onayla içe aktarılır.
 */
final class XmlSkuChangeGuard
{
    /** Aşağıdaki eşiklerin hepsi aşılırsa koşum durdurulur. */
    public const MIN_MISSING = 500;
    public const MIN_NEW = 500;
    public const MIN_MISSING_RATIO = 0.2;

    /**
     * @param array<string, true> $profileSkus Bu profile bağlı mevcut ürünlerin stok kodları
     * @param array<string, true> $feedSkus    XML'deki stok kodları
     * @param array<string, true> $storeSkus   Mağazadaki tüm stok kodları (küçük harf)
     * @return string|null Durdurma gerekçesi; null ise koşum güvenli
     */
    public static function assess(array $profileSkus, array $feedSkus, array $storeSkus): ?string
    {
        if ($profileSkus === [] || $feedSkus === []) {
            return null; // ilk içe aktarım veya boş besleme: başka kontroller ele alır
        }

        $missing = 0;
        foreach ($profileSkus as $sku => $_) {
            if (!isset($feedSkus[$sku])) {
                $missing++;
            }
        }
        $new = 0;
        foreach ($feedSkus as $sku => $_) {
            if (!isset($storeSkus[mb_strtolower((string) $sku)])) {
                $new++;
            }
        }

        if ($missing < self::MIN_MISSING || $new < self::MIN_NEW
            || $missing / count($profileSkus) < self::MIN_MISSING_RATIO) {
            return null;
        }

        return sprintf(
            'XML içe aktarımı durduruldu: mevcut %d ürünün %d tanesi XML\'de yok ve XML %d yeni stok kodu getiriyor. '
            . 'Tedarikçi stok kodlarını değiştirmiş olabilir; devam edilirse aynı ürünler mükerrer açılır ve ilanlı ürünlerin stoğu sıfırlanır. '
            . 'Hiçbir ürün değiştirilmedi.',
            count($profileSkus),
            $missing,
            $new
        );
    }
}
