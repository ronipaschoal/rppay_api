# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

RP Pay API (`rppay_api`) is the PHP + MySQL backend of the RP Pay study project: it stores the bottom bar menus and the side menu (drawer) items read by the [`rppay`](https://github.com/ronipaschoal/rppay) Flutter app, the app's end-user accounts, and the admin accounts used by the [`rppay_admin`](https://github.com/ronipaschoal/rppay_admin) panel to edit those items as drafts. Sibling repos: `~/Documents/programs/roni/flutter/rppay` and `~/Documents/programs/roni/flutter/rppay_admin`. PHP 8.1+ (the CI version), no framework, no Composer, no external dependencies. The README is written in English and in-code comments (and API error messages) in Portuguese; match each when editing.

## Working rules

- **Keep the README in sync.** Whenever it makes sense, update `README.md` in the same change: if you change routes, request/response formats, status codes, tables, migrations, configuration keys, CI or security behavior, edit the matching README section (routes table, database table, check count/groups in "🧪 Tests"...) so it keeps describing what the code does.
- **Write tests.** New features and bug fixes come with checks in `tests/run.php` (status code, body and headers of the affected routes, including the error cases). Run `php -l` and `php tests/run.php` against a `_test` database before opening a PR and fix any failure.
- **Pull requests** are opened as drafts targeting `dev` (`gh pr create --draft --base dev`).

## Commands

```bash
php -S 127.0.0.1:8000 -t api api/index.php        # local server (needs api/config.php)
cp api/config.example.php api/config.php          # then fill it in (never commit it)
cat api/migrations/*.sql | mariadb rppay && mariadb rppay < database/seed.sql   # local schema + seed
find api tests -name '*.php' -print0 | xargs -0 -n1 php -l                     # lint (as CI)
TEST_DB_PASSWORD=<password> php tests/run.php     # integration tests (DROPS every table of TEST_DB_NAME)
```

Test variables (defaults): `TEST_DB_HOST` (`127.0.0.1`), `TEST_DB_PORT` (`3306`), `TEST_DB_NAME` (`rppay_test`; must end in `_test` or the runner refuses), `TEST_DB_USER` (`rppay`), `TEST_DB_PASSWORD` (empty). To point the app or the admin at the local API: `--dart-define=API_BASE_URL=http://127.0.0.1:8000` (and add their local origins to `allowed_origins` / `app_origins`).

## CI

Branch flow: feature → `dev` → `main` (feature PRs target `dev`; a release is a PR `dev` → `main`). `main` deploys production (`api.rppay.ronipaschoal.com.br`), `dev` deploys development (`dev.api.rppay.ronipaschoal.com.br`). Each environment has its own database.

`.github/workflows/main.yaml` runs on push and pull request to `main` and `dev` (and manually):

1. **Test** (every run): PHP 8.1 + a MySQL 8.0 service; `php -l` on every file in `api/` and `tests/`, then `php tests/run.php`.
2. **Deploy** (push/manual on `main` or `dev` only, after the tests), in GitHub environment `production` (main) or `development` (dev), with per-environment `concurrency`:
   1. writes `api/config.php` with `var_export` from the secrets/variables; `environment` comes from the branch;
   2. uploads `api/` via FTP (`SamKirkland/FTP-Deploy-Action`), excluding `config.example.php`;
   3. applies the migrations automatically: `curl -X POST "$API_URL/admin/migrate"` with `Authorization: Bearer $MIGRATION_TOKEN`. The curl **must send a JSON body** (`-H 'Content-Type: application/json' -d '{}'`): HostGator's ModSecurity rejects a `POST` without a body with 406. It retries only on 000/404/502/503/504 and fails the job otherwise; without `MIGRATION_TOKEN` the step is skipped with a warning.

Secrets (names only): `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`, `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `SETUP_TOKEN` (only to create the first admin), `MIGRATION_TOKEN`, `ADMIN_ORIGINS`, `APP_ORIGINS` (optional). Variables: `ADMIN_ORIGINS`, `APP_ORIGINS`, `API_URL`, `FTP_SERVER_DIR`. Environment values override repository ones (production runs on the repository secrets). Keep the README's CI/CD and Environments sections in sync.

## Tests

`tests/run.php` is a single integration script, no framework: it drops every table of the test database, recreates the schema with the real `Migrator` over `api/migrations/` plus `database/seed.sql`, then calls `App::handle($config, new Request(...), fn () => $db)` in process. Helpers: `call($method, $path, $body, $token, $origin, $ip)` returns `[status, decoded body, headers]` (query string parsed like `Request::fromGlobals`), and `check($name, $ok, $detail)` records a check (names in Portuguese; `$detail` is printed on failure). Checks are grouped under `echo "<Group>\n"` headings (public routes, authentication, per-IP limit, menus/drawer CRUD, drafts, app accounts, migrations, `/admin/migrate`, environments, logout); the script ends with `N/M testes passaram` and exits non-zero on failure. Add new checks to the matching group (or a new one), use a distinct `$ip` when testing rate limits, and keep the README's check count and group list in sync.

## Architecture

Single front controller: `api/.htaccess` rewrites every request to `api/index.php`, which `require`s the classes in `api/src/` (namespace `RpPay`, `declare(strict_types=1)`) and `config.php` (500 `API não configurada` if missing), then calls `App::run`. New source files must be required in both `api/index.php` and `tests/run.php`.

- **`App`** (`App.php`): `App::router()` registers every route (the route list is documented in its docblock; keep it in sync); `App::handle()` handles CORS/preflight, dispatches, and converts exceptions to JSON. **Error format**: `HttpException(status, message, fields)` → `{"error": "...", "fields": {...}}` (`fields` only on 422 validation); any other `Throwable` goes only to `error_log` and responds 500 `{"error": "Erro interno"}`. Every response gets `Cache-Control: no-store`, plus `X-Robots-Tag: noindex, nofollow` when `environment` isn't `production`.
- **`Http.php`**: `Request`, `Response` (`json`, `noContent`), `Router` (method + path; `{id}` only matches digits; known path with wrong method → 405, unknown → 404), `HttpException`, `Database` (PDO).
- **CORS** (`App::corsHeaders`): public routes `Access-Control-Allow-Origin: *`; `/admin/*` only origins in `allowed_origins`; `/auth/*` only origins in `app_origins` (default `https://rppay.ronipaschoal.com.br`); `/admin/migrate` never gets CORS. The mobile app sends no `Origin`.
- **Two separate account systems**: `Auth` (`admin_users`, `admin_tokens`, 12h tokens; `/admin/setup|login|logout`, `requireUser` wraps every admin route through the `$admin` closure in the router) and `AppAuth` (`app_users`, `app_user_tokens`, 30-day tokens; `/auth/register|login|me|logout`). An admin token is not accepted on `/auth` and vice versa. Tokens are 32 random bytes in hex, stored only as SHA-256; passwords use `password_hash`; login always verifies a hash (timing); 5 wrong passwords lock the account for 15 min; per-IP limits use `REMOTE_ADDR` only (`login_attempts`, `app_auth_attempts`; wrong migration tokens count too) and answer 429.
- **Resources with drafts** (`Resource.php`, `Resources.php`): abstract `Resource` implements list (public/admin), create, update, delete, reorder, publish and discard; `NavigationMenus` and `DrawerItems` only define `table()`, `columns()`, `validate()` and `toPublic()`. The published version lives in `navigation_menus` / `drawer_items`; every admin change is stored in `item_drafts` (`status` `new`/`modified`/`deleted`, `data` = draft columns in JSON) until `POST .../{id}/publish` or `.../discard`. Public routes return only published, active items. `Validator` collects per-field errors and throws a single 422. `WebViewHosts::ALLOWED` is the webview allowlist (must match `rppay`'s `WebViewConstants.allowedHosts` and `rppay_admin`'s `WebViewHosts.allowed`).
- **Preview tokens** (`Preview.php`, `PreviewTokens`): `POST /admin/preview-token` (admin token) → `{token, expiresAt}` valid for 60 min, stored as SHA-256 in `preview_tokens`. `GET /menus?preview=<token>` / `GET /drawer-items?preview=<token>` return the draft version in the public format; a missing/unknown/expired token gives 401 `Pré-visualização expirada` (never a silent fallback to published).
- **Migrations** (`Migrator.php`): files `api/migrations/NNNN_description.sql` (four digits, then `[a-z0-9_]`; today `0001_initial` … `0004_drafts`) applied in name order and recorded in `schema_migrations`; statements split on `;` outside strings/backticks/comments (no `DELIMITER`, procedures or triggers); stops at the first error; `GET_LOCK` prevents concurrent runs (409). `POST /admin/migrate` (class `Migrations`) needs `migration_token` (404 when empty). Rules: additive and idempotent only (`CREATE TABLE IF NOT EXISTS`, ...), never edit a migration already in `dev`/`main` (add a new one), and pick the next free number (check open PRs too: e.g. rppay_api#13, still a draft, adds `0005`).
- **Security headers** (`api/.htaccess`): HTTP→HTTPS redirect (except `/.well-known/`), HSTS, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'`, `nosniff`; blocks `config.php`, `config.example.php`, `*.sql` and `.ftp-deploy-sync-state.json`; `api/migrations/.htaccess` denies everything. Dates are stored and compared in UTC.

## Don'ts

- **Never commit `api/config.php`** (it's in `.gitignore`; CI generates it) or any secret/token/password; `config.example.php` holds only placeholders.
- Never point `TEST_DB_NAME` at a real database: the test runner drops all its tables.
- Don't edit or renumber migrations that are already on `dev` or `main`.
- Don't return internal error details in responses (log them with `error_log`).
- Don't send a body-less `POST` from scripts/clients to the hosted API (ModSecurity 406): send `{}` with `Content-Type: application/json`.
