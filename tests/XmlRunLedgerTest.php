<?php
declare(strict_types=1);

use App\Services\Import\XmlRunLedger;
use PHPUnit\Framework\TestCase;

final class XmlRunLedgerTest extends TestCase
{
    public function testFirstRowOfARepeatedStockCodeWins(): void
    {
        // 30.11.2026: "SMR718" XML'de iki tedarikçiden iki kez geliyordu (25,20 TL ve 32,40 TL).
        $ledger = new XmlRunLedger();
        self::assertTrue($ledger->claim('SMR718'));
        self::assertFalse($ledger->claim('SMR718'));
        self::assertTrue($ledger->claim('SMR719'));
        self::assertSame(1, $ledger->duplicates());
        self::assertSame(['SMR718'], $ledger->duplicateSamples());
    }

    public function testCodesThatDifferOnlyByCaseAreTheSameProduct(): void
    {
        // Benzersiz anahtar (mağaza, stok kodu) harf duyarsızdır: ikisi aynı ürüne yazılır.
        $ledger = new XmlRunLedger();
        self::assertTrue($ledger->claim('TK0014K-Ebru-1549A'));
        self::assertFalse($ledger->claim('TK0014K-EBRU-1549A'));
        self::assertFalse($ledger->claim(' tk0014k-ebru-1549a '));
        self::assertSame(2, $ledger->duplicates());
    }

    public function testProductMatchedByTheDatabaseIsNotTreatedAsRemoved(): void
    {
        // Panelde "Avn-TopaçSet", XML'de "Avn-TopacSet": veritabanı ikisini eşleştirir (id 21408).
        // Stok sıfırlama kararı kod metnine değil, eşleşen ürün kimliğine bakar.
        $ledger = new XmlRunLedger();
        self::assertTrue($ledger->isEmpty());
        $ledger->claim('Avn-TopacSet');
        $ledger->matched(21408);
        self::assertFalse($ledger->isEmpty());
        self::assertTrue($ledger->isMatched(21408));
        self::assertFalse($ledger->isMatched(21409));
    }

    public function testDuplicateSamplesAreCapped(): void
    {
        $ledger = new XmlRunLedger();
        for ($i = 0; $i < 100; $i++) {
            $ledger->claim('KOD' . $i);
            $ledger->claim('KOD' . $i);
        }
        self::assertSame(100, $ledger->duplicates());
        self::assertCount(20, $ledger->duplicateSamples());
    }
}
