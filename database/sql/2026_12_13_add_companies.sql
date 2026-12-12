-- DDL untuk menambahkan tabel companies serta relasi company_id di users & orders
-- Jalankan di TiDB Cloud SQL Editor atau MySQL (Laragon)

USE `backend_optics`;

CREATE TABLE IF NOT EXISTS `companies` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `code` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `companies_name_unique` (`name`),
  UNIQUE KEY `companies_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `companies` (`name`, `code`, `is_active`, `created_at`, `updated_at`) VALUES
('May Way', 'MAYWAY', 1, NOW(), NOW()),
('Arjuna', 'ARJUNA', 1, NOW(), NOW());

ALTER TABLE `users`
  ADD COLUMN `company_id` bigint unsigned DEFAULT NULL AFTER `role`;

ALTER TABLE `users`
  ADD CONSTRAINT `users_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL;

ALTER TABLE `orders`
  ADD COLUMN `company_id` bigint unsigned DEFAULT NULL AFTER `user_id`;

ALTER TABLE `orders`
  ADD CONSTRAINT `orders_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL;
