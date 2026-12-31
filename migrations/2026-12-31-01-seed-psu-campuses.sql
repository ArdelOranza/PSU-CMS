-- Seed the complete list of Pangasinan State University campuses.
-- Safe to run once on an existing psu_cms_admin database created before 2026-12-31.
-- Existing rows (Lingayen Campus = LC, Urdaneta City Campus = UCC) are left
-- untouched; INSERT IGNORE skips any campus code that already exists.

INSERT IGNORE INTO `campuses` (`code`, `name`, `address`, `is_main`, `status`, `created_at`, `updated_at`) VALUES
  ('ACC', 'Alaminos City Campus', 'Alaminos City, Pangasinan', 0, 'active', NOW(), NOW()),
  ('ASC', 'Asingan Campus', 'Asingan, Pangasinan', 0, 'active', NOW(), NOW()),
  ('BAY', 'Bayambang Campus', 'Bayambang, Pangasinan', 0, 'active', NOW(), NOW()),
  ('BIN', 'Binmaley Campus', 'Binmaley, Pangasinan', 0, 'active', NOW(), NOW()),
  ('INF', 'Infanta Campus', 'Infanta, Pangasinan', 0, 'active', NOW(), NOW()),
  ('SCC', 'San Carlos City Campus', 'San Carlos City, Pangasinan', 0, 'active', NOW(), NOW()),
  ('SMC', 'Sta. Maria Campus', 'Sta. Maria, Pangasinan', 0, 'active', NOW(), NOW());
