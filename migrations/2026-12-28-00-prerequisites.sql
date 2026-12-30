-- Prerequisites for the December 2026 migrations.
-- Run before 2026-12-28-01-navigation-items.sql / 2026-12-28-03-psu-glance.sql
-- on a psu_cms_admin database created before 2026-12-28.
-- Both changes are guarded so the script can be retried safely.

-- 2026-12-28-03 inserts the PSU glance defaults into homepage_settings and its
-- view reads campuses.status. Older admin dumps do not have either one.
CREATE TABLE IF NOT EXISTS `homepage_settings` (
  `setting_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `setting_key` VARCHAR(100) NOT NULL,
  `setting_value` LONGTEXT DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`setting_id`),
  UNIQUE KEY `homepage_settings_setting_key_unique` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @campuses_status_exists := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'campuses'
    AND COLUMN_NAME = 'status'
);
SET @prereq_sql := IF(
  @campuses_status_exists = 0,
  'ALTER TABLE `campuses` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT ''active'' AFTER `is_main`',
  'SELECT 1'
);
PREPARE prereq_stmt FROM @prereq_sql;
EXECUTE prereq_stmt;
DEALLOCATE PREPARE prereq_stmt;
