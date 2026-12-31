# Database

This project uses **three separate MySQL/MariaDB databases**. Each file creates and selects its own database, so it is safe to import without choosing one first.

| Database | File | Purpose |
|---|---|---|
| `psu_cms` | [`../schema.sql`](../schema.sql) | Legacy root-site database used by `bootstrap.php`, `admin.php` and `index.php`. Holds `admins`, `content`, `feedback`, `login_attempts`, `feedback_attempts`, and the public content tables read by `index.php`/`media.php`. |
| `psu_cms_admin` | [`psu_cms_admin.sql`](psu_cms_admin.sql) | Admin-side schema (users, roles, permissions, pages, news, events, documents, media, settings and more). |
| `psu_cms_client` | [`psu_cms_client.sql`](psu_cms_client.sql) | Client-side schema. Same structure as the admin schema, plus `program_courses` and `search_logs`. |

## Importing

Import each file once. Drop any old copy of the database first, because `CREATE TABLE` does not alter tables that already exist.

```bash
mysql -u root -p -e "DROP DATABASE IF EXISTS psu_cms_admin; DROP DATABASE IF EXISTS psu_cms_client;"
mysql -u root -p < schema.sql
mysql -u root -p < database/psu_cms_admin.sql
mysql -u root -p < database/psu_cms_client.sql
```

With phpMyAdmin, use the **Import** tab on the server home page (not inside another database) so the `CREATE DATABASE` / `USE` statements take effect.

The `database/psu_cms_admin.sql` and `database/psu_cms_client.sql` dumps are sanitized seed exports that already include the December 2026 schema and seed changes: the single-main-campus rule, utf8mb4 on every table, `events.description` as `longtext`, the navigation menu seed, and the PSU glance settings/view. The view is created with `SQL SECURITY INVOKER` so it can be imported by a non-root database account. Rows in transient tables (`sessions`, `user_sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens`) are not included, and every `users.password_hash` is replaced with the non-login placeholder `!disabled!`; set a valid password hash for an active account before signing in.

For an existing `psu_cms_admin` database created before those changes, back it up first, then apply only the plain-SQL files in `migrations/` whose changes are missing. Do not run every file in a blind `for` loop: the scripts are one-shot ports of the Laravel migrations and are not all idempotent. In particular, `2026-12-26-01-single-main-campus.sql` and `2026-12-28-01-navigation-items.sql` fail if their schema changes already exist, and `2026-12-28-02-seed-default-navigation-menu.sql` should not be replayed after menus have been customized. `2026-12-26-01-single-main-campus.sql` also requires at most one campus with `is_main = 1` before it runs.

The `migrations` table records the Laravel migration names (for example `2026_12_26_000001_add_single_main_campus_rule`), not the SQL filenames. Check both that table and the actual schema before choosing files:

```bash
mysql -u root -p psu_cms_admin -e "SELECT migration FROM migrations ORDER BY id;"
mysql -u root -p psu_cms_admin -e "SHOW COLUMNS FROM campuses LIKE 'main_flag'; SHOW COLUMNS FROM events LIKE 'description'; SHOW TABLES LIKE 'navigation_items';"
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
# Only if navigation_items is missing (or migration 2026_12_28_000001 is not recorded).
mysql -u root -p psu_cms_admin < migrations/2026-12-28-01-navigation-items.sql
# Only if the default primary menu has not been seeded yet.
mysql -u root -p psu_cms_admin < migrations/2026-12-28-02-seed-default-navigation-menu.sql
# Only if migration 2026_12_28_000003 (PSU glance) is not recorded.
mysql -u root -p psu_cms_admin < migrations/2026-12-28-03-psu-glance.sql
```

Finally, `2026-12-30-01-convert-all-tables-to-utf8mb4.sql` is not recorded in the Laravel `migrations` table. Run it once only if the collation query above still lists any table that is not `utf8mb4_unicode_ci` (or a compatible utf8mb4 collation):

```bash
mysql -u root -p psu_cms_admin < migrations/2026-12-30-01-convert-all-tables-to-utf8mb4.sql
```

The older `2026-10-21-security-hardening.sql` and `2026-10-27-feedback-throttle.sql` files belong to the legacy root-site `psu_cms` database, not `psu_cms_admin`.

Runtime uploads are not stored in the database. Keep `storage/app/` alongside the project and migrate any old `laravel-admin-api/storage/app/` files into it with the same relative paths (`public/media`, `public/homepage/banners`, `private/documents`). Seed rows with legacy `/uploads/...` paths are reported as unavailable until matching files exist; the API exposes availability based on the file actually present on disk.


