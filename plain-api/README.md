# Plain PHP API

The backend for `admin-ui/` and `client-ui/`. It replaces the earlier `laravel-admin-api`, which is no longer part of the project.

Setup, first sign-in and tests are described in the main [README](../README.md).

- `public/index.php` lists every route, with the roles allowed to use it.
- `src/` holds the handlers.
- `config.php` (copied from `config.sample.php`) holds local settings and is not committed.
- `storage/` holds sessions, sign-in limits and new uploads. Never publish it on a web server.
