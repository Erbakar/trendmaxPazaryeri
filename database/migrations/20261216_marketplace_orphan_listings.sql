-- ============================================================
-- Migration: marketplace_orphan_listings — panelden silinen ürünlerin pazaryeri ilanları
--
-- 16.12.2026: Ürün panelden silinince marketplace_products satırı FK CASCADE ile birlikte
-- siliniyor; pazaryerindeki ilan son gönderilen stokla açık kalıyor ve kimse onu
-- güncellemiyordu (Hepsiburada ARK26731: ürün panelde yok, ilan satışta, sipariş geldi).
-- Silmeden hemen önce ilanın anahtarları buraya yazılır; stok işi bu ilanlara 0 gönderir.
-- Aynı anahtarla panelde yeniden canlı bir ilan varsa 0 GÖNDERİLMEZ.
-- MySQL 5.7 / MariaDB uyumlu, idempotent. Geri alma: down/20261216_marketplace_orphan_listings.sql
-- ============================================================

CREATE TABLE IF NOT EXISTS `marketplace_orphan_listings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `store_id` INT UNSIGNED NOT NULL,
    `marketplace_id` INT UNSIGNED NOT NULL,
    `barcode` VARCHAR(100) NOT NULL DEFAULT '',
    `marketplace_sku` VARCHAR(200) NOT NULL DEFAULT '',
    `marketplace_product_id` VARCHAR(200) NOT NULL DEFAULT '',
    `product_sku` VARCHAR(200) NOT NULL DEFAULT '',
    `last_stock_sent` INT NULL,
    `source` VARCHAR(20) NOT NULL DEFAULT 'deleted',
    `detected_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `sent_at` DATETIME NULL,
    `zeroed_at` DATETIME NULL,
    `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
    `last_error` VARCHAR(500) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_orphan_listing` (`store_id`, `marketplace_id`, `barcode`, `marketplace_sku`(150), `marketplace_product_id`(100)),
    KEY `ix_orphan_pending` (`store_id`, `marketplace_id`, `zeroed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
