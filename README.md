# RP Pay API

**PHP + MySQL** API that stores the bottom bar items and the side menu (drawer) items of the [RP Pay](https://github.com/ronipaschoal/rppay) app. It is part of the same **personal study of Flutter and Artificial Intelligence**: it is the backend that lets the app's navigation change without publishing a new version of the app.

Deployed at [`https://api.rppay.ronipaschoal.com.br`](https://api.rppay.ronipaschoal.com.br) (production) and [`https://dev.api.rppay.ronipaschoal.com.br`](https://dev.api.rppay.ronipaschoal.com.br) (development). See [Environments](#-environments).

> 🚧 **Project in development**
>
> This project is used as a lab, together with the app and the admin panel, and may change as the study evolves.

## 📱 About the project

The API has four kinds of routes:

* **Public** (read-only, read by the app): the active bottom bar menus and the active drawer items, in order.
* **App accounts** (`/auth`, used by the app): registration, login, current user and logout of the app's end users. These accounts are completely separate from the admins.
* **Account** (`/account` and `/pix`, used by the app with the app token): balance, statement, deposit and Pix payments of the logged-in user.
* **Admin** (login required, used by the admin panel): create, edit, delete, activate/deactivate and reorder those items, as **drafts** that are published item by item.

Currently, the project includes:

* Public routes `GET /menus` and `GET /drawer-items`
* App end-user registration and login with a token (valid for 30 days), separate from the admins
* Real account balance per app user, stored in integer cents, with a statement (deposits and Pix sent)
* Deposit by the user (for now it only adds the value to the account) and simulated Pix to any key (CPF, CNPJ, email, phone or random key), confirmed with the account password
* Limits of R$ 10.000,00 per deposit and per Pix, and the balance never goes negative
* Idempotent deposit and Pix (`Idempotency-Key` header): a retry returns the original result instead of applying twice
* Admin login with a token (valid for 12 hours)
* Login lockout after 5 wrong passwords in a row (for 15 minutes), for admins and app users
* Per-IP limits: 10 failed logins per 15 minutes, and 10 registrations per hour
* Webview urls only accepted if they are `https` and from a domain the app opens
* Full CRUD and reordering for menus and drawer items
* Drafts: admin changes only reach the app after each item is published (see [Drafts and publishing](#-drafts-and-publishing))
* Read-only preview tokens (1 hour) so the admin simulator can show the draft version
* Per-field validation, with all errors returned together
* Open CORS on the public routes, restricted to the configured origins on the `/admin`, `/auth`, `/account` and `/pix` routes
* Creation of the first admin through a setup route that can be turned off
* Database migrations applied automatically on every deploy (`POST /admin/migrate`)
* Integration tests against a test MySQL/MariaDB database
* Automatic FTP deployment with GitHub Actions, to production (`main`) and development (`dev`)

## 🔗 Related projects

RP Pay is split into three repositories:

| Project | What it does | Relation to this API |
| ------- | ------------ | -------------------- |
| [`rppay`](https://github.com/ronipaschoal/rppay) | Flutter app (the fictional bank) | Reads `GET /menus` and `GET /drawer-items` on startup; users sign up and log in through `/auth`, and see the balance, deposit and send Pix through `/account` and `/pix` |
| [`rppay_api`](https://github.com/ronipaschoal/rppay_api) | This API (PHP + MySQL) | Stores the data |
| [`rppay_admin`](https://github.com/ronipaschoal/rppay_admin) | Flutter web panel | Edits the data through the `/admin` routes |

```text
rppay (app) ──/menus, /drawer-items, /auth, /account, /pix──▶ rppay_api ◀──/admin/... (token)── rppay_admin (panel)
                                                                  │
                                                                MySQL
```

## 🏗️ Architecture

The API uses no framework and no external dependencies (no Composer). Every request goes through a single **front controller** (`api/index.php`), which loads the classes in `api/src/` and calls `App::run`.

* **`App`** builds the router, handles CORS and turns exceptions into JSON responses. Unexpected errors go only to the server log; the response carries just `Erro interno` ("internal error").
* **`Router`** matches method + path; `{id}` only accepts numeric ids. A known path with the wrong method gives 405, an unknown path gives 404.
* **`Resource`** is the CRUD base class: list (public and admin), create at the end of the list, edit, delete, reorder, publish and discard, all on drafts. Each resource (`NavigationMenus`, `DrawerItems`) only defines its table, its validation and its public JSON format.
* **`Validator`** collects errors per field and throws a single 422 at the end.
* **`Auth`** handles admin setup, login, logout and token verification.
* **`AppAuth`** does the same for the app's end users: registration, login, current user and logout, with its own tables. An admin token is not accepted on `/auth` and an app token is not accepted on `/admin`.
* **`Accounts`** handles the app user's account: balance, statement, deposit and Pix. Every balance change runs in one database transaction that locks the account row (`SELECT ... FOR UPDATE`) and inserts the statement row together. **`PixKeys`** validates and normalizes the Pix keys.
* **`PreviewTokens`** creates and checks the simulator's preview tokens.
* **`Migrator`** applies the pending files of `api/migrations/`, in order, and records them in `schema_migrations`. **`Migrations`** is the `POST /admin/migrate` route that the deploy calls.

### Security

* Passwords stored with `password_hash` (bcrypt). The hash is redone on login if the default algorithm changes.
* The login token is random (32 bytes, in hex) and the database stores only its **SHA-256**.
* Login verifies a hash even when the user doesn't exist, so the response time doesn't reveal which users exist. App passwords use a fixed bcrypt cost (12), the same as the dummy hash used for that check.
* Failed logins and registrations are limited per IP (`REMOTE_ADDR`) in fixed windows. Registrations with an email that already exists also count, so the 409 can't be used to check emails in bulk. The app and admin limits are kept apart, so one doesn't block the other.
* Urls are only accepted if they are absolute `http(s)` urls, which rejects `javascript:` and the like.
* Webview urls (the `url` of a `webview` menu and the `actionValue` of a `webview` drawer item) must also be `https` and have a host in the webview allowlist (see [Webview allowlist](#webview-allowlist)). External links (`external_link`) are opened outside the app and are not limited to that list.
* Besides the per-user lockout, each IP may fail the login 10 times in 15 minutes (for any username, existing or not); after that the login responds 429 until the window ends. The IP is `REMOTE_ADDR` only (`X-Forwarded-For` is ignored, since anyone can send it). Wrong `/admin/migrate` tokens count in the same limit (table `login_attempts`).
* `api/.htaccess` sends every request to `index.php`, so `src/`, `migrations/` and `config.php` are never served directly. It also blocks downloading `config.php`, `config.example.php`, any `.sql` file and the deploy state file (`.ftp-deploy-sync-state.json`), even without `mod_rewrite`; `migrations/` also has its own `.htaccess` with `Require all denied`.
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
│   ├── migrations/               # 🗃️ NNNN_description.sql, applied by POST /admin/migrate
│   │   └── .htaccess             # Require all denied: the .sql files are never served
│   └── src/
│       ├── App.php               # Routes, CORS and error handling
│       ├── Auth.php              # Admin setup, login, logout and token verification and per-IP limit
│       ├── AppAuth.php           # App users: registration, login, current user and logout
│       ├── Account.php           # Balance, statement, deposit and Pix (Accounts and PixKeys)
│       ├── Migrator.php          # Migration runner and the /admin/migrate route
│       ├── Http.php              # Request, Response, Router, HttpException and Database (PDO)
│       ├── Preview.php           # Preview tokens of the admin simulator
│       ├── Resource.php          # Generic CRUD + Validator
│       └── Resources.php         # NavigationMenus and DrawerItems
│
├── database/
│   └── seed.sql                  # Initial menus and items (the ones the app had hardcoded)
│
├── tests/
│   └── run.php                   # 🧪 Integration tests
│
└── .github/workflows/main.yaml   # 🔄 CI/CD: lint, tests and FTP deploy
```

### Database

| Table | Contents |
| ----- | -------- |
| `navigation_menus` | Bottom bar menus (`type`, `label`, `icon`, `route`, `url`, `position`, `active`): the **published** version |
| `drawer_items` | Drawer items (`kind`, `label`, `icon`, `color`, `action`, `action_value`, `position`, `active`): the **published** version |
| `item_drafts` | Pending changes of both tables (`resource`, `item_id`, `status` = `new`/`modified`/`deleted`, `data` = the draft columns in JSON) |
| `preview_tokens` | Preview tokens of the admin simulator (SHA-256 only), valid for 1 hour |
| `admin_users` | Admins (username, password hash, failed attempts, lockout) |
| `admin_tokens` | Login tokens (SHA-256 only), with expiry |
| `app_users` | App end users (name, email in lowercase and unique, password hash, failed attempts, lockout) |
| `app_user_tokens` | App login tokens (SHA-256 only), with expiry |
| `accounts` | One row per app user: `balance_cents` (BIGINT, never negative), wrong password counter and lockout for Pix and account deletion |
| `account_transactions` | Statement: `type` (`deposit`/`pix_out`), `amount_cents`, `balance_after_cents`, `pix_key` and `pix_key_type` (Pix only), `description`, `idempotency_key` (unique per user) and the hash of the request, `created_at` |
| `app_auth_attempts` | Per-IP counters for the `/auth` routes (`login` failures and `register` attempts), in fixed windows |
| `login_attempts` | Failed admin logins per IP (`ip`, `failed_attempts`, `window_started_at`), for the per-IP limit (also wrong migration tokens) |
| `schema_migrations` | Migrations already applied (`version` = file name, `applied_at`), created by the runner |

The tables are created by the files in `api/migrations/` (see [Migrations](#-migrations)).

## 🌐 Routes

| Method | Route | Auth | Description |
| --- | --- | --- | --- |
| GET | `/menus` | – | Active published bottom bar menus, in order (`?preview=<token>`: the draft version) |
| GET | `/drawer-items` | – | Active published drawer items, in order (`?preview=<token>`: the draft version) |
| POST | `/auth/register` | – | `{name, email, password}` → 201 `{token, expiresAt, user}` |
| POST | `/auth/login` | – | `{email, password}` → `{token, expiresAt, user}` |
| GET | `/auth/me` | app token | `{user}` of the token |
| POST | `/auth/logout` | app token | Invalidates the token (204) |
| DELETE | `/auth/me` | app token + password | `{password}` → 204: deletes the account and all its data (see [Account deletion](#account-deletion)) |
| GET | `/account` | app token | `{balanceCents}` of the user |
| GET | `/account/transactions` | app token | Statement, newest first: `?limit=` (1–50, default 20) and `?before=<id>` → `{items, nextBefore}` |
| GET | `/account/transactions/{id}` | app token | One transaction of the user (the receipt); someone else's gives 404 |
| POST | `/account/deposits` | app token | `{amountCents}` + `Idempotency-Key` → 201 with the transaction |
| POST | `/pix/payments` | app token | `{amountCents, key, keyType?, description?, password}` + `Idempotency-Key` → 201 with the transaction |
| POST | `/admin/setup` | setup token | Creates the first admin |
| POST | `/admin/login` | – | `{username, password}` → `{token, expiresAt}` |
| POST | `/admin/logout` | token | Invalidates the token |
| POST | `/admin/migrate` | migration token | Applies the pending migrations (called by the deploy) |
| POST | `/admin/preview-token` | token | `{token, expiresAt}` for the simulator (201, valid for 1 hour) |
| GET / POST | `/admin/menus` | token | Lists everything (with drafts) / creates at the end (as a draft) |
| PUT / DELETE | `/admin/menus/{id}` | token | Edits (full body) / deletes, in the draft |
| PUT | `/admin/menus/order` | token | `{ids: [...]}` with every id, in the new order (draft) |
| POST | `/admin/menus/{id}/publish` | token | Publishes the item's draft |
| POST | `/admin/menus/{id}/discard` | token | Discards the item's draft |

The `/admin/drawer-items...` routes are the same as the `/admin/menus...` ones.

`/admin` routes require `Authorization: Bearer <token>`. The token is valid for 12 hours. Five wrong passwords in a row lock that user's login for 15 minutes, and 10 failures from the same IP in 15 minutes block the login from that IP (429). Errors come as `{"error": "...", "fields": {"field": "..."}}` (`fields` only on validation, status 422).

### App accounts (`/auth`)

Registration and login return the same body. `expiresAt` is in UTC; the token is valid for 30 days:

```json
{"token": "<64 hex characters>", "expiresAt": "2027-01-25T12:00:00Z", "user": {"id": 1, "name": "Maria da Silva", "email": "maria@example.com"}}
```

`GET /auth/me` returns `{"user": {"id": 1, "name": "...", "email": "..."}}`. Send the app token as `Authorization: Bearer <token>`.

* **Registration**: `name` with 2 to 100 characters (extra spaces are removed), a valid `email` up to 191 characters and a `password` with 10 to 72 characters. The password confirmation is checked only in the app. The email is stored trimmed and in lowercase, so `Maria@Example.com` and `maria@example.com` are the same account. Invalid data gives 422 with `fields`; an email that already has an account gives 409 (with `fields.email`).
* **Login**: `email` (any case) and `password`. A wrong email or password gives 401 `{"error": "E-mail ou senha inválidos"}`, the same for both. Missing fields give 422.
* **Limits**: 5 wrong passwords in a row lock the account for 15 minutes. Per IP, 10 failed logins in 15 minutes or 10 registrations in 1 hour give 429 until the window ends.
* **Logout** always responds 204 and deletes the token sent, if any.
* Missing, unknown, expired or revoked tokens give 401 on `/auth/me`.

#### Account deletion

`DELETE /auth/me` with the app token and `{"password": "..."}` deletes the user and everything tied to them (the `app_users` row, every session in `app_user_tokens`, the `accounts` row with its Pix lockout and the whole statement in `account_transactions`, including the idempotency keys) in one database transaction that first locks the account row, and responds 204 with no body. It's what the app's "Excluir conta" calls (Google Play requires in-app account deletion). Afterwards every token of the user gives 401 and the email can be registered again. The per-IP counters in `app_auth_attempts` are not tied to the user and expire with their window.

* Missing password → 422 (`fields.password`); a body that isn't a JSON object → 400; no/invalid token → 401.
* **Wrong password → 403** `Senha incorreta` (the session is still valid). It shares the Pix password counter: 5 wrong passwords in a row (Pix or deletion) block **both** for 15 minutes (429), so a stolen token gets no extra guesses. Login is not affected.
* CORS as the other `/auth` routes (`DELETE` is in `Access-Control-Allow-Methods`).

### Account, deposit and Pix (`/account`, `/pix`)

Money is always an **integer number of cents** (`amountCents: 12345` is R$ 123,45); floats and strings are rejected. Every account starts at R$ 0,00 (accounts that existed before migration `0005` too). Transaction format (the body of `POST /account/deposits`, `POST /pix/payments` and `GET /account/transactions/{id}`, and each item of the statement):

```json
{"id": 42, "type": "pix_out", "amountCents": 12345, "balanceAfterCents": 987655, "pixKey": "52998224725", "pixKeyType": "cpf", "description": "Almoço", "createdAt": "2026-12-27T12:00:00Z"}
```

`amountCents` is always positive; `type` says whether it came in (`deposit`) or went out (`pix_out`). On deposits, `pixKey`, `pixKeyType` and `description` are `null`. The statement is `{"items": [...], "nextBefore": 41}`: pass `nextBefore` as `?before=` to get the next page; it is `null` on the last one.

* **Limits**: the amount must be greater than zero and at most R$ 10.000,00 (`1000000`) per deposit and per Pix (422 with `fields.amountCents`). A Pix bigger than the balance gives 422 `{"error": "Saldo insuficiente"}`: the balance never goes negative (the table also has a `CHECK`).
* **Concurrency**: the balance update and the statement insert run in one database transaction that locks the account row (`SELECT ... FOR UPDATE`), so two requests at the same time wait for each other and the second one sees the new balance.
* **Idempotency**: `POST /account/deposits` and `POST /pix/payments` require the `Idempotency-Key` header (1 to 64 letters, numbers, `-` or `_`; the app sends a new UUID per attempt), otherwise 400. The key is stored with the transaction, unique per user. Repeating the request with the same key returns the original transaction (201, with `Idempotent-Replayed: true`) and doesn't apply it again; the same key with different data gives 422. Failed requests store nothing, so they can be retried with the same key.
* **Pix (simulated)**: accepts any valid key and only debits the sender; nobody receives the money, not even when the key belongs to another user. `keyType` is optional (`cpf`, `cnpj`, `email`, `phone` or `random`); without it, the type is detected from the format. Keys are stored normalized:

  | Type | Accepted | Stored as |
  | --- | --- | --- |
  | `cpf` | 11 digits, with or without `.` and `-`, valid check digits | `52998224725` |
  | `cnpj` | 14 digits, with or without `.`, `/` and `-`, valid check digits | `11222333000181` |
  | `email` | valid email up to 77 characters | lowercase |
  | `phone` | Brazilian mobile: `+55`, area code and 9 digits starting with 9 (without `+55`, it is added when `keyType` is `phone`) | `+5511987654321` |
  | `random` | UUID | lowercase |

  `description` is optional, up to 140 characters.
* **Password**: the Pix needs the account `password` (checked with `password_verify`). A wrong password gives **403** `{"error": "Senha incorreta"}` (not 401: the session is still valid). Five wrong passwords in a row block the user's Pix for 15 minutes (429), even with the right password; the login and the other users are not affected. The right password resets the counter.
* Missing, unknown or expired tokens give 401; admin tokens are not accepted.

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

In the admin routes, each item also has `id`, `position` and `active`, plus the draft fields (see below).

## 📝 Drafts and publishing

The columns of `navigation_menus` and `drawer_items` are the **published** version, the one the app reads. Everything the admin does (create, edit, delete, activate/deactivate, reorder) only changes the **draft**, stored in `item_drafts`. Each item is then published (or its draft discarded) on its own.

| `status` | Meaning | `published` | `draft` | Public routes |
| --- | --- | --- | --- | --- |
| `published` | No pending change | object | `null` | show the item |
| `new` | Created in the admin, never published | `null` | object | **don't** show it |
| `modified` | Published, with pending changes | object | object | show the published version |
| `deleted` | Deletion pending | object | `null` | still show the item |

Admin item (`GET /admin/menus`, and the body of create, edit, publish and discard):

```json
{
  "id": 1, "type": "page", "label": "Início", "icon": "home", "route": "home", "position": 0, "active": true,
  "status": "modified",
  "published": {"type": "page", "label": "Home", "icon": "home", "route": "home", "position": 0, "active": true},
  "draft": {"type": "page", "label": "Início", "icon": "home", "route": "home", "position": 0, "active": true}
}
```

The top-level fields are the draft values (what will be published); for `deleted` and `published` items they are the published values. `published` and `draft` have the same fields, without `id`. The admin list is in the draft order.

Rules:

* **Create** inserts the row with `status: new`; the app doesn't see it until it is published.
* **Edit** validates the body like before (including the webview allowlist) and saves it as the draft. If the draft becomes equal to the published version, the draft is dropped (`published` again). Editing an item with a pending deletion gives 409.
* **Delete** of a `new` item removes it at once; of a published item, sets `status: deleted` (the app keeps showing it). Deleting again responds 204.
* **Reorder** saves the new `position` in the draft of each item whose position changed (sending the same order changes nothing; items with a pending deletion are skipped). Publishing an item applies only its own position, so until every moved item is published two items may have the same position: ties are broken by `id`.
* **Publish** (`POST .../{id}/publish`): `new`/`modified` → the draft columns become the published ones (200 with the item); `deleted` → the row is removed (204). Without a draft: 409.
* **Discard** (`POST .../{id}/discard`): `modified`/`deleted` → back to the published version (200 with the item); `new` → the item is removed (204). Without a draft: 409.

### Preview (admin simulator)

`POST /admin/preview-token` (admin token) returns `{"token": "<64 hex>", "expiresAt": "2027-01-01T13:00:00Z"}` (201). The token only reads: with it, `GET /menus?preview=<token>` and `GET /drawer-items?preview=<token>` return, in the same public format, the **draft** version (drafts applied, new items included, pending deletions and inactive items left out, in the draft order). A missing, unknown or expired token gives **401** (`Pré-visualização expirada`): it never falls back to the published version silently. The CORS of these routes stays open. Only the SHA-256 is stored, and expired tokens are removed when a new one is created. Since the tokens live in the database, a token only works on the API that created it: the production admin previews the production app and the dev admin the dev app.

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
cat api/migrations/*.sql | mariadb rppay && mariadb rppay < database/seed.sql
cp api/config.example.php api/config.php   # and fill it in
php -S 127.0.0.1:8000 -t api api/index.php
```

### Configuration (`api/config.php`)

`config.php` is local and listed in `.gitignore`: never commit it. Copy `config.example.php` and fill in:

| Key | Contents |
| --- | -------- |
| `db` | Database `host`, `port`, `name`, `user` and `password` |
| `allowed_origins` | Origins allowed to call the `/admin` routes (the admin panel; in development, for example `http://localhost:8081`) |
| `app_origins` | Origins allowed to call the `/auth`, `/account` and `/pix` routes (the app on the web; in development, for example `http://localhost:8080`). The mobile app sends no `Origin` and doesn't need it. When the key is missing, only `https://rppay.ronipaschoal.com.br` is allowed |
| `setup_token` | Only needed to create the first admin. When empty, the `/admin/setup` route responds 404 |
| `migration_token` | Token of `POST /admin/migrate`. When empty, the route responds 404 |
| `environment` | `production` (default) or `development`; outside production every response has `X-Robots-Tag: noindex, nofollow` |

To point the app or the panel at the local API, run them with `--dart-define=API_BASE_URL=http://127.0.0.1:8000`.

## 🧪 Tests

The integration tests in `tests/run.php` call `App::handle` against a test MySQL/MariaDB database. On every run, **all** tables of the `TEST_DB_NAME` database are dropped and recreated by running the migrations of `api/migrations/` (with the real `Migrator`) + `seed.sql`. That's why the database name must end in `_test`:

```bash
TEST_DB_PASSWORD=<password> php tests/run.php
```

Available variables (with their defaults): `TEST_DB_HOST` (`127.0.0.1`), `TEST_DB_PORT` (`3306`), `TEST_DB_NAME` (`rppay_test`), `TEST_DB_USER` (`rppay`) and `TEST_DB_PASSWORD` (empty).

There are 313 checks (all passing in CI), in groups: public routes, authentication (setup, login, lockout, CORS), per-IP login limit, menus CRUD (including the webview allowlist), drawer CRUD, drafts (migration on a database with existing items, editing, creating and deleting, preview tokens, publish and discard, order), app accounts (registration, login, session, CORS, lockout and limits), account and Pix (auth required, balance, deposit, limits, zero and negative amounts, idempotent retries, Pix keys, insufficient funds, wrong password and its lockout, statement pages, receipts, row locking, CORS), account deletion (auth, password and shared lockout, everything deleted, other users untouched, CORS), migrations (runner and `/admin/migrate` route), environments and logout.

## 🗃️ Migrations

Every change to the database is a file in `api/migrations/`, named `NNNN_description.sql` (four digits, then lowercase letters, digits and `_`): `0001_initial.sql`, `0002_login_attempts.sql`... They are applied in name order, and each applied file is recorded in the `schema_migrations` table, so it never runs twice in the same database.

The folder is inside `api/` because only `api/` is deployed. It is never served: `.htaccess` rewrites every request to `index.php`, and `migrations/.htaccess` (`Require all denied`) plus the `.sql` rule in `api/.htaccess` block it even without `mod_rewrite`.

### Adding a migration

1. Create the next file, for example `api/migrations/0006_description.sql` (today the last one is `0005_accounts.sql`). One file can have several statements separated by `;`.
2. **Additive and idempotent only**: `CREATE TABLE IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS` (MariaDB), new tables and columns with defaults. Nothing that drops or renames what the deployed code still uses, and nothing that fails if it runs twice.
3. **Never edit a migration that is already in `main` or `dev`**: it has already run there. Fix it with a new file.
4. Run the tests (they build the test database from the migrations) and open the PR.

Rules of the runner:

* It runs file by file and statement by statement, and **stops at the first error**: the file that failed and the following ones are not recorded, and the next call tries again from there.
* In MySQL/MariaDB, DDL (`CREATE`, `ALTER`...) commits implicitly, so a file that fails halfway may leave its first statements applied. That is why the files must be idempotent: after the fix, running again is safe.
* Statements are split at the `;` outside strings, backticks and comments. There is no `DELIMITER`: no procedures or triggers.
* A lock (`GET_LOCK`) prevents two runs at the same time (the second one gets 409).
* The new code is uploaded a few seconds before the migrations run, so a version that depends on a new table may answer 500 during that window.

### `POST /admin/migrate`

Requires `Authorization: Bearer <migration_token>` (the `migration_token` key of `config.php`, generated from the `MIGRATION_TOKEN` secret). Without that key, the route responds 404. It is server-to-server only: no CORS, not even for the admin origins. Wrong tokens count in the same per-IP limit as the admin login (10 in 15 minutes give 429).

| Status | Body |
| --- | --- |
| 200 | `{"applied": ["0003_app_users.sql"], "pending": []}` |
| 401 / 404 / 429 | `{"error": "..."}` |
| 409 | `{"error": "Outra migração está em andamento"}` |
| 500 | `{"error": "Falha ao aplicar a migração", "failed": "0003_app_users.sql", "applied": [...]}` (the database error only goes to the server log) |

To run it manually:

```bash
curl --fail-with-body -sS -X POST https://api.rppay.ronipaschoal.com.br/admin/migrate \
  -H "Authorization: Bearer <MIGRATION_TOKEN>" \
  -H 'Content-Type: application/json' -d '{}'
```

The empty JSON body is required: the hosting's ModSecurity rejects a `POST` without a body with 406.

The first run in production only records `0001` and `0002` (their tables already exist there) and creates the app account tables of `0003`.

`0004_drafts.sql` only creates the `item_drafts` and `preview_tokens` tables: the existing items stay published and the app sees no change.

`0005_accounts.sql` creates the `accounts` and `account_transactions` tables and an account with R$ 0,00 for every app user that already exists (new users get theirs on the first `/account` or `/pix` call).

## 🔄 CI/CD

The `.github/workflows/main.yaml` workflow runs on push and pull request to `main` and `dev`, and can also be run manually:

1. **Test**: with PHP 8.1 (the minimum supported version) and a MySQL 8.0 service, runs `php -l` on every file and then `tests/run.php`.
2. **Deploy** (only on `main` and `dev`, outside pull requests, after the tests), in the GitHub environment of the branch (`production` or `development`):
   1. generates `api/config.php` from the secrets and variables;
   2. uploads the `api/` folder via FTP, without `config.example.php`;
   3. calls `POST <API_URL>/admin/migrate` with the `MIGRATION_TOKEN` secret and prints the JSON response (never the token). It retries for about 30 seconds only on connection errors, 404 and 502–504, and fails the job on any other error. Without the `MIGRATION_TOKEN` secret the step is skipped with a warning.

   Two deploys of the same environment never run at the same time.

## 🌍 Environments

Branch flow: `feature/*` → `dev` → `main`.

| Environment | Branch | API | Admin panel | App (web) | Database |
| --- | --- | --- | --- | --- | --- |
| `production` | `main` | `https://api.rppay.ronipaschoal.com.br` | `https://admin.rppay.ronipaschoal.com.br` | `https://rppay.ronipaschoal.com.br` | production database |
| `development` | `dev` | `https://dev.api.rppay.ronipaschoal.com.br` | `https://dev.admin.rppay.ronipaschoal.com.br` | `https://dev.rppay.ronipaschoal.com.br` | its own database |

The deploy job uses the GitHub environment of the branch. A secret or variable defined in the environment wins over the repository one; what the environment doesn't define falls back to the repository. That's why production keeps working with the repository secrets, and development only has to define what is different. The development API answers with `X-Robots-Tag: noindex, nofollow`.

### Secrets

| Secret | Repository (production) | `development` environment |
| --- | --- | --- |
| `FTP_SERVER` | FTP host | only if different |
| `FTP_USERNAME`, `FTP_PASSWORD` | FTP account of the `api.rppay` folder | FTP account of the `dev.api.rppay` folder |
| `DB_HOST` | usually `localhost` | only if different |
| `DB_NAME`, `DB_USER`, `DB_PASSWORD` | production database | development database |
| `SETUP_TOKEN` | only for creating the first admin | only if the dev database has no admin |
| `MIGRATION_TOKEN` | long random text | another long random text |
| `ADMIN_ORIGINS` | `https://admin.rppay.ronipaschoal.com.br` (several separated by commas) | use the variable below |
| `APP_ORIGINS` | optional: origins of the `/auth` routes (when empty, `https://rppay.ronipaschoal.com.br`) | use the variable below |

### Variables

| Variable | Default (when not defined) | `development` environment |
| --- | --- | --- |
| `ADMIN_ORIGINS` | the `ADMIN_ORIGINS` secret | `https://dev.admin.rppay.ronipaschoal.com.br` |
| `APP_ORIGINS` | the `APP_ORIGINS` secret, or `https://rppay.ronipaschoal.com.br` | `https://dev.rppay.ronipaschoal.com.br` |
| `API_URL` | `https://api.rppay.ronipaschoal.com.br` | `https://dev.api.rppay.ronipaschoal.com.br` |
| `FTP_SERVER_DIR` | `./` | only if the FTP account doesn't point to the subdomain folder |

`environment` in `config.php` comes from the branch (`main` → `production`, otherwise `development`), not from a secret.

### First deployment

1. On the hosting, create the `api.rppay.ronipaschoal.com.br` subdomain, the MySQL database and an FTP account pointing to the subdomain folder.
2. Add the secrets above (including `MIGRATION_TOKEN`) and push (or run the workflow manually). The deploy creates the tables through the migrations.
3. In phpMyAdmin, run `database/seed.sql` once.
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
