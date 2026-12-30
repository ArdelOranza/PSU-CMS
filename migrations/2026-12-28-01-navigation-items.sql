-- Port of laravel-admin-api/database/migrations/2026_12_28_000001_create_navigation_items_table.php
-- Run once on a psu_cms_admin database created before 2026-12-28.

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

ALTER TABLE `navigation_items`
  ADD COLUMN `is_visible` TINYINT(1) NOT NULL DEFAULT 1 AFTER `url`;

-- Renumber existing rows 1, 2, 3... per location and parent, keeping their
-- current display order (ties are broken by nav_id), as the Laravel migration did.
CREATE TEMPORARY TABLE `nav_renumber_source` (
  `nav_id` INT(11) NOT NULL PRIMARY KEY,
  `location_lc` VARCHAR(50) NOT NULL,
  `parent_key` INT(11) NOT NULL,
  `display_order` INT(11) NOT NULL
) ENGINE=InnoDB;

INSERT INTO `nav_renumber_source` (`nav_id`, `location_lc`, `parent_key`, `display_order`)
SELECT `nav_id`, LOWER(`location`), COALESCE(`parent_id`, 0), `display_order`
FROM `navigation_items`;

UPDATE `navigation_items` n
JOIN `nav_renumber_source` current_row ON current_row.`nav_id` = n.`nav_id`
SET n.`display_order` = (
  SELECT COUNT(*)
  FROM `nav_renumber_source` s
  WHERE s.`location_lc` = current_row.`location_lc`
    AND s.`parent_key` = current_row.`parent_key`
    AND (s.`display_order` < current_row.`display_order`
      OR (s.`display_order` = current_row.`display_order` AND s.`nav_id` <= current_row.`nav_id`))
);

DROP TEMPORARY TABLE `nav_renumber_source`;

-- A unique index treats every NULL as different, so top-level items could
-- repeat an order. parent_key maps NULL parent_id to 0.
ALTER TABLE `navigation_items`
  ADD COLUMN `parent_key` INT(11) GENERATED ALWAYS AS (COALESCE(`parent_id`, 0)) VIRTUAL,
  ADD UNIQUE KEY `uq_nav_location_parent_order` (`location`, `parent_key`, `display_order`);
