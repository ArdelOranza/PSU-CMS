-- Port of laravel-admin-api/database/migrations/2026_12_28_000003_add_psu_glance.php
-- Run once on a psu_cms_admin database created before 2026-12-28.

INSERT IGNORE INTO `homepage_settings` (`setting_key`, `setting_value`, `created_at`, `updated_at`) VALUES
  ('glance_title', 'One university, many campuses', NOW(), NOW()),
  ('glance_eyebrow', 'PSU AT A GLANCE', NOW(), NOW()),
  ('glance_campuses_label', 'Campuses', NOW(), NOW()),
  ('glance_colleges_label', 'Colleges', NOW(), NOW()),
  ('glance_departments_label', 'Departments', NOW(), NOW()),
  ('glance_programs_label', 'Academic Programs', NOW(), NOW()),
  ('glance_faculty_label', 'Faculty & Staff', NOW(), NOW());

CREATE OR REPLACE SQL SECURITY INVOKER VIEW `v_psu_glance_stats` AS
SELECT
  (SELECT COUNT(*) FROM `campuses` WHERE `status` = 'active') AS `campuses`,
  (SELECT COUNT(*) FROM `colleges` WHERE `status` = 'active') AS `colleges`,
  (SELECT COUNT(*) FROM `departments` WHERE `status` = 'active') AS `departments`,
  (SELECT COUNT(*) FROM `programs` WHERE `status` = 'active') AS `programs`,
  (SELECT COUNT(*) FROM `faculty_staff` WHERE `status` = 'active') AS `faculty`;
