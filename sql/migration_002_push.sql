-- Migración 002: tabla de suscripciones Web Push (PWA público)
-- Solo es necesaria si activas DONA_LUCIA_WEBPUSH_ENABLED=true.
-- Telegram y ntfy funcionan sin ejecutar esta migración.

CREATE TABLE IF NOT EXISTS `push_subscriptions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `endpoint_hash` CHAR(64) NOT NULL,
  `endpoint` VARCHAR(1000) NOT NULL,
  `p256dh` VARCHAR(255) NOT NULL,
  `auth` VARCHAR(128) NOT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_push_endpoint_hash` (`endpoint_hash`),
  KEY `idx_push_updated_at` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
