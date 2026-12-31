# PSU Urdaneta Campus Content Management System

A PHP and MySQL/MariaDB content management system for news, announcements, events, academic structure, faculty and staff, documents and media.

| Part | Folder | Runs on |
|---|---|---|
| API (plain PHP) | `plain-api/` | `127.0.0.1:8001` |
| Admin panel | `admin-ui/` | `127.0.0.1:8000` |
| Public site | `client-ui/` | `127.0.0.1:8000` |

This is a local prototype. The API only answers requests from the same computer.

## Requirements

- PHP 8.1 or newer with `pdo_mysql`, `mbstring`, `fileinfo`, `gd`, `zip` and `curl`
- MariaDB 10.3+ or MySQL 5.7+

With XAMPP, enable any missing extension in `php.ini` (for example `extension=gd` and `extension=zip`). Run `php -m` to see what is enabled.

## Set up

Run these from the project folder. Start MySQL first.

1. Create the database and a dedicated account (choose your own password):

   ```
   mysql -u root -p -e "CREATE DATABASE psu_cms_admin CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER 'psu_cms'@'localhost' IDENTIFIED BY 'change-me'; CREATE USER 'psu_cms'@'127.0.0.1' IDENTIFIED BY 'change-me'; GRANT SELECT, INSERT, UPDATE, DELETE ON psu_cms_admin.* TO 'psu_cms'@'localhost'; GRANT SELECT, INSERT, UPDATE, DELETE ON psu_cms_admin.* TO 'psu_cms'@'127.0.0.1';"
   ```

2. Import the schema and sample content. **This replaces any existing tables in that database.**

   ```
   mysql -u root -p psu_cms_admin -e "source database/psu_cms_admin.sql"
   ```

3. Copy `plain-api/config.sample.php` to `plain-api/config.php`, then set `db_user` and `db_pass` to the account from step 1.

4. Start the API, and leave it running:

   ```
   php -S 127.0.0.1:8001 -t plain-api/public plain-api/public/index.php
   ```

5. In a second terminal, start the web pages:

   ```
   php -S 127.0.0.1:8000 admin-ui/router.php
   ```

## First sign-in

A new database has no usable account. Open <http://127.0.0.1:8000/admin-ui/setup/setup.html> and create the first administrator (password of at least 12 characters). This works only while there is no active administrator.

After that:

- Admin panel: <http://127.0.0.1:8000/admin-ui/>
- Public site: <http://127.0.0.1:8000/client-ui/home/home-screen.html>

The sample content belongs to two accounts, Maria Santos and John Reyes. They are inactive and have no password. To use one, sign in as your administrator, open the user, set a new password and set the status to active.

## Sample files

The sample records use these placeholder files. None is official PSU material.

- `uploads/docs/enrollment-guide.pdf`
- `uploads/docs/academic-calendar.pdf`
- `uploads/media/graduation-2026.jpg`
- `uploads/media/engineering-logo.png`

New uploads are stored in `plain-api/storage/uploads/`.

## Using a real web address

**The system is not ready to go online yet.** A dedicated database account and a test on a real server are still to do.

In `plain-api/config.php`:

- Add the domain to `allowed_hosts`.
- Set `secure_cookie` to `true`. Other computers can sign in and send the contact form only over HTTPS with this on.
- Set `internal_api_url` to where the server itself can reach the API, for example `https://cms.example.edu.ph/api`. The admin pages use it to check sign-in.

On any address other than localhost, the pages call `/api` on that same address. With Apache, serve the project from the root of the domain with `mod_rewrite` and `AllowOverride All`; `.htaccess` sends `/api/...` to the API. Other web servers need their own rule.

Create the first administrator on the server itself, at a localhost address. It is refused from anywhere else.

### Upload size

Attachments can be up to 5 MB, sent in a request of about 7 MB. PHP's `post_max_size` must be at least `8M` (its default). Nginx allows only 1 MB by default, so set `client_max_body_size 8m;`.

### Behind a reverse proxy

Skip this if visitors connect to the web server directly.

List the proxy's IP address in `trusted_proxies`, and make the proxy pass on the domain and set both forwarding headers. For Nginx:

```
proxy_set_header Host $host;
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
proxy_set_header X-Forwarded-Proto $scheme;
client_max_body_size 8m;
```

A proxy that sends none of these headers cannot be told apart from a person on the server, so every visitor would look local. Block direct access to the API port from outside.

## Testing

```
php tests/api_test.php
```

This checks sign-in, roles and what the public can see. It needs a running database server, and drops and recreates the database `psu_cms_api_test`. It runs a temporary copy of the API, so your `config.php`, uploads and real database are not used.

It connects as `root` with no password by default. To change that, set `PSU_TEST_DSN`, `PSU_TEST_DB_USER` and `PSU_TEST_DB_PASS`. In PowerShell:

```powershell
$env:PSU_TEST_DB_USER='root'
$env:PSU_TEST_DB_PASS='your-password'
php tests/api_test.php
```

Lines marked `KNOWN` are open problems from the backend evaluation. They do not fail the run.

## Older PHP pages

The earlier PHP system (`admin.php`, `setup.php`, `media.php`, `bootstrap.php`, `schema.sql`, `migrations/` and the root `assets/` folder) has been removed. `index.php` now only sends visitors to the public pages in `client-ui/`.

If you ran the older system, its database, `uploads/images/`, `uploads/files/` and root `config.php` are not used any more. Back up anything you need before deleting them. `SECURITY-AUDIT.md` describes that older system.
