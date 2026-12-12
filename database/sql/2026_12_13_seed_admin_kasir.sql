-- SQL untuk memastikan 2 akun berbeda role: Admin dan Kasir
-- Password untuk kedua akun: password123
-- Jalankan di TiDB Cloud SQL Editor atau MySQL (Laragon)

USE `backend_optics`;

INSERT INTO `users` (`name`, `email`, `phone`, `password`, `role`, `membership_tier`, `created_at`, `updated_at`)
VALUES
(
  'Arjuna Pratama (Admin)',
  'admin@arjunamayway.id',
  '0812-3456-7890',
  '$2y$12$fRFei3t91nCpy2u0G.InyePrk96DMt.LE65JA6QDEVoz5fq.wntJW',
  'admin',
  'VIP',
  NOW(),
  NOW()
),
(
  'Kasir Optik',
  'kasir@arjunamayway.id',
  '0812-0000-1111',
  '$2y$12$fRFei3t91nCpy2u0G.InyePrk96DMt.LE65JA6QDEVoz5fq.wntJW',
  'kasir',
  'VIP',
  NOW(),
  NOW()
)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `password` = VALUES(`password`),
  `role` = VALUES(`role`),
  `updated_at` = NOW();
