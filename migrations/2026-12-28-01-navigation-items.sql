-- Port of laravel-admin-api/database/migrations/2026_12_28_000001_create_navigation_items_table.php
-- Run once on a psu_cms_admin database created before 2026-12-28.
-- The is_visible column, parent_key generated column and unique index are
-- guarded so a retry after a partial failure does not stop on existing objects.

CREATE TABLE IF NOT EXISTS `navigation_items` (
  `nav_id` INT(11) NOT NULL AUTO_INCREMENT,
  `parent_id` INT(11) DEFAULT NULL,
  `page_id` INT(11) DEFAULT NULL,
  `updated_by` INT(11) DEFAULT NULL,
  `location` VARCHAR(50) NOT NULL,
  `label` VARCHAR(100) NOT NULL,
  `url` VARCHAR(500) DEFAULT NULL,
  `display_order` INT(11) NOT NULL DEFAULT 0,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`nav_id`),
  KEY `fk_nav_parent` (`parent_id`),
  KEY `fk_nav_page` (`page_id`),
  KEY `fk_nav_updater` (`updated_by`),
  CONSTRAINT `fk_nav_page` FOREIGN KEY (`page_id`) REFERENCES `pages` (`page_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_nav_parent` FOREIGN KEY (`parent_id`) REFERENCES `navigation_items` (`nav_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_nav_updater` FOREIGN KEY (`updated_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @nav_is_visible_exists := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'navigation_items'
    AND COLUMN_NAME = 'is_visible'
);
SET @nav_sql := IF(
  @nav_is_visible_exists = 0,
  'ALTER TABLE `navigation_items` ADD COLUMN `is_visible` TINYINT(1) NOT NULL DEFAULT 1 AFTER `url`',
  'SELECT 1'
);
PREPARE nav_stmt FROM @nav_sql;
EXECUTE nav_stmt;
DEALLOCATE PREPARE nav_stmt;

-- Renumber existing rows 1, 2, 3... per location and parent, keeping their
-- current display order (ties are broken by nav_id), as the Laravel migration did.
-- Use distinct temporary tables so no single statement ever opens the same
-- temporary table twice (MySQL error 1137), and skip the UPDATE when the unique
-- index already exists so a retry cannot hit duplicate-key errors or reorder menus.
SET @nav_uq_exists := (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'navigation_items'
    AND INDEX_NAME = 'uq_nav_location_parent_order'
);

DROP TEMPORARY TABLE IF EXISTS `nav_renumber_target`;
DROP TEMPORARY TABLE IF EXISTS `nav_renumber_source_copy`;
DROP TEMPORARY TABLE IF EXISTS `nav_renumber_source`;

CREATE TEMPORARY TABLE `nav_renumber_source` (
  `nav_id` INT(11) NOT NULL PRIMARY KEY,
  `location_lc` VARCHAR(50) NOT NULL,
  `parent_key` INT(11) NOT NULL,
  `display_order` INT(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `nav_renumber_source` (`nav_id`, `location_lc`, `parent_key`, `display_order`)
SELECT `nav_id`, LOWER(`location`), COALESCE(`parent_id`, 0), `display_order`
FROM `navigation_items`;

CREATE TEMPORARY TABLE `nav_renumber_source_copy` (
  `nav_id` INT(11) NOT NULL PRIMARY KEY,
  `location_lc` VARCHAR(50) NOT NULL,
  `parent_key` INT(11) NOT NULL,
  `display_order` INT(11) NOT NULL,
  KEY `idx_nav_renumber_order` (`location_lc`, `parent_key`, `display_order`, `nav_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `nav_renumber_source_copy` (`nav_id`, `location_lc`, `parent_key`, `display_order`)
SELECT `nav_id`, `location_lc`, `parent_key`, `display_order`
FROM `nav_renumber_source`;

CREATE TEMPORARY TABLE `nav_renumber_target` (
  `nav_id` INT(11) NOT NULL PRIMARY KEY,
  `new_display_order` INT(11) NOT NULL
) ENGINE=InnoDB;

INSERT INTO `nav_renumber_target` (`nav_id`, `new_display_order`)
SELECT n.`nav_id`, (
  SELECT COUNT(*)
  FROM `nav_renumber_source_copy` s
  WHERE s.`location_lc` = n.`location_lc`
    AND s.`parent_key` = n.`parent_key`
    AND (s.`display_order` < n.`display_order`
      OR (s.`display_order` = n.`display_order` AND s.`nav_id` <= n.`nav_id`))
)
FROM `nav_renumber_source` n;

SET @nav_sql := IF(
  @nav_uq_exists = 0,
  'UPDATE `navigation_items` n JOIN `nav_renumber_target` t ON t.`nav_id` = n.`nav_id` SET n.`display_order` = t.`new_display_order`',
  'SELECT 1'
);
PREPARE nav_stmt FROM @nav_sql;
EXECUTE nav_stmt;
DEALLOCATE PREPARE nav_stmt;

DROP TEMPORARY TABLE IF EXISTS `nav_renumber_target`;
DROP TEMPORARY TABLE IF EXISTS `nav_renumber_source_copy`;
DROP TEMPORARY TABLE IF EXISTS `nav_renumber_source`;

-- A unique index treats every NULL as different, so top-level items could
-- repeat an order. parent_key maps NULL parent_id to 0.
SET @nav_parent_key_exists := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'navigation_items'
    AND COLUMN_NAME = 'parent_key'
);
SET @nav_sql := IF(
  @nav_parent_key_exists = 0,
  'ALTER TABLE `navigation_items` ADD COLUMN `parent_key` INT(11) GENERATED ALWAYS AS (COALESCE(`parent_id`, 0)) VIRTUAL',
  'SELECT 1'
);
PREPARE nav_stmt FROM @nav_sql;
EXECUTE nav_stmt;
DEALLOCATE PREPARE nav_stmt;

SET @nav_uq_exists := (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'navigation_items'
    AND INDEX_NAME = 'uq_nav_location_parent_order'
);
SET @nav_sql := IF(
  @nav_uq_exists = 0,
  'ALTER TABLE `navigation_items` ADD UNIQUE KEY `uq_nav_location_parent_order` (`location`, `parent_key`, `display_order`)',
  'SELECT 1'
);
PREPARE nav_stmt FROM @nav_sql;
EXECUTE nav_stmt;
DEALLOCATE PREPARE nav_stmt;
