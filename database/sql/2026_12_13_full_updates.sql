-- DDL Tambahan untuk:
-- 1. Filter company di semua menu (products, goods_receipts, stock_opnames)
-- 2. Approval pendaftaran user oleh Admin (users.is_approved, approved_at, approved_by)
-- 3. Rating pelanggan oleh Kasir & keterangan pemeriksa (orders.customer_rating, rating_notes, checked_by)
-- Catatan: Dipisah per statement ALTER TABLE agar 100% kompatibel dengan TiDB Cloud & MySQL 8

USE `backend_optics`;

-- A. Kolom approval pendaftaran pada tabel users (user lama otomatis is_approved = 1)
ALTER TABLE `users`
  ADD COLUMN `is_approved` tinyint(1) NOT NULL DEFAULT '1' AFTER `role`;

ALTER TABLE `users`
  ADD COLUMN `approved_at` timestamp NULL DEFAULT NULL AFTER `is_approved`;

ALTER TABLE `users`
  ADD COLUMN `approved_by` bigint unsigned DEFAULT NULL AFTER `approved_at`;

-- B. Kolom rating pelanggan & pemeriksa (checked_by) pada tabel orders
ALTER TABLE `orders`
  ADD COLUMN `customer_rating` tinyint unsigned DEFAULT NULL AFTER `customer_points`;

ALTER TABLE `orders`
  ADD COLUMN `rating_notes` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `customer_rating`;

ALTER TABLE `orders`
  ADD COLUMN `checked_by` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `rating_notes`;

-- C. Kolom company_id pada tabel products, goods_receipts, stock_opnames
ALTER TABLE `products`
  ADD COLUMN `company_id` bigint unsigned DEFAULT NULL AFTER `unit_id`;

ALTER TABLE `products`
  ADD CONSTRAINT `products_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL;

ALTER TABLE `goods_receipts`
  ADD COLUMN `company_id` bigint unsigned DEFAULT NULL AFTER `supplier_id`;

ALTER TABLE `goods_receipts`
  ADD CONSTRAINT `goods_receipts_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL;

ALTER TABLE `stock_opnames`
  ADD COLUMN `company_id` bigint unsigned DEFAULT NULL AFTER `conducted_by`;

ALTER TABLE `stock_opnames`
  ADD CONSTRAINT `stock_opnames_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL;
