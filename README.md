# PSU Urdaneta Campus Content Management System

A feature-focused PHP 8+ and MySQL CMS based on the system features in `teams-and-roles.pdf`. Team assignments and member names are intentionally not represented in the software.

## Features

- Responsive public homepage and navigation
- Content management for homepage/pages, news, announcements, events, colleges, departments, academic programs, faculty/staff, documents, and media
- Draft and published states, with public views restricted to published content
- Search across published titles, summaries, and body content
- Image and file uploads with MIME allowlists and a 12 MB limit
- Public file download links
- Contact / feedback form and admin inbox
- Dashboard counts for published content, drafts, and unread feedback
- Session-based admin login, password hashing, CSRF checks, and one-time administrator setup
- Security hardening: login throttling, security headers, CSP, safe upload paths, upload cleanup, server-side feedback validation, and admin session timeout

## Requirements

PHP 8.0+ with PDO MySQL, Fileinfo, mbstring, and GD extensions; MySQL 5.7+ or MariaDB 10.3+; Apache with `mod_rewrite`/`.htaccess` support or equivalent server rules. GD is required for image uploads: uploaded images are re-encoded server-side (strips EXIF metadata and polyglot payloads), and image uploads fail safely if GD is not available.

## Run the current admin UI locally

The current administration panel uses the plain-PHP API in `api/` and the `psu_cms_admin` database:

1. **Fresh install only:** import `database/psu_cms_admin.sql` into a new, empty MySQL/MariaDB database and create a dedicated database account. The export is a sanitized utf8mb4 seed dump with session/cache rows removed, generated columns omitted from `INSERT`s, and legacy media references cleared. **Do not import the dump into an existing populated database** — it drops and recreates tables. To upgrade an existing database created before 2026-12-26, back it up and apply only the missing one-shot SQL files in `migrations/` in order, including `migrations/2026-12-28-00-prerequisites.sql` (adds `homepage_settings` and `campuses.status` when missing) before the PSU glance migration; see the guarded steps in `database/README.md` and do not run migrations in a blind loop.
2. Copy `config.sample.php` to `config.php` and set the database credentials.
3. Start the API from the repository root with `php -S 127.0.0.1:8001 api/index.php`.
4. In a second terminal at the repository root, start the public site and admin UI with `php -S 127.0.0.1:8000 admin-ui/router.php`.
5. Open `http://127.0.0.1:8000/admin-ui/`.

The API is not production-ready as-is. Both seed accounts (`maria.santos@university.edu` and `john.reyes@university.edu`) use the documented demo password `PsuDemo!2026`; change these passwords immediately after import and before any shared or production deployment. Local development calls the API on port 8001; Apache uses the root `.htaccess` rewrite and the site router proxies `/api/*` so a same-origin `/api` deployment works as well. The root PHP site uses a separate, ignored `config.php`; keep its local settings private and do not replace it casually.

Uploads are stored under the top-level `storage/app/` directory (`public/media`, `public/homepage/banners`, `private/documents`) and are served by the API, not directly by the web server. Runtime files are gitignored, and `.htaccess`/`admin-ui/router.php` deny direct `/storage` requests. The database `file_path` values stay the same (`/storage/media/...`, `homepage/banners/...`, `private/documents/...`).

`laravel-admin-api/` is kept in place for reference and its migration history only. Before removing it, copy any remaining runtime files from `laravel-admin-api/storage/app/` into `storage/app/` using the same relative paths and verify them in the admin UI. The root PHP site uses a separate, legacy `uploads/` directory.

The older PHP admin pages use their own schema and migrations; they are separate from the current `admin-ui/` and plain-PHP API.

## Security notes

- Use HTTPS in production. Set `trust_proxy_headers` to `true` only behind a trusted reverse proxy that overwrites `X-Forwarded-Proto` and `X-Forwarded-For`, **and only when network controls (firewall rules, security groups, or ACLs) block clients from reaching the origin directly**. A proxy that merely overwrites forwarded headers is not enough: if clients can bypass the proxy and hit the origin, they control `X-Forwarded-For` themselves, which bypasses the login/feedback IP throttles and falsifies logged IPs. When `trust_proxy_headers` is `false` (the default), `REMOTE_ADDR` is used and cannot be forged.
- Keep `config.php`, `bootstrap.php`, `schema.sql`, migrations, tests, and dotfiles outside the public web surface. The provided `.htaccess` denies them on Apache; configure equivalent rules for Nginx or another server.
- `uploads/` must never execute scripts. The provided `uploads/.htaccess` blocks common script handlers and CGI execution; replicate that protection on other servers.
- Security headers and a same-origin Content Security Policy are emitted from `bootstrap.php`. If you add external fonts, scripts, or styles, update the CSP deliberately.
- Public feedback is rate limited by persistent server-side storage (`feedback_attempts`, keyed by requester IP, `feedback_limit` per 15 minutes, default 5). Dropping the session does not reset the limit. Failed validations are not counted. Behind a shared NAT/CGNAT address, the per-IP budget is shared by those visitors; tune `feedback_limit` if needed.
- Login throttling blocks an email after 5 failed attempts or an IP after 20 failed attempts in 15 minutes. This can temporarily lock out a legitimate account; review logs and adjust if needed.
- Legacy `uploads/` files are served directly by the root PHP site. For stronger isolation, move them outside the document root and serve them through an authenticated proxy. API uploads under `storage/app/` are denied direct web access and served through the API endpoints.
- `setup.php` is a high-risk endpoint. Delete it or deny access to it after the first administrator exists.
- Uploaded documents are not malware-scanned. Only administrators can upload, but consider adding scanning if that changes.

## Testing

`tests/security_test.php` is an optional regression suite. It needs PHP 8 with cURL, a running web server for this directory, and a disposable MySQL/MariaDB database. The test database name must end in `_test`; the suite drops and recreates it.

Set the environment variables and point `config.php` at the same test database:

```powershell
$env:PSU_TEST_DSN='mysql:host=127.0.0.1;port=3306;charset=utf8mb4'
$env:PSU_TEST_DB_USER='root'
$env:PSU_TEST_DB_PASS=''
$env:PSU_TEST_BASE_URL='http://127.0.0.1:8080'
php tests/security_test.php
```

Do not point `PSU_TEST_DSN` at a database you care about.

## Notes

- The homepage uses a published `Pages` item with slug `homepage` when available; otherwise it shows built-in welcome copy.
- Existing image/file attachments are retained if an edit does not include a replacement upload.
- Legacy root-site uploaded assets are stored under `uploads/images/` and `uploads/files/`. Current API uploads are stored under `storage/app/`.
- See `SECURITY-AUDIT.md` for the security review, fixed findings, and residual risks.
