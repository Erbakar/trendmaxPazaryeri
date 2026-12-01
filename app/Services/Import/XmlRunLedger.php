<?php
declare(strict_types=1);

namespace App\Services\Import;

/**
 * Bir XML koşumunda görülen stok kodlarının ve eşleşen ürünlerin kaydı.
 *
 * İki hatayı önler (30.11.2026 canlı verisinde görüldü):
 *  - Aynı stok kodu XML'de iki kez geçince (975 kod) ikinci satır birincinin üzerine
 *    yazıyor, ürünün adı ve fiyatı her saat iki tedarikçi arasında gidip geliyordu.
 *    Artık ilk satır geçerlidir; sonraki satırlar atlanır ve sayılır.
 *  - "XML'den kaldırılan" ürünler stok kodu metniyle aranıyordu; veritabanı ise kodları
 *    harf ve aksan duyarsız eşleştirir ("Avn-TopaçSet" = "Avn-TopacSet"). Ürün önce
 *    güncelleniyor, sonra "XML'de yok" sayılıp stoğu sıfırlanıyordu. Artık veritabanının
 *    eşleştirdiği ürün kimliği esas alınır.
 */
final class XmlRunLedger
{
    /** @var array<string, true> */
    private array $skus = [];
    /** @var array<int, true> */
    private array $productIds = [];
    private int $duplicates = 0;
    /** @var list<string> */
    private array $duplicateSamples = [];

    /** Stok kodunu bu koşumda ilk kez görüyorsak true; tekrar ise false (satır atlanmalı). */
    public function claim(string $sku): bool
    {
        $key = mb_strtolower(trim($sku));
        if (isset($this->skus[$key])) {
            $this->duplicates++;
            if (count($this->duplicateSamples) < 20) {
                $this->duplicateSamples[] = $sku;
            }
            return false;
        }
        $this->skus[$key] = true;
        return true;
    }

    /** XML satırının yazıldığı (ya da zaten güncel bulduğu) panel ürünü. */
    public function matched(int $productId): void
    {
        $this->productIds[$productId] = true;
    }

    public function isMatched(int $productId): bool
    {
        return isset($this->productIds[$productId]);
    }

    public function isEmpty(): bool
    {
        return $this->productIds === [];
    }

    public function duplicates(): int
    {
        return $this->duplicates;
    }

    /** @return list<string> */
    public function duplicateSamples(): array
    {
        return $this->duplicateSamples;
    }
}
