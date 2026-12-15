-- DDL untuk menambahkan kolom address, phone, dan logo pada tabel companies
-- Jalankan di TiDB Cloud SQL Editor atau MySQL (Laragon)

USE `backend_optics`;

ALTER TABLE `companies`
  ADD COLUMN `address` text COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `code`,
  ADD COLUMN `phone` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `address`,
  ADD COLUMN `logo` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `phone`;

-- Isi default alamat & telepon jika masih kosong untuk company bawaan
UPDATE `companies`
SET
  `address` = COALESCE(NULLIF(`address`, ''), 'KARAWANG - JAWA BARAT'),
  `phone` = COALESCE(NULLIF(`phone`, ''), '+62823-2131-6857')
WHERE `code` IN ('MAYWAY', 'ARJUNA');
