-- Esquema MySQL/MariaDB para Doña Lucía (Monitor de suministro eléctrico)
-- Todas las fechas/horas se almacenan en UTC para evitar problemas de horario.

CREATE TABLE IF NOT EXISTS `heartbeats` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `boot_id` VARCHAR(64) NOT NULL,
  `event_type` ENUM('boot', 'ping') NOT NULL DEFAULT 'ping',
  `uptime_sec` INT UNSIGNED NOT NULL DEFAULT 0,
  `reconnect_ms` INT UNSIGNED NULL DEFAULT NULL,
  `rssi` SMALLINT NULL DEFAULT NULL,
  `device_time_utc` DATETIME NULL DEFAULT NULL,
  `received_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_heartbeats_received_at` (`received_at`),
  KEY `idx_heartbeats_boot_id` (`boot_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `outages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at` DATETIME NOT NULL,
  `ended_at` DATETIME NULL DEFAULT NULL,
  `duration_sec` INT UNSIGNED NULL DEFAULT NULL,
  `kind` ENUM('outage', 'micro_outage') NOT NULL DEFAULT 'outage',
  `boot_count` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  `reconnect_ms` INT UNSIGNED NULL DEFAULT NULL,
  `source` ENUM('watchdog', 'boot_gap') NOT NULL DEFAULT 'watchdog',
  `notified_down` TINYINT(1) NOT NULL DEFAULT 0,
  `notified_up` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_outages_started_at` (`started_at`),
  KEY `idx_outages_ended_at` (`ended_at`),
  KEY `idx_outages_kind` (`kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_state` (
  `state_key` VARCHAR(64) NOT NULL,
  `state_value` VARCHAR(255) NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`state_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `alerts_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `alert_type` ENUM('down', 'up', 'pre_alert') NOT NULL,
  `window_key` VARCHAR(64) NOT NULL,
  `message` TEXT NOT NULL,
  `delivered` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_alerts_type_window` (`alert_type`, `window_key`),
  KEY `idx_alerts_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
