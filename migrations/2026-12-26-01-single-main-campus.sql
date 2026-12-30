-- Port of laravel-admin-api/database/migrations/2026_12_26_000001_add_single_main_campus_rule.php
-- Run once on a psu_cms_admin database created before 2026-12-26.
-- Make sure only one campus has is_main = 1 before running this migration.
ALTER TABLE `campuses`
  ADD COLUMN `main_flag` TINYINT GENERATED ALWAYS AS (IF(`is_main` = 1, 1, NULL)) STORED,
  ADD UNIQUE KEY `campuses_one_main` (`main_flag`);
