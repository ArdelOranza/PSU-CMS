# Database

This project uses **three separate MySQL/MariaDB databases**. Each file creates and selects its own database, so it is safe to import without choosing one first.

| Database | File | Purpose |
|---|---|---|
| `psu_cms` | [`../schema.sql`](../schema.sql) | Legacy root-site database used by `bootstrap.php`, `admin.php` and `index.php`. Holds `admins`, `content`, `feedback`, `login_attempts`, `feedback_attempts`, and the public content tables read by `index.php`/`media.php`. |
| `psu_cms_admin` | [`psu_cms_admin.sql`](psu_cms_admin.sql) | Admin-side schema (users, roles, permissions, pages, news, events, documents, media, settings and more). |
| `psu_cms_client` | [`psu_cms_client.sql`](psu_cms_client.sql) | Client-side schema. Same structure as the admin schema, plus `program_courses` and `search_logs`. |

## Importing (fresh install)

Import each file only into a **new, empty database** (or after dropping the old copy on a throwaway development environment). Do **not** import `database/psu_cms_admin.sql` or `database/psu_cms_client.sql` into an existing populated database: the dumps select their own database, disable foreign-key checks, and drop/recreate their tables, which replaces existing records with seed data. Existing installations must be upgraded with `migrations/` instead (see below).

```bash
mysql -u root -p -e "DROP DATABASE IF EXISTS psu_cms_admin; DROP DATABASE IF EXISTS psu_cms_client;"
mysql -u root -p < schema.sql
mysql -u root -p < database/psu_cms_admin.sql
mysql -u root -p < database/psu_cms_client.sql
```

With phpMyAdmin, use the **Import** tab on the server home page (not inside another database) so the `CREATE DATABASE` / `USE` statements take effect.

The `database/psu_cms_admin.sql` and `database/psu_cms_client.sql` dumps are sanitized seed exports that already include the December 2026 schema and seed changes: the single-main-campus rule, utf8mb4 on every table, `events.description` as `longtext`, the navigation menu seed, and the PSU glance settings/view. The view is created with `SQL SECURITY INVOKER` so it can be imported by a non-root database account. `INSERT` statements for tables with generated columns omit those generated columns (for example `campuses.main_flag` and `navigation_items.parent_key`) so strict MySQL imports succeed. Rows in transient tables (`sessions`, `user_sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens`) are not included. Seed news, event, college, and announcement rows no longer reference the unavailable legacy `/uploads/...` media or document rows. The root `psu_cms_admin.sql` copy is kept byte-identical to `database/psu_cms_admin.sql`.

### Demo login

Both seed accounts in the admin/client dumps share a freshly generated demo password hash for the documented password **`PsuDemo!2026`**:

- `maria.santos@university.edu` (admin)
- `john.reyes@university.edu` (editor)

Change these passwords immediately after a fresh import and before any shared, staging, or production deployment. Do not use these demo credentials on a public server.

## Upgrading an existing database

For an existing `psu_cms_admin` database created before the December 2026 changes, **do not import the dump**. Back it up first, then apply only the plain-SQL files in `migrations/` whose changes are missing. Do not run every file in a blind `for` loop: the scripts are one-shot ports of the Laravel migrations and are not all idempotent. In particular, `2026-12-26-01-single-main-campus.sql` fails if its schema changes already exist (and requires at most one campus with `is_main = 1` before it runs). By contrast, `2026-12-28-00-prerequisites.sql` and `2026-12-28-01-navigation-items.sql` guard their schema changes so a retry after a partial failure is safe. `2026-12-28-02-seed-default-navigation-menu.sql` only inserts when the `primary` menu is empty, so do not replay it if menus have been intentionally emptied or customized.

The `migrations` table records the Laravel migration names (for example `2026_12_26_000001_add_single_main_campus_rule`), not the SQL filenames. Check both that table and the actual schema before choosing files:

```bash
mysql -u root -p psu_cms_admin -e "SELECT migration FROM migrations ORDER BY id;"
mysql -u root -p psu_cms_admin -e "SHOW COLUMNS FROM campuses LIKE 'main_flag'; SHOW COLUMNS FROM campuses LIKE 'status'; SHOW COLUMNS FROM events LIKE 'description'; SHOW TABLES LIKE 'navigation_items'; SHOW TABLES LIKE 'homepage_settings';"
mysql -u root -p psu_cms_admin -e "SELECT TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'psu_cms_admin' ORDER BY TABLE_NAME;"
```

Then run only the needed scripts, one at a time, in filename order:

```bash
# Only if the single-main-campus rule is missing and at most one campus has is_main = 1.
mysql -u root -p psu_cms_admin < migrations/2026-12-26-01-single-main-campus.sql
# Only if campuses, news, announcements, or events still have a non-utf8mb4 collation.
mysql -u root -p psu_cms_admin < migrations/2026-12-26-02-convert-content-tables-to-utf8mb4.sql
# Only if events.description is not longtext.
mysql -u root -p psu_cms_admin < migrations/2026-12-26-03-events-description-longtext.sql
# Prerequisite for older databases missing homepage_settings and/or campuses.status.
# Guarded and safe to retry; required before 2026-12-28-03-psu-glance.sql.
mysql -u root -p psu_cms_admin < migrations/2026-12-28-00-prerequisites.sql
# Only if navigation_items (or its is_visible/parent_key/unique key) is missing.
mysql -u root -p psu_cms_admin < migrations/2026-12-28-01-navigation-items.sql
# Only if the default primary menu has not been seeded yet.
mysql -u root -p psu_cms_admin < migrations/2026-12-28-02-seed-default-navigation-menu.sql
# Only if migration 2026_12_28_000003 (PSU glance) is not recorded.
mysql -u root -p psu_cms_admin < migrations/2026-12-28-03-psu-glance.sql
# Only if the complete PSU campus list has not been seeded yet.
mysql -u root -p psu_cms_admin < migrations/2026-12-31-01-seed-psu-campuses.sql
```

`2026-12-28-01-navigation-items.sql` computes the new display order using distinct temporary tables (`nav_renumber_source`, `nav_renumber_source_copy`, and `nav_renumber_target`) so no single statement ever opens the same temporary table twice (avoiding MySQL error 1137). It also guards `is_visible`, the renumbering `UPDATE` (skipped once `uq_nav_location_parent_order` exists to avoid duplicate-key collisions or reordering customized menus), `parent_key`, and the unique index so a retry after a partial failure is safe.

Finally, `2026-12-30-01-convert-all-tables-to-utf8mb4.sql` is not recorded in the Laravel `migrations` table. Run it once only if the collation query above still lists any table that is not `utf8mb4_unicode_ci` (or a compatible utf8mb4 collation):

```bash
mysql -u root -p psu_cms_admin < migrations/2026-12-30-01-convert-all-tables-to-utf8mb4.sql
```

The older `2026-10-21-security-hardening.sql` and `2026-10-27-feedback-throttle.sql` files belong to the legacy root-site `psu_cms` database, not `psu_cms_admin`.

Runtime uploads are not stored in the database. Keep `storage/app/` alongside the project (`public/media`, `public/homepage/banners`, `private/documents`). The legacy `laravel-admin-api/` directory has been removed. Seed rows with legacy `/uploads/...` paths remain in `media`/`documents` to preserve IDs, and are reported as unavailable because the API only serves files stored under `storage/app/`.


