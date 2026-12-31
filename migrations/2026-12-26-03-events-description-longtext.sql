-- Port of laravel-admin-api/database/migrations/2026_12_26_000003_change_events_description_to_longtext.php
-- Run once on a psu_cms_admin database created before 2026-12-26.
ALTER TABLE `events`
  MODIFY `description` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL;
