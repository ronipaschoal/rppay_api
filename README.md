# RP Pay API

**PHP + MySQL** API that stores the bottom bar items and the side menu (drawer) items of the [RP Pay](https://github.com/ronipaschoal/rppay) app. It is part of the same **personal study of Flutter and Artificial Intelligence**: it is the backend that lets the app's navigation change without publishing a new version of the app.

Deployed at [`https://api.rppay.ronipaschoal.com.br`](https://api.rppay.ronipaschoal.com.br).

> 🚧 **Project in development**
>
> This project is used as a lab, together with the app and the admin panel, and may change as the study evolves.

## 📱 About the project

The API has two kinds of routes:

* **Public** (read-only, read by the app): the active bottom bar menus and the active drawer items, in order.
* **Admin** (login required, used by the admin panel): create, edit, delete, activate/deactivate and reorder those items.

Currently, the project includes:

* Public routes `GET /menus` and `GET /drawer-items`
* Admin login with a token (valid for 12 hours)
* Login lockout after 5 wrong passwords in a row (for 15 minutes)
* Per-IP login limit: 10 failures in 15 minutes (for any user) → 429
* Webview urls only accepted if they are `https` and from a domain the app opens
* Full CRUD and reordering for menus and drawer items
* Per-field validation, with all errors returned together
* Open CORS on the public routes, restricted to the configured origins on the `/admin` routes
* Creation of the first admin through a setup route that can be turned off
* Integration tests against a test MySQL/MariaDB database
* Automatic FTP deployment with GitHub Actions

## 🔗 Related projects

RP Pay is split into three repositories:

| Project | What it does | Relation to this API |
| ------- | ------------ | -------------------- |
| [`rppay`](https://github.com/ronipaschoal/rppay) | Flutter app (the fictional bank) | Reads `GET /menus` and `GET /drawer-items` on startup |
| [`rppay_api`](https://github.com/ronipaschoal/rppay_api) | This API (PHP + MySQL) | Stores the data |
| [`rppay_admin`](https://github.com/ronipaschoal/rppay_admin) | Flutter web panel | Edits the data through the `/admin` routes |

```text
rppay (app) ──GET /menus, /drawer-items──▶ rppay_api ◀──/admin/... (token)── rppay_admin (panel)
                                              │
                                            MySQL
```

## 🏗️ Architecture

The API uses no framework and no external dependencies (no Composer). Every request goes through a single **front controller** (`api/index.php`), which loads the classes in `api/src/` and calls `App::run`.

* **`App`** builds the router, handles CORS and turns exceptions into JSON responses. Unexpected errors go only to the server log; the response carries just `Erro interno` ("internal error").
* **`Router`** matches method + path; `{id}` only accepts numeric ids. A known path with the wrong method gives 405, an unknown path gives 404.
* **`Resource`** is the CRUD base class: list (public and admin), create at the end of the list, edit, delete and reorder. Each resource (`NavigationMenus`, `DrawerItems`) only defines its table, its validation and its public JSON format.
* **`Validator`** collects errors per field and throws a single 422 at the end.
* **`Auth`** handles setup, login, logout and token verification.

### Security

* Passwords stored with `password_hash` (bcrypt). The hash is redone on login if the default algorithm changes.
* The login token is random (32 bytes, in hex) and the database stores only its **SHA-256**.
* Login verifies a hash even when the user doesn't exist, so the response time doesn't reveal which users exist.
* Urls are only accepted if they are absolute `http(s)` urls, which rejects `javascript:` and the like.
* Webview urls (the `url` of a `webview` menu and the `actionValue` of a `webview` drawer item) must also be `https` and have a host in the webview allowlist (see [Webview allowlist](#webview-allowlist)). External links (`external_link`) are opened outside the app and are not limited to that list.
* Besides the per-user lockout, each IP may fail the login 10 times in 15 minutes (for any username, existing or not); after that the login responds 429 until the window ends. The IP is `REMOTE_ADDR` only (`X-Forwarded-For` is ignored, since anyone can send it).
* `api/.htaccess` sends every request to `index.php`, so `src/` and `config.php` are never served directly. It also blocks downloading `config.php`, `config.example.php` and the deploy state file (`.ftp-deploy-sync-state.json`), even without `mod_rewrite`.
* `api/.htaccess` also redirects HTTP to HTTPS (301, same host and path), except `/.well-known/`, so the hosting's certificate validation (AutoSSL) keeps working. And it sends these headers on every response:

  | Header | Value |
  | ------ | ----- |
  | `Strict-Transport-Security` | `max-age=31536000` (only on HTTPS responses) |
  | `X-Frame-Options` | `DENY` |
  | `Referrer-Policy` | `no-referrer` |
  | `Content-Security-Policy` | `default-src 'none'; frame-ancestors 'none'` (the API only returns JSON) |
  | `X-Content-Type-Options` | `nosniff` |
* Dates are always stored and compared in UTC.

## 📂 Project structure

```text
rppay_api/
├── api/                          # 🌐 Folder deployed to the server (subdomain root)
│   ├── .htaccess                 # HTTPS redirect, security headers, rewrites everything to index.php
│   ├── index.php                 # Front controller: loads src/ and config.php
│   ├── config.example.php        # Template for config.php (the real config.php is not versioned)
│   └── src/
│       ├── App.php               # Routes, CORS and error handling
│       ├── Auth.php              # Setup, login, logout and token verification
│       ├── Http.php              # Request, Response, Router, HttpException and Database (PDO)
│       ├── Resource.php          # Generic CRUD + Validator
│       └── Resources.php         # NavigationMenus and DrawerItems
│
├── database/
│   ├── schema.sql                # Tables (can be run more than once)
│   ├── seed.sql                  # Initial menus and items (the ones the app had hardcoded)
│   └── migration-2026-12-login-attempts.sql  # Creates login_attempts on existing databases
│
├── tests/
│   └── run.php                   # 🧪 Integration tests
│
└── .github/workflows/main.yaml   # 🔄 CI/CD: lint, tests and FTP deploy
```

### Database

| Table | Contents |
| ----- | -------- |
| `navigation_menus` | Bottom bar menus (`type`, `label`, `icon`, `route`, `url`, `position`, `active`) |
| `drawer_items` | Drawer items (`kind`, `label`, `icon`, `color`, `action`, `action_value`, `position`, `active`) |
| `admin_users` | Admins (username, password hash, failed attempts, lockout) |
| `admin_tokens` | Login tokens (SHA-256 only), with expiry |
| `login_attempts` | Failed logins per IP (`ip`, `failed_attempts`, `window_started_at`), for the per-IP limit |

`schema.sql` already creates `login_attempts`. On a database created before it existed, run `database/migration-2026-12-login-attempts.sql` (phpMyAdmin > SQL) **before** deploying the version that uses it: without the table, `POST /admin/login` fails with 500. It can be run more than once.

## 🌐 Routes

| Method | Route | Auth | Description |
| --- | --- | --- | --- |
| GET | `/menus` | – | Active bottom bar menus, in order |
| GET | `/drawer-items` | – | Active drawer items, in order |
| POST | `/admin/setup` | setup token | Creates the first admin |
| POST | `/admin/login` | – | `{username, password}` → `{token, expiresAt}` |
| POST | `/admin/logout` | token | Invalidates the token |
| GET / POST | `/admin/menus` | token | Lists everything / creates at the end |
| PUT / DELETE | `/admin/menus/{id}` | token | Edits (full body) / deletes |
| PUT | `/admin/menus/order` | token | `{ids: [...]}` with every id, in the new order |

The `/admin/drawer-items...` routes are the same as the `/admin/menus...` ones.

`/admin` routes require `Authorization: Bearer <token>`. The token is valid for 12 hours. Five wrong passwords in a row lock that user's login for 15 minutes, and 10 failures from the same IP in 15 minutes block the login from that IP (429). Errors come as `{"error": "...", "fields": {"field": "..."}}` (`fields` only on validation, status 422).

### Menu (`/menus`)

```json
{"type": "page", "label": "Home", "icon": "home", "route": "home"}
{"type": "webview", "label": "Card", "icon": "credit_card", "url": "https://...?name={user.firstName}"}
{"type": "drawer", "label": "Menu", "icon": "menu"}
```

Only the field for the chosen type is stored: `route` for `page`, `url` for `webview`. The other one is discarded.

### Webview allowlist

The app only opens webviews from a fixed list of hosts (`WebViewConstants.allowedHosts` in [`rppay`](https://github.com/ronipaschoal/rppay), `lib/core/constants/web_view_constants.dart`). So that an item is never saved and then silently not opened, the API checks the same list on create/edit: a `webview` menu `url` or a `webview` drawer item `actionValue` must be `https` and its host must be in the list, otherwise the response is 422 with the allowed domains in the field's message. Today the list is:

* `webview.ronipaschoal.com.br`

The list lives in `WebViewHosts::ALLOWED` (`api/src/Resource.php`) and follows the app's rules: exact host, or `*.example.com` for any subdomain (not the bare domain). **Change both lists together.** Items saved before this check are not changed.

### Drawer item (`/drawer-items`)

```json
{"kind": "item", "label": "Início", "icon": "home", "action": "tab", "actionValue": "home"}
{"kind": "item", "label": "Sair da conta", "icon": "logout", "color": "#D32F2F", "action": "logout"}
{"kind": "section", "label": "Conta"}
{"kind": "divider"}
```

Actions: `tab` (route of a tab), `webview` (url opened in the app), `external_link` (url opened outside the app), `snackbar` (message), `logout`.

The color is optional (on `item` and `section`), in `#RRGGBB` format, and is stored in uppercase. Urls may contain placeholders such as `{user.firstName}`, which the app replaces with the user's data.

In the admin routes, each item also has `id`, `position` and `active`.

## 🛠️ Technologies

| Technology | Usage |
| ---------- | ----- |
| PHP 8.1+ (`pdo_mysql`) | Language, no framework and no Composer |
| MySQL 5.7+ / MariaDB 10.3+ | Database |
| Apache with `mod_rewrite` | Server (`.htaccess`) |
| GitHub Actions | Lint, tests and deploy |
| FTP-Deploy-Action | Uploads the `api/` folder to the hosting |
| Claude Code | Development support with AI |

## 🤖 Artificial Intelligence

Like the app, this API was developed with the support of **Claude Code**, as a study and implementation tool, while maintaining technical ownership of the decisions and code produced.

## 🚀 Getting started

### Prerequisites

* PHP 8.1+ with `pdo_mysql`
* MySQL 5.7+ or MariaDB 10.3+

### Running the project

Clone the repository:

```bash
git clone https://github.com/ronipaschoal/rppay_api.git
cd rppay_api
```

Create the databases and run the local server (example with Homebrew and MariaDB; replace `<password>` with a password of your own):

```bash
brew install php mariadb && brew services start mariadb
mariadb -e "CREATE DATABASE rppay; CREATE DATABASE rppay_test;
  CREATE USER 'rppay'@'localhost' IDENTIFIED BY '<password>';
  GRANT ALL ON rppay.* TO 'rppay'@'localhost';
  GRANT ALL ON rppay_test.* TO 'rppay'@'localhost';"
mariadb rppay < database/schema.sql && mariadb rppay < database/seed.sql
cp api/config.example.php api/config.php   # and fill it in
php -S 127.0.0.1:8000 -t api api/index.php
```

### Configuration (`api/config.php`)

`config.php` is local and listed in `.gitignore`: never commit it. Copy `config.example.php` and fill in:

| Key | Contents |
| --- | -------- |
| `db` | Database `host`, `port`, `name`, `user` and `password` |
| `allowed_origins` | Origins allowed to call the `/admin` routes (the admin panel; in development, for example `http://localhost:8081`) |
| `setup_token` | Only needed to create the first admin. When empty, the `/admin/setup` route responds 404 |

To point the app or the panel at the local API, run them with `--dart-define=API_BASE_URL=http://127.0.0.1:8000`.

## 🧪 Tests

The integration tests in `tests/run.php` call `App::handle` against a test MySQL/MariaDB database. On every run, the tables of the `TEST_DB_NAME` database are dropped and recreated with `schema.sql` + `seed.sql`. That's why the database name must end in `_test`:

```bash
TEST_DB_PASSWORD=<password> php tests/run.php
```

Available variables (with their defaults): `TEST_DB_HOST` (`127.0.0.1`), `TEST_DB_PORT` (`3306`), `TEST_DB_NAME` (`rppay_test`), `TEST_DB_USER` (`rppay`) and `TEST_DB_PASSWORD` (empty).

There are 64 checks, in groups: public routes, authentication (setup, login, lockout, CORS), per-IP login limit, menus CRUD (including the webview allowlist), drawer CRUD and logout.

## 🔄 CI/CD

The `.github/workflows/main.yaml` workflow runs on push and pull request to `main`, and can also be run manually:

1. **Test**: with PHP 8.1 (the minimum supported version) and a MySQL 8.0 service, runs `php -l` on every file and then `tests/run.php`.
2. **Deploy** (only outside pull requests, after the tests): generates `api/config.php` from the repository secrets and uploads the `api/` folder via FTP, without `config.example.php`. Two deploys never run at the same time.

### GitHub Actions secrets

| Secret | Example |
| --- | --- |
| `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD` | FTP account for the `api.rppay` subdomain folder |
| `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | Hosting MySQL database (`DB_HOST` is usually `localhost`) |
| `ADMIN_ORIGINS` | `https://admin.rppay.ronipaschoal.com.br` (several separated by commas) |
| `SETUP_TOKEN` | Long random text, only for creating the first admin |

### First deployment

1. On the hosting, create the `api.rppay.ronipaschoal.com.br` subdomain, the MySQL database and an FTP account pointing to the subdomain folder.
2. In phpMyAdmin, run `database/schema.sql` and then `database/seed.sql`. (A database created before `login_attempts` existed only needs `database/migration-2026-12-login-attempts.sql`.)
3. Add the secrets above and push (or run the workflow manually).
4. Create the admin. The username accepts 3 to 60 letters, numbers, dots, hyphens or underscores; the password needs 10 or more characters:

   ```bash
   curl -X POST https://api.rppay.ronipaschoal.com.br/admin/setup \
     -H 'Content-Type: application/json' \
     -d '{"setupToken": "<SETUP_TOKEN>", "username": "<username>", "password": "<password with 10+ characters>"}'
   ```

   The route only works while no admin exists. After that, it responds 409.

5. Delete the `SETUP_TOKEN` secret and run the deploy again: without it, the `/admin/setup` route no longer exists.

## 📌 Status

**In development 🚧**

This project is a personal lab and may undergo architecture, implementation, and feature changes as new concepts are studied and applied.

---

## 👨‍💻 Author

**Roni Paschoal**

Software Developer with experience building applications using Flutter and other software development technologies.

[GitHub](https://github.com/ronipaschoal)

[LinkedIn](https://www.linkedin.com/in/roni-paschoal/)
