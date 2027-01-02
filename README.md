# AgronomyTas

AgronomyTas is a farm map editor: areas, fence types, a divider, livestock records,
photos and history. Native PHP and JavaScript. No build step for development;
`bin/build-dist.sh` makes a minified bundle in `dist/`.

To embed the editor in another page, set its options and add data, see
[EMBEDDING.md](EMBEDDING.md).

## License

AgronomyTas is released under the MIT Open Source License. See [LICENSE](LICENSE).

## Requirements

- PHP 8.0 or newer with PDO MySQL, sessions, JSON, mbstring, OpenSSL,
  `password_hash`/`password_verify` and `random_bytes`
- PHP Sodium only when you set `update_public_key` to require signed app updates, or when you run `bin/sign-release.php`
- MySQL 8.0 or MariaDB 10.4
- A web server that runs PHP
- `mail()` for password reset links and email two-step sign-in (optional for
  local use; set `mail.log_file` to capture messages in a file instead)

The app checks these on the install and login pages, and warns when JavaScript
is off.

## Set up the database

### 1. Create the database and the user

Log in as an administrator and run:

```sql
CREATE DATABASE IF NOT EXISTS `pasture_editor`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'pasture'@'127.0.0.1' IDENTIFIED BY 'change-me';
GRANT ALL PRIVILEGES ON `pasture_editor`.* TO 'pasture'@'127.0.0.1';
FLUSH PRIVILEGES;
```

`schema-check.php` and `live-schema-check.php` make and drop temporary
databases named `pasture_*_check_*`. Give the user `CREATE` and `DROP` rights
for them, or run the checks with an administrator login:

```sql
GRANT CREATE, DROP ON `pasture\_%`.* TO 'pasture'@'127.0.0.1';
```

On a fresh local machine, `bin/setup-db.sh` does this step. It makes a random
password and writes `core/config.local.php`. It needs a root MySQL login.

### 2. Create the tables

The app creates the tables itself. `lib/FarmStore.php::ensureSchema()` runs on
the first API request, and it fills a new farm with example data.

To make the tables by hand instead, run the example file through the loader:

```bash
php bin/load-schema.php
```

The loader fills `{{database}}` and `{{prefix}}` in `schema.sql` from the
connection settings. Use `--database=` and `--prefix=` to choose others.
`schema.sql` lists all tables, their fields and their keys.

`farm_meta` holds the schema version and a `demo_seeded` flag. The API updates
an old database to the current `SCHEMA_VERSION` on its first request, so the
example data is seeded once and not again after an empty map is saved. Schema
version 23 adds the record `yield_amount` and `yield_unit` fields for harvest
yields. Version 24 adds the treatment rule `dose_days` field for the second
dose reminder. Version 25 adds pasture cover and cover date fields on
areas, a target sale weight on animals, spray and fertiliser product fields
with re-entry and harvest withholding dates, scouting issue fields on records,
reminder assignee, completion and proof fields, and `reminder` and `record`
photo owners. Version 26 gives each gate a stable `id`, so printed QR labels
still open the right gate after gates move, are removed or are reordered; gates
from older versions get an id when the database upgrades. Version 27 adds the
`users`, `password_resets` and `feature_flags` tables for SQL accounts, password
resets and manager feature switches. Version 22 adds the
`maintenance` reminder kind. Version 21 adds the farm
`timezone` field. Version 20 adds token scope, expiry
and last used IP fields, webhook secret rotation time, and the
`notification_deliveries` table. Version 44 adds garden bed detail fields on
areas, the `tree` category, the `garden_plantings`, `garden_harvests`,
`irrigation_zones`, `plant_types`, `plant_groups` and `plant_type_changes`
tables, and the `can_manage_plants` user option. Version 45 adds `chemical_id`,
`pest_name`, `pest_count`, `affected_pct`, `follow_up_on` and
`follow_up_reminder_id` fields on records, and the `pest` reminder kind.
Version 46 adds the record `chemical_qty` field for chemical stock subtraction
and the `default_rate`, `reentry_days` and `withhold_days` fields on chemical
stock records for treatment presets. Version 47 adds the `area_sections`,
`soil_tests`, `soil_test_depths` and `soil_applications` tables for monitoring
sections and soil and nutrition tracking.

### 3. Set the connection

Copy this to `core/config.local.php` and change the values:

```php
<?php
return [
    'dsn' => 'mysql:host=127.0.0.1;dbname=pasture_editor;charset=utf8mb4',
    'user' => 'pasture',
    'password' => 'change-me',
    'prefix' => 'farm_',
    // Server login. Accounts are kept in the SQL users table.
    'auth' => [
        'mode' => 'login',
        'session_name' => 'farm_editor_session',
        'idle_timeout' => 1800,
        'absolute_timeout' => 43200,
        'max_failed' => 5,
        'lockout_seconds' => 300,
        'ip_max_failed' => 20,
        'ip_lockout_seconds' => 600,
        'share_secret' => 'change-this-secret',
        'users' => [
            'maya' => [
                'name' => 'Maya Chen',
                'role' => 'editor',
                'password_hash' => password_hash('change-me', PASSWORD_DEFAULT),
                'farms' => [1],
            ],
        ],
    ],
    'photos' => [
        // Optional photo folder and public URL. Empty uses uploads/photos.
        // For a CMS, use its media folder, for example:
        // 'dir' => '/var/www/AuroraCMS/media/farm-photos',
        // 'url' => '/AuroraCMS/media/farm-photos',
        'quota_bytes' => 52428800,
    ],
    // Optional OpenWeatherMap forecast source for the map weather widget.
    // provider: forecast (5-day key) or onecall (One Call 3.0 key, 8 days).
    // 'weather' => [
    //     'openweather_api_key' => 'change-me',
    //     'provider' => 'forecast',
    //     'key_secret' => 'change-this-secret',
    //     'cache_seconds' => 600,
    //     'stale_seconds' => 86400,
    //     'request_limit' => 10, // Provider calls per farm and action each minute. 0 turns it off.
    // ],
    // Optional automatic backup folder (default is beside the site folder)
    // and number of copies to keep. For a CMS, use its media folder, for example
    // 'dir' => '/var/www/AuroraCMS/media/farm-backups'.
    // 'backups' => [
    //     'dir' => '',
    //     'keep' => 7,
    // ],
    // Optional retention limits in days. Set a value to 0 to keep that data.
    // 'retention' => [
    //     'auth_log_days' => 365,
    //     'history_days' => 730,
    //     'client_ops_days' => 30,
    //     'snapshot_days' => 90,
    // ],
];
```

`core/config.php` uses the built-in defaults, then the environment variables
`FARM_DSN`, `FARM_DB_USER`, `FARM_DB_PASSWORD`, `FARM_TABLE_PREFIX`,
`FARM_AUTH_MODE`, `FARM_AUTH_USERS`, `FARM_SESSION_NAME`,
`FARM_AUTH_IDLE_TIMEOUT`, `FARM_AUTH_ABSOLUTE_TIMEOUT`, `FARM_AUTH_MAX_FAILED`,
`FARM_AUTH_LOCKOUT_SECONDS`, `FARM_AUTH_IP_MAX_FAILED`,
`FARM_AUTH_IP_LOCKOUT_SECONDS`, `FARM_SHARE_SECRET`, `FARM_PHOTO_DIR`,
`FARM_PHOTO_URL`, `FARM_PHOTO_QUOTA_BYTES`,
`FARM_OPENWEATHER_API_KEY`, `FARM_WEATHER_PROVIDER`, `FARM_WEATHER_KEY_SECRET`,
`FARM_WEATHER_CACHE_SECONDS`, `FARM_WEATHER_STALE_SECONDS`, `FARM_OPENWEATHER_BASE_URL`,
`FARM_BACKUP_DIR`, `FARM_BACKUP_KEEP`, `FARM_BACKUP_KEY`,
`FARM_BACKUP_REMOTE_URL`, `FARM_BACKUP_REMOTE_TOKEN`,
`FARM_NOTIFY_EMAIL`, `FARM_NOTIFY_FROM`, `FARM_NOTIFY_WEBHOOK`, `FARM_NOTIFY_TOKEN`,
`FARM_RETENTION_AUTH_LOG_DAYS`, `FARM_RETENTION_HISTORY_DAYS`,
`FARM_RETENTION_CLIENT_OPS_DAYS`, `FARM_RETENTION_SNAPSHOT_DAYS`,
`FARM_RETENTION_SENSOR_READINGS_DAYS`,
`FARM_INSTALL_KEY` and the optional `FARM_UPDATE_PUBLIC_KEY`,
then the values in `core/config.local.php`. The local file wins, and it can set only
some of the values. Keep `core/config.local.php` out of version control.

### Standalone install and accounts

A fresh copy opens the install page when you request the site root or the login page. `index.php` is the only PHP file in the app root. The other pages, the API, the router and the config files live in `core/`. Clean URLs use the mod_rewrite rules in `.htaccess` or the same routes in `core/router.php`: `/install`, `/login`, `/logout`, `/account`, `/forgot-password`, `/reset-password`, `/login-background`, `/users`, `/users/add`, `/users/{id}`, `/reports`, `/chemical-stock`, `/feed-stock`, `/soil`, `/equipment`, `/sensors`, `/rainfall`, `/plants`, `/docs`, `/docs/{slug}` and `/api`. `/plant-settings` still opens the Plants page. `/preferences` and `/features` redirect to `/account#site-settings`. GET and HEAD requests to older `.php` addresses redirect with 301 to the clean URL and keep the query string; `/api.php` and `/index.php` still work directly. Unknown paths show a friendly 404 page with links to the map, sign in and docs.
The installer adds the redirect from HTTP to HTTPS to `.htaccess` when the install page itself runs over HTTPS (directly or behind a proxy with `X-Forwarded-Proto: https`), and removes it when the page runs over HTTP. The install page says which case applies.
When `core/config.local.php` exists or the database already has tables, `/install` is locked and answers `403`. Set `FARM_INSTALL_KEY` and type it in the setup key field to run the installer again. Links and emails use `site_url` in config, else `allowed_hosts` when set, else the request host after a safe-host check. Set `allowed_hosts` or `site_url` when the site runs behind a proxy.
The page checks PHP 8 and the required PHP functions, shows a warning when
JavaScript is off, and asks for the database details and the first
administrator account. It creates the database when needed, writes
`core/config.local.php` with `auth.mode = login`, makes the tables and seeds the
example farm with showcase data for the main features, plus example photos, share links, a backup snapshot, an API token, a webhook and alert history. The seeded share links and API token never expire, so the examples stay valid. It does not create a demo account. A manager can create a read-only account on the Users page with the `demo` role and a normal password.

Demo role limits: a `demo` account can sign in with its password and read only the farms a manager allows, including the example share link list (without visitor IP addresses) and the backup snapshot list. It cannot open the users page, site settings, sign-in log, active sessions, API tokens or webhooks (`403 The demo account cannot open account data.`), cannot change farm data, cannot use full backup download, and does not publish presence. The editor clears saved farm data in the browser for a `demo` session. **Sign out** stays visible and works like a normal account sign-out, returning to `/login?logged_out=1`.

Accounts live in the SQL `users` table. Passwords use `password_hash()` and
`password_verify()` through `lib/password_compat.php`, so PHP versions without
the built-in functions can use the fallbacks. `auth.users` in
`core/config.local.php` still works as a fallback for older setups; SQL users take
precedence.

- **Sign in and sign out:** `/login` and `/logout` (or `core/login.php` and `core/logout.php`). `index.php` redirects
to the install page or the sign-in page when needed. The login page has a
  show-password checkbox, keeps the username after a wrong password, and can
  resend an email 2FA code after a 30 second wait. Login, install, reset and
  user edit forms mark the fields that failed with `aria-invalid`,
  `aria-describedby` and focus, and linked pages share the show-password toggle.
- **For documentation:** `/docs` and `/docs/{slug}` (`core/docs.php`) serve public help pages matching the login page style and linked from the guest header, main menu and footer. The `example-farm` page explains the seeded photos, share links, backup snapshot, API token, webhook and alert history. Headings get stable IDs with copy-link anchors, and wide docs tables are focusable scroll regions. The getting-started page includes an Nginx example.
- **Settings page:** `core/account.php` lets a user choose a theme (Light, Dark or
  High contrast). Managers also see the **Site settings** group with the feature
  flags, app updates, weather API key, login page background and **Farm tools**
  editor preferences, backup and offline controls. User details, passwords and email
  two-step sign-in are edited by a manager on the user edit page.
- **Password reset:** `core/forgot-password.php` emails a one-time link to
  `core/reset-password.php`. The link expires after `mail.reset_ttl` seconds, works
  once, and ends older sessions.
- **Email two-step sign-in:** a manager turns this on or off for a user on the
  user edit page. When enabled, `core/login.php` sends a 6-digit code by email after
  the password check. The code expires after `auth.two_factor_ttl`
  seconds and allows `auth.two_factor_max_attempts` tries.
- **Manager users pages:** `core/admin-users.php` lists accounts; `core/admin-user.php`
  creates and edits accounts with username, display name, email, password,
  role, farm access, active state, 2FA and the **Allow this user to manage plants**
  option. Farm access uses a tag field with a dropdown of all farms. Each farm tag
  has a remove button. Only a manager with access to all farms can change farm
  access.
- **Manager site settings:** `core/account.php` handles the manager posts from
  the Settings page and turns `weather`, `sharing`, `backup`, `reports`,
  `api_tokens`, `webhooks`, `notifications` and `offline_maps` on or off. The
  old `/preferences` and `/features` paths redirect to `/account#site-settings`. The API refuses disabled resources with
  `403 feature_disabled` and sends `X-Farm-Features`; the editor hides those
  controls.
- **App updates:** only a manager can check or install an update. Managers can
  check the GitHub repository for the latest release in
  **Settings → Site settings → Updates** (`/account#updates`). **Update to latest
  release** downloads the release ZIP from GitHub and installs it. A manager can
  also download the release archive from GitHub and upload the ZIP by hand. No
  key or other setting is needed. `lib/FarmUpdater.php` saves the package in
  `updates/`, checks that a downloaded archive `VERSION` matches the GitHub tag,
  copies the archive `dist/` files over the app files while keeping
  `core/config.local.php`, uploads and backups, and keeps a backup of the
  replaced files in `updates/` (the three newest backups stay). It removes files
  from the previous update that the new release no longer ships, then deletes the
  package and temporary extract files. The `updates/` folder is blocked from web
  access. The Updates page disables **Update to latest release** when the last
  check shows the copy is up to date, asks for confirmation before an update, and
  the audit log records whether the update was downloaded or uploaded. Pushing a
  tag in the form `v1.2.0` that matches `VERSION` runs
  `.github/workflows/release.yml`. The workflow builds `dist/`, runs
  `bin/check-all.sh` and publishes a GitHub release with
  `AgronomyTas-v1.2.0.zip`, which holds the `dist/` folder.
  Optional signed check: set `update_public_key` in config or
  `FARM_UPDATE_PUBLIC_KEY` to require a valid Ed25519 signature in
  `dist/SHA256SUMS.sig` and a matching `dist/SHA256SUMS` file list. Run
  `php bin/sign-release.php --generate` once for a key pair. Set the secret as
  `FARM_UPDATE_SIGNING_KEY` in GitHub Actions repository secrets to make the
  release workflow sign `dist/` before it makes the ZIP. To sign a local folder,
  run `FARM_UPDATE_SIGNING_KEY=... php bin/sign-release.php path/to/dist` before
  you zip it. With a public key set, an unsigned package or a changed file is
  refused.
- **Login page background:** managers can upload or remove a background image
  in **Settings → Site settings** (`/account#site-settings`), and choose its focal point and a light,
  normal or strong dark overlay. The page shows a live crop and overlay preview.
  A new image is optional when a background already exists, so focal point and
  overlay changes can be saved alone. JPEG, PNG, WebP and GIF files up to 8 MB
  are allowed. The server resizes the image to a maximum of 2560 x 1680,
  rotates it by EXIF orientation, strips metadata and saves it as JPEG. The file
  is kept in `uploads/login/` and served to the public at `/login-background`
  with ETag revalidation; the stored file is not served directly. Set
  `FARM_LOGIN_BG_DIR` to choose another storage folder.

Set `mail.from` (and `mail.from_name` if wanted) in `core/config.local.php` so mail
can be sent. For local tests, set `mail.log_file` or `FARM_MAIL_LOG` to a file
path and messages are appended there instead.

`auth.mode` chooses how the API checks access:

- `login` (default in `core/config.php`, and used by `core/install.php` and `core/config.example.php`): built-in PHP session
  login with the SQL `users` table. The standalone pages use this mode. Only signed-in users can change farm data. When
  the editor is embedded without the standalone page, it shows a sign-in dialog
  after a `401 auth_required` reply and a **Sign out** button when a user is
  signed in. Sign out warns when changes wait or shape edits are unsaved, clears
  the loaded farm, shape drafts, farm history, saved shapes, offline data and
  waiting queue, then asks for sign in again. Browser settings such as area
  units and map style stay. With the standalone page, sign out returns to
  `login?logged_out=1`.
- `cms`: the CMS starts the session and sets `$_SESSION['farm_user']`.
- `open`: read-only without sign-in. The API refuses `POST`, `PATCH` and `DELETE` with `401 auth_required`, and the editor opens with the `viewer` role. Use API tokens for server-side writes. Do not use open mode on a public site with real data.

Any other mode falls back to `login`, so a bad setting does not open the API.
Each user has a `role` (`viewer`, `worker`, `editor` or `manager`) and `farms`: a list of
farm ids or `*` for every farm. A worker can add or edit animals, area records,
animal records, weights, photos and reminders, but cannot edit farm settings,
areas, fences, saved views, imports, exports or backups, or delete items. The
server checks the role and farm on every request. Write requests also need the
`X-Farm-Request: 1` header.

Sessions end after `idle_timeout` seconds without activity or after
`absolute_timeout` seconds in total. After `max_failed` wrong passwords from the
same user and IP, sign-in is locked for `lockout_seconds`. After
`ip_max_failed` wrong passwords from one IP across any usernames, sign-in from
that IP is locked for `ip_lockout_seconds`. A locked reply is a `429` with code
`login_locked` and a `retry_after` value; the editor shows the wait time and
disables the button. The `farm_auth_log` table keeps sign-in, sign-out, failed
try, lockout, expired session and refused role events. A manager can open
**Open sign-in log** in **Settings → Farm tools → Security**. The log filters by event, user
and date range, pages older rows with a cursor, and exports the filtered rows
as CSV. **Active sessions** in the same box lists the signed-in devices for the
account, marks this device and can sign out another session or every other
device. A revoked session gets `401 session_revoked` and must sign in again.
The app removes old audit, history, result, snapshot, session and presence rows
by the retention limits once a day when it sets up the schema.

Each signed-in server session also gets a CSRF token. The server sends it in the
`X-Farm-CSRF` response header, and every non-GET write must send it back in
`X-Farm-CSRF`. The editor keeps the latest token from responses and sends it on
writes, including sign out. Open mode needs no token.

Signed share links use HMAC tokens with `share_secret`, the farm id, an expiry,
a link id and a revoke version. A share link is read-only and works without
login for GET and HEAD requests. It cannot read `share`, `sessions`,
`calendar`, `history`, `backup` or `auth-log` and cannot write. Creating a link
needs edit permission and `POST ?resource=share` with `expires_days` and
optional `label`, `view_name`, `layers`, `hide_notes` and `passcode`.
`GET ?resource=share` lists the farm links with expiry, creator, layers,
hidden-notes flag, passcode state, open count, first and last use time and last
IP. A passcode link needs `X-Farm-Share-Passcode` on each read; a missing or
wrong value returns `403 share_passcode_required` or `share_passcode_invalid`.
Wrong passcode tries are limited for each link and address. A locked link
returns `429 share_passcode_locked` with `retry_after`. `PATCH ?resource=share&id=ID`
changes the label, expiry or passcode of an existing link. Wrong passcodes,
link creates, edits and revokes are written to the sign-in log.
The link layers limit the visible features, records, photos and animal area
links, and hidden notes blank notes, captions and health notes. Revoking one
link uses `DELETE ?resource=share&id=ID`; revoking every link uses
`DELETE ?resource=share` without an id. An expired or revoked link returns
`403 share_invalid`; a write with a share token returns `403 share_read_only`.
A private calendar feed uses a signed token with `kind=calendar`.
`GET ?resource=calendar` returns its state and URL, `POST` turns it on or
rotates the link, and `DELETE` turns it off. The link serves an ICS file without
login at `GET ?resource=calendar&token=...`.

### Upgrade by hand

To update from v1.0.2 to v1.0.3, copy the files from the 1.0.3 `dist/` folder
over the app folder by hand. The v1.0.2 release has the old update mechanism,
which needs a signing key and cannot download or install v1.0.3 from Settings.
After v1.0.3 is installed, later updates work from the Settings page. For any
manual update, copy the contents of `dist/` over the app folder on the server. Do not copy or replace `core/config.local.php`. Keep your
`uploads/`, `backups/` and `updates/` folders, and keep the same file owner and
permissions. Reload the page once. The app then makes a pre-upgrade database
backup when the schema changes and upgrades the tables itself. Manual copies do
not remove files from an older version and have no rollback. Files from an older
version that stay behind do no harm.

### 4. Open the editor

Keep the standalone `AuroraToasts` project next to this folder for local source
tests. The runtime files also live in `vendor/aurora-toasts`, so a clean checkout
can build without the other folder. The source pages use the link
`vendor/aurora-toasts` to load its toast files. The built `dist/` folder has the
toast code bundled, so it does not need that project.

The sign-in page is its own page (`core/login.php`). In login mode, the editor page,
API, editor scripts, styles, icons, uploads and service worker are closed until
a user signs in. Serve the folder with the root `index.php` (it uses the router
in `core/router.php`):

```bash
php -S 127.0.0.1:8790 index.php
```

The router checks the PHP session before it sends any editor file, and sends an
unsigned visitor to `/login`. It also applies the clean URL routes, 301
redirects from old `.php` addresses and the friendly 404 page. Apache uses the
included `.htaccess` rules. The getting-started docs page has a complete Nginx
`server` block: send static requests and unknown paths to `core/router.php` with the
`file` query string, hide `core/` and the other private folders, and send `.php` requests to PHP-FPM.
Open mode still serves files without sign-in for local development and the
existing embed pages.

## Build a dist folder

`bin/build-dist.sh` makes a `dist/` folder that runs on its own:

- `farm-editor.js`: the editor scripts, combined and minified
- `farm-editor.css`: the editor styles and the vendor styles, minified
- `icons/` and `vendor/`: the files the editor loads at run time
- `index.php`: the only PHP file in the root, the protected editor page
- `core/`: the standalone pages, documentation, login background image endpoint,
  API, settings and router (`core/login.php`, `core/logout.php`, `core/install.php`,
  `core/account.php`, `core/forgot-password.php`, `core/reset-password.php`,
  `core/login-background.php`, `core/admin-users.php`, `core/admin-user.php`,
  `core/admin-features.php`, `core/reports.php`, `core/chemical-stock.php`, `core/feed-stock.php`, `core/soil.php`,
  `core/rainfall.php`, `core/plant-settings.php`, `core/photos.php`, `core/docs.php`, `core/api.php`, `core/router.php`)
- `assets/icon-192.png`, `assets/icon-512.png`,
  `assets/icon-maskable-512.png`, `assets/apple-touch-icon.png`: app icons
- `core/router.php` and `.htaccess`: the sign-in gate for editor files, clean URL routes, old-URL redirects and the friendly 404 page
- `core/api.php`, `core/config.php`, `core/config.example.php` and `lib/`: the PHP API, SQL
  accounts, feature flags and settings
- `schema.sql` and `bin/`: database setup and upgrade tools plus the
  `send-reminders.php` cron script, ready to run from `dist/`
- `index.html`: a small fallback that sends the browser to `index.php`
- `VERSION`: the app version (currently `1.0.4`), shown next to the title at the top of the left panel
- `version.txt`: the build stamp of this folder

```bash
bin/build-dist.sh
```

The stamp has the build time in UTC and a short fingerprint of the script and
the style file, for example `2026-12-14.0930-1a2b3c4`. A browser that shows an
old stamp has an old page in its cache.

The script needs [bun](https://bun.sh) to combine and minify. Set `BUN` to the
program if it is not on the path.

To run `dist/`, serve the folder with PHP and the router, then open it in a
browser:

```bash
php -S 127.0.0.1:8790 -t dist dist/index.php
```

A fresh copy shows the install page. Enter the database details and the first
administrator account, or copy `dist/core/config.example.php` to
`dist/core/config.local.php` first and set the database login. A rebuild keeps an
existing `dist/core/config.local.php`.

## Tables

All tables use the prefix from `prefix`. The default is `farm_`.

| Table | Holds |
| --- | --- |
| `farm_farms` | One row per farm. `area_unit` (`acres`, `hectares`, `sqm`) and `distance_unit` (`m`, `ft`) are the farm's saved units. `label_mode` (`hover`, `always`, `off`) is the farm's saved label choice. `saved_views` is JSON for up to 20 saved map views. `archived_at` hides archived farms from the normal list. |
| `farm_meta` | Settings as name and value rows: `schema_version`, `demo_seeded` and the share secret and revoke versions. |
| `farm_features` | Areas and fences. `points` is JSON text: `[[lat, lng], ...]`. `grazing_days`, `rest_days` and `rest_since` hold the grazing rotation plan. Garden beds use `garden_status`, `bed_type`, `bed_height_cm`, `bed_material`, `sun_exposure`, `soil_type`, `soil_ph`, `mulch`, `enclosure_type` and `frost_protection`. |
| `farm_livestock` | Animals. `area_id` points at a feature, or is NULL. `area_since` and `move_on` hold the grazing rotation dates. `status` (`active`, `sold`, `dead`, `transferred`), `status_date`, `status_note`, `dam_id` and `sire_id` hold the lifecycle record. |
| `farm_records` | Grazing, crop, spray, harvest, water and irrigation records for an area. `version` checks stale edits and `deleted_at` keeps rows in the bin. |
| `farm_photos` | Photos of an area or an animal. Files are stored at `uploads/photos/` by default, or in the folder set by `photos.dir`, with a small preview. Deleting a photo removes its row and file. |
| `farm_history` | Activity log for the editor, including areas, animals, farm settings, records, reminders, photos, CSV and GeoJSON imports. `batch_id` groups rows from one bulk action or one `X-Farm-Batch` bulk edit request header. |
| `farm_reminders` | Planting, harvest and care reminders, with an optional area or animal link, repeat days and a done flag. `deleted_at` keeps rows in the bin. |
| `farm_animal_records` | Weight and treatment records for each animal. Treatment rows can keep `medicine`, `dose`, `withdrawal_until`, `meat_withdrawal_until` and `milk_withdrawal_until`. `version` checks stale edits and `deleted_at` keeps rows in the bin. |
| `farm_client_ops` | Result of an offline operation id (`X-Farm-Op`), so a repeated send does not add the same change twice. |
| `farm_auth_log` | Sign-in, sign-out, failed try, lockout, expired or revoked session and refused role audit rows. |
| `farm_users` | SQL accounts: username, name, email, role, allowed farms, active flag, `password_hash`, 2FA flag, `can_manage_plants` option, saved theme (`light`, `dark` or `hc`) and last sign-in time. |
| `farm_password_resets` | One-time password reset tokens stored as SHA-256 hashes, with expiry and used time. |
| `farm_feature_flags` | Manager feature switches (`weather`, `sharing`, `backup`, `reports`, `api_tokens`, `webhooks`, `notifications`, `offline_maps`) and update time. |
| `farm_share_links` | Labeled read-only share links for each farm with expiry, view name, creator, revoke time, layers, hide-notes flag, passcode hash and open tracking. |
| `farm_backup_snapshots` | Safety copies saved before a backup restore, up to 10 for each farm. |
| `farm_sessions` | Signed-in session records for the active devices list and session revocation. |
| `farm_presence` | Recent viewers and the area or animal they are looking at. |
| `farm_treatment_rules` | Medicine withdrawal rules by species and medicine, with meat, milk and second dose days. |
| `farm_animal_movements` | Birth, purchase, sale, death, transfer and area move rows for each animal. |
| `farm_chemicals` | Chemical stock: product, active ingredient, batch, quantity, unit, low stock level, expiry date and note. |
| `farm_feed_stock` | Feed stock: feed, type, batch, quantity, unit, low stock level, best before date and note. |
| `farm_equipment` | Equipment: type, brand, model, serial, registration, year, status, ownership, meter, fuel type, service schedule, next due, purchase, warranty, insurance, assigned area and map place, size and rotation. |
| `farm_equipment_service` | Equipment service, repair and inspection records with meter, costs, mechanic and next due hours and date. |
| `farm_equipment_history` | Equipment history entries for changes, use, fuel, moves and notes. |
| `farm_fuel_stock` | Fuel and lubricant stock: fuel type, quantity, unit, capacity, low level, supplier, delivery date and price. |
| `farm_fuel_records` | Fuel in and out ledger: stock item, machine, type, date, quantity, unit, price, total cost, meter reading, area, reference and notes. |
| `farm_sensors` | Registered sensor devices: device ID, name, type, area, place, status, metric units and last seen time. |
| `farm_sensor_readings` | Sensor readings in UTC with named numeric values in JSON, battery percent and signal. |
| `farm_sensor_thresholds` | Low and high alert limits for each sensor and metric. |
| `farm_sensor_alerts` | Open and resolved sensor alerts with value, limit, message and times. |
| `farm_sensor_batches` | Saved reading results keyed by idempotency key so retries do not add rows. |
| `farm_area_sections` | Monitoring sections inside an area: name, section type (`pest`, `bad_soil` or `problem_weed`), grade 1 to 5, centre point, width and height in metres, rotation, last and next check dates and notes. |
| `farm_area_section_history` | Change history for each monitoring section: action, name, type, grade, width, height, notes and time. |
| `farm_soil_tests` | Central lab soil tests with an optional area and section, map point, lab name, sample reference, sampled, received and next due dates and notes. |
| `farm_soil_test_depths` | Depth rows for each soil test: depth start and end in cm, pH, organic carbon, N, P, K, S, Ca, Mg, lime requirement and note. |
| `farm_soil_applications` | Lime and fertiliser inputs for an area and optional section: date, kind, product, quantity, unit, N, P, K, S and lime equivalent percent, and notes. |
| `farm_rainfall` | Rain records for the whole farm or one area, with amount in mm. |
| `farm_garden_plantings` | Plantings for a garden or crop area: crop, variety, count, planted and harvest dates, status, spacing, days between picks and notes. |
| `farm_garden_harvests` | Harvest log for a planting: date, count, weight in kg and notes. |
| `farm_irrigation_zones` | Irrigation zones with an optional area and water asset, emitter rate in L/h, run minutes, interval days, start time, active flag, last run date and notes. |
| `farm_plant_types` | Plants for garden, crop, tree and shrub plants: name, sub species or cultivar, group, growing season, regions, soil types and pH range, water needs, shade and light needs, spacing and row spacing, days to harvest, companion plants, plants to keep apart, notes and version. |
| `farm_plant_groups` | Editable plant groups: name, optional built-in group key and version. |
| `farm_plant_type_changes` | Plant changes sent by a non-manager with the plant option: action (`create`, `update` or `delete`), plant name, JSON payload, base version, who sent it and time. Managers approve or reject each row. |
| `farm_api_tokens` | API token hashes, labels, creators, scope (`read` or `write`), expiry, last use time and IP, and revoke time. |
| `farm_webhooks` | Change webhook URLs, labels, HMAC secrets, secret rotation time, active flag and last call status. |
| `farm_notification_deliveries` | Result of each outside-editor alert attempt for each channel, with status, error and item count. |

An area and a fence line are both rows in `farm_features`. `geometry_type`
says which one it is. `fence_type` is the boundary fence type of an area, or
the type of a fence line. `deleted_at` marks a row that is in the bin.

`gates` is JSON text for the gates on the boundary of an area, or on a fence
line: `id` (a stable id that starts with a letter), `at` (0 to 1 round the
area or along the line), `width` in metres, `swing` (`in` or `out`), `hinge`
(`left` or `right`), `name`, `notes`, `gate_type`, `hinge_type`, `lock_type`,
`condition` (`Good`, `Needs repair` or `Broken`), `condition_on`,
`condition_note`, `condition_log` (up to 20 entries with `on`, `status` and
`note`), `service_on` and `service_days`. On a fence line, `in` means the left
side of the line. Drag a gate on the map to move it. This works on any area or
fence, and the drag selects it. The arrow keys move the chosen gate a small
step, and Shift with an arrow key takes a bigger step. Select a gate to choose
its edge and distance from the corner in metres, step it 0.5 m along the
boundary, zoom to it, copy a gate link, and save gate details. The map shows
the width and name of each gate when there is room. The gate rows warn when a
gate is wider than the edge under it, when two gates overlap or sit too close,
and when a gate service is due. The stored SVG of the feature draws each gate
with `data-role="gate"`.

A gate keeps its place when the area is divided into parts or merged with
other areas: it goes to the part, or to the new place, whose boundary runs
nearest it. A gate goes when no boundary runs near it after the change. If the
server drops a gate, the toast says so.

The **Layers** panel has a **Labels** choice with three settings:

- **On hover**: the name of an area, fence or other item shows while the pointer
  is over it. This is the default.
- **Always**: every item with room on the map shows its name. A small item
  still shows its name while the pointer is over it. The **Names only** box
  makes each label one short line with the name alone.
- **Off**: no names show, even for the selected item.

With **On hover** or **Always**, the selected item also shows its name. A
hovered label comes first, so another label never hides it. When a label
would sit on another one, it moves up, down or to the side. Labels stay
inside the edge of the map. When a name still has no room under **Always**, a
small box at the corner says how many names are hidden (for example,
`+2 names`).

An animal shows its name when it is selected, under **Always**, or while the
pointer is over it. Animal markers draw under the name labels, and a name label
moves clear of a marker.

Each row in the **Layers** panel has an **Aa** button that turns the labels of
that layer on or off. The browser keeps this choice, and the **Names only**
choice.

With **On hover**, a gate shows its width only while it is hovered or selected.
With **Always**, every gate shows its width. With **Off**, the width is hidden,
except for the gate in hand while you add or drag it. A gate width box and a
name label stay clear of each other: a name label moves out of the way, and the
gate width box is left out when it still has no room.

On the map, the **L** key steps through **On hover**, **Always** and **Off**.
The **Layers** panel has a short hint for the **L** key and the touch long
press, and a **Read labels** button. A screen reader hears the name and
detail of the hovered item, of the selected item, and the new label choice.
**Read labels** gives the label choice, and the selected or hovered item with
its gate widths.

A touch screen has no hover, so a tap selects the item at once and shows its
name. Press and hold an item to show its name under the finger. When the map
pans or zooms, labels wait until the view stops, and the hover label clears
until the pointer moves again. The hover lookup follows the shape while a
vertex or the whole item moves, and after the drag or shape edit. A label
text size is measured once and then reused.

The label choice is kept the same way as the area and distance units: on the
farm row (`label_mode`, `label_names_only`, `layer_labels`), and in the
browser. A new visit reads the farm row first, then the browser, then the
default: **On hover**, full labels, and every layer on.

## Follow-up features

- Search in the item list finds areas, fences and water items by name or type.
- A reminder due today or overdue shows an alert. A repeating reminder moves to its next date when marked done. The reminder row has **+1d** and **+7d** snooze buttons. **Calendar** or the **Reminder calendar (.ics)** export saves open, dated reminders as a calendar file.
- **Selecting several items:** hold Shift and drag a box on the map. Hold Ctrl or Cmd and click an area to add it to the selection, or click it again to remove it. The bar and panel offer Delete, Merge and Move. Selected areas show their point handles. Shared corners show a small link mark on the map. A point shared with another area moves there too only when both areas are selected. When several areas are selected, use **Edit one point** to type exact coordinates for one point of one selected area. The **Shared points and edges** block lists shared boundaries and warns about an area that is not selected. Use **Fit selection** to frame every selected item, and **Zoom to point** to move the map close to one point. Use **Link to neighbour corner** to join a point to a nearby corner of another area again. With shape editing on, **Heal boundaries** adds missing corner points to nearby areas so shared edges line up, and the Shared boundary hint warns when shared points will not move with the neighbour. Merge closes part of a shared edge, and the **Close gap up to (m)** field closes a small gap before the join. Division lines follow the existing boundary. To divide along a boundary edge, choose **Follow a boundary edge**.
- **Garden beds and area copies:** in the empty workspace, click **Place Garden Bed** with the other add buttons to show the **Garden bed preset** list (raised, square, in-ground row, wicking, no-dig or container bed), choose a preset, then click the map. Each preset fills the garden details and bed size, and it waits for a click to place. In an area or fence form, **Copy** keeps the one-click copy flow. The copy layout can be **Row** or **Grid**. Set **Copies across**, **Rows down** for a grid, **Gap (metres)** between columns and **Row spacing (metres)** between rows. Tick **Mirror each copy** to flip every copy west to east. A garden or crop bed copy also offers **Copy plantings** to copy its active plantings to the new bed or beds, and **Use today as the planted date** to give the copied plantings a new planted date and harvest date. The row copy, copy undo and turn handle stay the same. A grid makes up to 40 copies at a time.
- **Map panels:** click the handle on either map edge to hide or show that panel, or drag the handle to set its width. With the handle in focus, the left and right arrow keys change the width by 16 px (Shift for 64 px), and Home or a double-click resets the panel to its default width. On a window at least 1101 px wide, the **Reset layout** button in the map toolbar shows both panels at their default widths. Hover or focus a handle to see its name and shortcut, and its width while the panel is open. Press **Esc** to close a tip. On a touch screen, press and hold the handle; a quick tap does not leave a tip open. Press **[** for the left panel and **]** for the right panel. Your user name and role sit at the top left of the right panel, with the **Theme** dropdown on the same line. The dropdown switches between Light, Dark and High contrast; the choice is saved on the signed-in user account, or in this browser without an account. The **Map only** button in the map toolbar hides both panels, and a second click shows them. The editor remembers the panel state and widths in this browser, with separate choices for wide and small screens. When the window gets smaller, a panel shrinks if it would leave less than 240 px for the map. If a panel that holds the focus closes, focus moves to its handle. On a narrow screen the left list slides over the map, and the right handle shows from 701 px up.
- **Global search** sits at the top of the left panel. Press **Ctrl+K** (or **⌘K**) or **/** to focus it. It finds areas and fences, animals, notes, reminders and saved views. Pick a result to open the item, focus the reminder or open the saved view. **Esc** closes the results.
- **Overlap warnings** list grazing, crop and garden areas that cross or overlap in the **Layers** panel. Pick a warning to open the first area. The list updates after drawing, editing, import or sync.
- **Offline auto-retry** schedules a waiting queue flush with backoff (2 s up to 30 s) and shows the next try time and last error in **Settings → Farm tools → Waiting changes**. When the browser supports background sync, the service worker asks open pages to flush when the connection returns.
- Bulk edit changes the selected animals, and a bulk treatment adds one record to each selected animal.
- Water and irrigation assets have a maintenance record block.
- Undo brings back a deleted reminder, record or animal record.
- Offline changes keep their order. A repeated send reuses the first result. An edit saved from an older version (area or animal fields, moves, shape edits, gates, reminders, photo captions, farm settings, farm name or chemical or feed stock) waits for review. Your other waiting changes still sync. **Review** opens a compare screen with your change beside the server version. Each change has **Keep mine**, **Use server** and **Remove**. The compare screen has a Mine or Server choice for each field, so one save can keep some server fields and some of your fields. Shape changes keep the whole shape from one copy. When more than one shape change needs review, the dialog has **Use my shape for all** and **Use server shape for all** buttons.
- A change that fails to sync (for example a duplicate eID or a server error) stays in the queue as a failed change with **Retry** and **Remove**. Unrelated waiting changes still sync while a failed change waits.
- **Settings → Farm tools → Waiting changes** lists each queued change, its state and its own **Retry**, **Remove**, **Compare**, **Keep mine** or **Use server** buttons. A stale online save for an area, animal, reminder, photo caption or farm setting opens the same compare dialog with **Keep my changes** and **Use server copy**. It shows each queued photo size and warns when offline photos pass 1 MB, so you can sync or remove a photo before the browser storage fills.
- Offline edits include areas, fences, animals, reminders, records, animal records, photos, gates, moves, shape edits, farm settings, farm name, divide, merge and removed items. Treatments, weights, movements, area moves, rainfall, chemical stock and feed stock also wait in the queue and sync when the connection returns. Saved offline data keeps rainfall, chemical stock and feed stock rows, so they show after an offline reload. New photos wait in the offline queue and sync when the connection returns. Creating a farm, restoring a backup and importing a CSV file need a connection.
- **Backup** on the **Settings** page (Farm tools) downloads all farm data as one JSON file, including photo image data, monitoring sections, soil tests, soil inputs and the farm settings and saved views. **Restore backup** shows a preview first: the backup file name, before and after counts, and what will change or be removed. After you confirm, it replaces the farm data and first saves a safety snapshot. Backups keep stable IDs, so photos, records, reminders, animal records, movements and rainfall link to the right area or animal even when area names repeat. Old backups without IDs fall back to name matching. **Backup snapshots** lists the last 10 safety copies, restores one after a confirm and deletes one. `POST backup?preview=1` returns the same preview counts, changes and removed items without changing live data. Download, restore and preview need a manager.
- **Bin** on the **Settings** page (Farm tools) lists deleted areas, fences and animals. **Restore** puts an item back, online or offline.
- **Offline storage** on the **Settings** page (Farm tools) shows saved browser data, the count and size of saved map tiles for the current farm, and lets you clear the saved map or waiting changes. **Save offline** replaces the saved map cache for that farm and refuses a view over 500 tiles or 50 MB, so a refused save keeps the old map. Saved offline maps, extra lists and map views expire after 7 days, and old tiles are removed at start or on the next load. **Sign out** clears every per-farm tile cache in this browser.
- **Export CSV** in the **Layers** panel saves areas and fences, animals, area records, animal records, reminders, equipment, service records, fuel stock, fuel records, sensor readings or sensor alerts. **Import CSV** reads areas and fences, animals, area records, animal records, reminders, equipment, service records and fuel stock, shows a preview with the rows that will be skipped, and imports after you confirm. The toast offers **Undo** to remove the imported rows, and farm history labels the action **Undo this import**. Exported CSV files for the supported import kinds can be imported again.
- **Farm** in the left panel switches the current farm, creates a new farm and renames the current farm. A farm with waiting changes must sync or clear them before you switch.
- Long lists load in pages. Livestock, rainfall, photos, history, animal movements, area records and animal records accept `page` and `per_page` (default 50, max 200) and return `{ items, page, per_page, total, pages }`. Without page parameters they return the old array. The editor has **Load more** controls for these lists.
- **CMS role permissions and server login**: set `data-role="viewer"`, `"editor"` or `"manager"` on the editor mount, or set `data-permissions='{"edit":true,"delete":false,"bulk":false}'`. A viewer can only read. An editor can edit but cannot delete or use bulk actions. A manager can do all three. With `data-permissions`, a true or false value can only remove a permission the role allows. It cannot add a permission above the role. The editor disables the controls and blocks its own write requests for actions the role does not allow. All false is read-only. An unknown role or bad permissions value is read-only. When the server sends a user role in `X-Farm-User-Role`, the editor uses the stricter of the host role and the server role. Divide and GeoJSON undo move an area to the bin, so they need the delete permission. All editor requests, including CSV and GeoJSON downloads, send `X-Farm-Request: 1`.
- **Host events**: the mount sends `farm-editor:ready`, `farm-editor:farmchange`, `farm-editor:viewchange` (debounced), `farm-editor:dirtychange` and `farm-editor:permissionschange`. The details have the farm id, view, pending count or permissions. The returned editor object has `setPermissions({ role, permissions, readOnly })`, which recalculates the controls without a remount.
- **GeoJSON import and export**: **Map data** on the **Settings** page (Farm tools) exports areas, fences and gates as a GeoJSON FeatureCollection with `[lng, lat]` points. Scouting issues with a saved pin are exported as Point features. **Export KML** downloads the same map as a KML file with areas, fences, gates and scouting issues. **Import GeoJSON** reads Polygon and LineString features, keeps names, categories, crop dates, notes and gates, and skips bad features with a message. Import also skips a feature whose name and type match an existing item. The preview shows a small map of the shapes to add and the skipped rows before it writes. After import, the toast **Undo** moves the new features to the bin and unassigns their animals. Import and its undo need a connection.
- **Farm history**: **Farm history** in the **Layers** panel opens a log with type, item, date and user filters. Item filters areas and animals, and areas for area records. Each row shows the user name. **Load more** uses the last row id as the cursor, and **Export CSV** downloads the filtered log. **Restore** opens a preview of the current and earlier values before it runs. After a restore, the toast **Undo** puts the newer values back. A bulk action shares one `batch_id` and shows one **Undo batch** button. It asks first and restores the whole batch in one request with `POST history { batch_id }`.
- **Saved views and share links**: in the **Layers** panel or the **Views** panel, name the current view and choose **Save view** or **Save current view** to keep it on the farm. **Views** above the map opens the same saved views quickly. **Open** moves the map there, **Delete** removes it, and **Link** or **Copy link** creates a signed read-only URL with the farm, view position, zoom and visible layers. Choose a link expiry of 7, 30, 90 days or never, and add an optional link label. Under **Link layers and privacy**, choose the layers to show, hide notes and captions, and add an optional passcode. The panel lists active share links with expiry, creator, layer scope, hidden-notes and passcode flags, open count, last use time and last IP. **Revoke** ends one link, and **Revoke links** ends every link for the farm. Opening a passcode share URL asks for the passcode first, then restores the farm, view and layers without login. Saved view changes also wait offline. A farm keeps up to 20 views.
- **Change feed and presence**: after load, the editor checks `GET ?resource=changes&farm=ID&since=REV&client=CLIENT&item_type=TYPE&item_id=ID` every 5 seconds. The reply lists recent viewers and the item they are looking at. The map shows **Viewing now** and warns when another user is viewing the same area or animal. When another user saves a change, the editor reloads by itself only when it is safe: no form, dialog, panel, input, draft or waiting change. Otherwise it shows the **Reload** notice. Share links can read the change feed but do not publish presence.
- **Printable area and animal sheets**: the area form has **Area sheet** and the animal form has **Animal sheet**. Each sheet shows a map snapshot, details, notes, records, reminders, linked animals or position and photos, with a **Print sheet** button.
- **Item links**: **Copy link** in the area or animal form copies a URL with `item=feature:ID` or `item=animal:ID`, the farm, map position, zoom and layers. Opening it selects the item, opens its form and fits it on the map. Saved view share links clear `item`.
- **Sign-in log filters and CSV**: the manager sign-in log filters by event, user and date range, loads older rows with a cursor and downloads the filtered rows as CSV.
- **Retention limits**: `retention` settings and `FARM_RETENTION_*` variables remove old sign-in log, history, replay result, backup snapshot, session, presence and sensor reading rows once a day. Set a limit to 0 to keep that kind. Each farm keeps its 10 newest backup snapshots.
- **CMS frame bridge**: inside an iframe, the editor posts `{ source: 'aurora-farm-editor', type, detail, farmId, readOnly }` messages for `ready`, `permissionschange`, `farmchange`, `dirtychange`, `viewchange` and `remotechange`. A host can post commands `{ type: 'setPermissions', payload }`, `{ type: 'switchFarm', payload: { farmId } }` or `{ type: 'reload' }` and gets a `commandresult` message back. The returned editor object also has `reload()` and `switchFarm(id)`.
- **History and GeoJSON undo**: history filters include reminders and photos, and restore works for farm settings, records, reminders and photo captions. Deleting a photo removes its file and database row. A GeoJSON import appears in farm history and its **Restore** action moves the imported features to the bin.
- **Photo quota and cleanup**: the server resizes photos to a JPEG up to 1400 px with a 360 px thumbnail, reports per-farm usage at `GET ?resource=storage&farm=ID`, and refuses photos over the quota with `413`. The photo block shows quota usage and the server error. Deleting a photo, item purge and backup restore remove old photo files.
- **Automatic backups**: the server writes one backup JSON file for each farm every day to a folder beside the site folder, `aurora-maps-backups` (or `FARM_BACKUP_DIR`). It keeps the newest 7 copies by default (`FARM_BACKUP_KEEP`). **Newest automatic backup** in **Settings → Farm tools → Backup** downloads the latest file through the signed-in API. The backup snapshots dialog also shows the latest automatic backup time.
- **Share link safety**: wrong passcode tries have a limit and lockout for each link and address. Managers can change a link's passcode or expiry without making a new link. The sign-in log records passcode failures and link changes.
- **Treatment details and withdrawal dates**: treatment records keep the medicine, dose and withdrawal end date. Active withdrawals show in the worklist and the calendar feed. The herd report includes treatment and withdrawal details.
- **Area and animal record edits**: area records and animal records have edit buttons and save stamps. A stale edit returns `409 stale_version` and asks you to reload. You can restore an earlier edit from history.
- **Reminder notices**: the **Notify** button in Reminders asks the browser for notice permission. While the editor is open, due and overdue reminders show one browser notice each day.
- **Grazing rotation**: areas can keep Grazing days and Rest days. Animals show the days in their area and an optional planned move date. The worklist warns when an animal reaches the grazing limit, reaches its move date, or is in an area that is still resting. **Reports → Grazing plan** shows the next area to graze, each area's animals, grazing limit, days grazed, rest end and status, plus rest ends and planned moves for the next 30 days. It prints with a farm and date header.
- **Herd health and weight report**: **Herd report** shows each animal's latest weight, weight change from its first weight record, treatment count, last treatment, medicine and withdrawal date. You can print it or export it as CSV. **Weight & withdrawal** shows the first and last weight, gain, gain per day, treatment count and meat and milk withdrawal dates for each animal in the date range, with a due-date **Withdrawal calendar** and CSV export.
- **Harvest yield report by crop and season**: the **Harvest yield** report filters by date range, crop and season year. Each row shows the crop, yield totals, converted kg total and yield per hectare for kg, tonne and lb records. The **Compare season** field shows the current and earlier season side by side with kg, kg per hectare, the change and rain totals, and **Export compare CSV** saves both seasons. `GET ?resource=harvest-report&from=&to=&crop=&season=&compare=` returns the rows and compare data.
- **Farm data checks**: **Data checks** in the farm reports lists areas with missing shape points, no size or no crop type, duplicate names and eIDs, crop dates in the wrong order, animals without a place or eID, weights outside 0 to 10000 kg, reminders with a missing linked item, records with a future date and a missing farm PIC or ABN. Each row has **Go to item** to open the area, animal or reminder, and **Quick fix** for a missing crop type or animal eID. Quick fix asks for the value, saves it and runs the checks again.
- **Camera capture and photo compression**: the photo block has **Camera** and the quick entry form has **Take photo** to open the phone camera. The editor resizes a photo to at most 1600 px and shrinks it to a smaller JPEG before upload.
- **Background sync status**: **Settings → Farm tools → Waiting changes** shows whether background sync can repeat, how many changes wait and the last background sync result. **Sync now** sends the queue at once and asks the service worker to check it too.
- **Encrypted offline data**: the browser database copy of offline farm data, waiting changes and cached lists is stored with AES-GCM. The key is a non-extractable device key kept in the same browser database, so stored rows are not readable as plain text. The small localStorage queue copy is not encrypted and leaves out photo image data. When the app lock is on, the editor also moves farm drafts, undo history, saved shapes and queue rows to the browser database. Only a short queue marker stays in localStorage then, so no plain farm notes or queue rows stay there.
- **Global search**: search also finds area records, animal records and photo captions, and opens the linked area or animal.
- **Unified bin**: deleted records, animal records and reminders now join areas, fences and animals in the Bin. Restore puts any of them back.
- **Archive a farm**: **Archive** in the Farm panel asks for the farm name and offers a backup first. **Archived** lists archived farms so you can restore one. The server keeps at least one active farm.
- **Backup safety**: set `FARM_BACKUP_KEY` to encrypt automatic backups with AES-256-GCM (`FARMENC1:` format). Set `FARM_BACKUP_REMOTE_URL` and `FARM_BACKUP_REMOTE_TOKEN` to upload each daily backup to a remote endpoint. `Settings → Farm tools → Backup safety` shows the latest backup time, encryption state, remote copy, remote check result and checksum, last error, last verified time and schema version. **Verify backup** reads and checks the newest automatic backup, including photo data. Managers also get **Check remote backup**, which downloads the remote copy, decrypts it, checks its SHA-256 checksum and counts, and **Restore remote backup**, which saves a safety snapshot and restores the remote copy. Old backups left under the public `backups/` folder are listed and can be moved into the private backup folder. Each schema upgrade first saves a pre-upgrade database copy; run `php bin/migrate.php` to upgrade by hand.
- **Outside-editor alerts**: `bin/send-reminders.php` builds a daily farm digest of due reminders, worklist items, active withdrawals, open scouting issues, low or expiring chemical and feed stock and weather advice. Set `FARM_NOTIFY_EMAIL` (uses PHP `mail()`), `FARM_NOTIFY_WEBHOOK` and optionally `FARM_NOTIFY_TOKEN` in config or the environment. On the user edit page, each allowed farm has Email and Webhook options, plus an optional user webhook URL. The email option sends the digest to that user email address. The webhook option posts the digest to the user webhook URL. Only active users with access to the farm receive its alerts. `Settings → Farm tools → Outside-editor alerts` shows the channel state, due count, last send and last alert job run time. It shows a warning when the reminder job has not run for 36 hours or its last run failed. **Send alerts now** sends a test digest when nothing is due. Each channel attempt is logged in `farm_notification_deliveries`, and `GET notifications` shows the last status for each channel and recent deliveries. `POST notifications` accepts `channels` and `retry_failed: true`, so a failed channel can retry without sending again to a channel that worked. When a farm has a weather key, high weather alerts and farm advice join the digest. The alerts status list reads only a fresh saved forecast and never calls the provider. Sending alerts can fetch a new forecast. Run the script from cron each morning.
- **Chemical stock**: The **Chemical stock** page (`/chemical-stock`) stores each product with active ingredient, batch, quantity, unit, low stock level and expiry date. Rows show low stock and expiry warnings. Use **Add** to open the entry form in a dialog. Use **Edit** on a row to change its quantity or other fields. **Delete** removes the row, and the toast offers **Undo** to add it back as a new row. Add, Edit and Delete wait in the offline queue when the connection is down and survive an offline reload. A queued edit with an older server version goes to **Compare changes** when it syncs. The daily digest and alert list also warn for low stock and expiry within 7 days. Chemical stock is included in backup export and restore. `GET ?resource=chemicals` returns the rows.
- **Equipment and fuel**: The **Equipment** page (`/equipment`) stores tractors, implements, irrigators, loaders, telehandlers, skid steers, forklifts, excavators, dozers, graders, backhoes and tractor backhoe attachments, vehicles and ATVs, trailers, slashers, mowers, mulchers, ploughs, cultivators, disc harrows, rotary hoes, rippers, rollers, seeders, spreaders, post hole diggers, post drivers, carry-alls, sprayers, harvesters, balers, bale wrappers, hay rakes, feed mixers, water carts, mobile stock yards, grain augers, wood chippers, log splitters, stump grinders, Lucas mills, bandsaw mills, traditional saw mills and other farm machines with type, brand, model number, serial number, registration, year, status, ownership, meter hours or kilometres, fuel type, tank capacity, service intervals, last and next service hours and dates, purchase, warranty, insurance, assigned area and notes. Each machine shows service history and history entries. Use **Add equipment** or **Edit** to set brand, model, size in metres, rotation in degrees and map latitude and longitude. Use **Place on map** to choose a point on the map. Equipment icons show a machine shape for each type on the map. Drag an icon on the map to move it. Select an icon and drag the round handle to rotate it, or use the rotation field in the equipment form. Click empty map space to clear the selected equipment. In the map workspace, **Add Equipment** sits with the add buttons and shows the **Equipment** dropdown. Pick a machine or **New equipment (empty box)**, then click the map. After placement, the machine form opens in the right panel. Edit its name, type and other details there, then save to update the icon and details. Machines with the same name stay separate. Search the equipment picker by name, type, brand or registration. Equipment types are grouped by farm job. Unsaved panel edits ask before they are discarded. The panel has quick actions to log a meter reading, add a service record and change status. Use the Layers panel to filter machines on the map by type or status, and Print equipment map to print the filtered map and machine list. Undo the last map move, turn or delete with Undo or Ctrl+Z. With a machine selected, arrow keys move it, Q and E turn it, and Delete removes it. Touch screens use larger hit areas. CSV import shows a clear problem for an unsupported equipment type. The **Fuel stock** section stores diesel, petrol, AdBlue, oil, LPG or other stock with fuel type, quantity, unit, capacity, low stock level, supplier, delivery date, price and notes. Fuel records use **Record fuel in/out** to add a delivery or a use; stock quantity changes in the same action and a use can link a machine, an area and a meter reading. Use **Log meter** on a machine to add a quick reading and see meter history. Service dates within 14 days, service units within 50 hours or km, warranty, insurance or registration within 30 days, low fuel and over-capacity tanks appear in **Equipment and fuel alerts**, the Worklist and the daily digest. The **Equipment cost and usage report** shows service parts and labour, fuel quantity and cost, record hours used, downtime days, total cost and cost per hour or km. Area records can link a machine, operator and hours used. Equipment, service, history, fuel stock, fuel records and meter readings wait in the offline queue, and equipment, equipment service and fuel stock have CSV import and export. These tables are included in backup export and restore. API routes are `equipment`, `equipment-service`, `equipment-history`, `fuel-stock`, `fuel-records`, `equipment-meter`, `equipment-alerts` and `equipment-report`.
- **Sensors**: The **Sensors** page (`/sensors`) shows each registered device with its latest values, units, last reading time, health warnings and open alerts. Use **Add sensor** or **Edit** to set the device ID, name, type, status, area, location, latitude and longitude, stale-after minutes, units and unit conversions. Conversions map a raw metric to a target metric with a scale, offset and unit; readings also get `dew_point_c` when temperature and humidity are present. Health marks a sensor as stale when its latest reading is older than its stale-after minutes, low battery below 20% or weak signal below -100, and these warnings join the Worklist and daily digest. Use **Alert thresholds** to set or change low and high limits. **Acknowledge**, **Snooze 24 h** and **Resolve** update open alerts; snoozed alerts stay out of the digest until the snooze ends. **Reading history** filters by sensor, metric and date and draws a simple bar chart and table; CSV buttons export readings and alerts. Register devices with `POST ?resource=sensors` and set units, `lat`, `lng`, `stale_after_minutes` and `conversions` for each metric. Send one reading with `POST ?resource=sensor-readings` or a batch with `device_id` and a `readings` list; batch readings are applied in time order and backdated readings do not change alert state for newer data. Each reading needs `recorded_at` in ISO 8601 UTC and one or more named numeric `values`, with optional `battery_pct` and `signal`. A repeated `Idempotency-Key` header or `idempotency_key` field returns the first result without a new row. `GET ?resource=sensor-readings` filters history by `sensor`, `sensor_id`, `device_id`, `from`, `to` and `limit`. Set low and high limits with `POST ?resource=sensor-thresholds`; readings open or resolve alerts, and `GET ?resource=sensor-alerts` lists open alerts with `status=open`, `resolved` or `all`. `PATCH ?resource=sensor-alerts&id=ID` with `action` `acknowledge`, `snooze` (optional `hours` 1 to 720) or `resolve` and an optional `note` updates an alert. Sensor markers show on the map at the sensor position, or at the linked area centre when no position is set. In **Settings → Scheduled sensor import**, a manager can turn on a scheduled source: Sensor.Community country feed or Open-Meteo air quality with latitude and longitude, a sensor limit and an interval. Run `php bin/sync-sensors.php` from cron; imported devices and readings use stable IDs so repeats are skipped. In Settings, **Run import now** saves the form and runs only when the schedule is on; `--force` skips the interval check, not the enabled check. Old sensor readings are pruned after `FARM_RETENTION_SENSOR_READINGS_DAYS` (default 365 days). Sensors, readings, thresholds and alerts are included in backup export and restore. API tokens with write scope can send readings; share links cannot read or write sensor resources.
- **Feed stock**: The **Feed stock** page (`/feed-stock`) stores each feed with type, batch, quantity, unit, low stock level and best before date. Rows show low stock and expiry warnings. Use **Add** to open the entry form in a dialog. Use **Edit** on a row to change its quantity or other fields. **Delete** removes the row, and the toast offers **Undo** to add it back as a new row. Add, Edit and Delete wait in the offline queue when the connection is down and survive an offline reload. A queued edit with an older server version goes to **Compare changes** when it syncs. The daily digest and alert list also warn for low stock and best before dates within 7 days. Feed stock is included in backup export and restore. `GET ?resource=feed-stock` returns the rows.
- **Soil & nutrition**: the **Soil & nutrition** page (`/soil`) keeps lab soil tests in one place for the whole farm, one area or one monitoring section. Each test holds the lab name, sample reference, sampled, received and next due dates, optional map point, notes and one or more depth rows with depth start and end in cm, pH, organic carbon, N, P, K, S, Ca, Mg, lime requirement and a note. Add lime and fertiliser inputs for each area and optional section with date, kind, product, quantity, unit, nutrient percentages and lime equivalent percent. The page shows lime recommendations, the suggested t/ha rate, the remaining lime gap in tonnes, a plain advice line, fertiliser nutrient totals and harvest yield against inputs by area and year. Soil test markers with a pH label show on the map. Use **Import lab CSV**, **Download sections CSV**, **Download soil CSV**, **Print report** and **Add reminder** on a test with a next due date. Soil tests and inputs are included in backup export and restore. The API uses `?resource=soil-tests`, `?resource=soil-applications` and `?resource=soil-summary`. Add, Edit and Delete for soil lab tests and soil inputs wait in the offline queue when the connection is down and survive an offline reload.
- **Monitoring sections**: in an area or pasture form, **Monitoring sections** places cross-hatched sections inside the area for pests, bad soil or problem weeds. Pick the type, grade 1 to 5, width and height in metres, then click **Place on map** and click inside the area. Select a section on the map, in the right panel list, or in the area's section list. A selected section shows corner resize handles, a round rotation handle, linked soil tests, soil inputs, pest records, check reminders and a change history list. Change its name, type, grade, size, rotation, last checked date, next check date or notes. Add a check reminder or follow-up task from the next check date. Check several sections to apply one grade or type, copy them to another area, merge them into one outer box, or delete them; the editor warns when two sections in one area overlap. Use the **Section labels** control to show all labels, the selected section only, labels when zoomed in, or no section labels. Pest and area records can link to a section, and `?resource=records&section=ID` filters records by section. Sections, histories and linked records are included in backup export and restore. The API uses `?resource=area-sections`. Add, Edit and Delete for monitoring sections wait in the offline queue and survive an offline reload.
- **Transport and NVD details**: animal movements and the eID sale or transfer form store an optional waybill or NVD number, truck or trailer and driver or carrier. The details show in the movement list, eID report, full CSV export and API.
- **eID tag history**: when you change an animal's eID, the old tag stays in its tag history and shows in the animal form. A scan of an old tag still finds the animal.
- **Spray windows**: the weather widget has a **Spray windows** list for the next 24 hours. It lists calm 3-hour slots with wind up to 16 km/h, gusts up to 29 km/h and low rain risk.
- **Bulk weight records**: select animals and use **Bulk weight record** to add one weight record to all selected animals at once.
- **Treatment rules and register**: `Settings → Farm tools → Treatment withdrawal rules` stores medicine rules by species with meat, milk and second dose days. New treatment records fill meat and milk end dates from a matching rule. The treatment form also has separate meat and milk end dates. A treatment record with a matching rule adds a **Second dose** reminder and a **Check after withdrawal** reminder to the reminder list, due alert, browser notices and worklist. **Treatment register** on the farm report lists all treatments with withdrawal dates, prints, exports CSV and filters by date range.
- **Livestock lifecycle and movements**: animals keep a status (`active`, `sold`, `dead`, `transferred`), status date, status note, dam and sire. The animal sheet lists movements and lets you add, edit or delete a move, sale, death, transfer, birth or purchase (`PATCH` and `DELETE ?resource=animal-movements&id=ID`). Moving to another area updates the area; sale, death and transfer update the status. When you edit or delete a movement, the server rebuilds the animal's area, position and status from the remaining movements. Movement create, edit and delete each run in one database transaction. The animal report shows status and parents.
- **eID recording**: the Livestock panel has an eID scan box. Scan with a USB or Bluetooth reader that acts as a keyboard, or type the eID. A known eID opens that animal. A new eID starts a new animal record with the eID filled in. In the animal form, **Scan eID** focuses the eID field, so a keyboard reader types the tag into it. **USB reader** connects a USB serial reader in Chrome or Edge at 9600 or 115200 baud. Bluetooth readers that use a serial or HID keyboard profile type into the scan box. Other Bluetooth tag readers need their own app.
- **eID movement and clearance report**: **Reports → eID movement & clearance** works on the selected animals, or on all active animals when none are selected. Scan an eID in the report, or tick animals in the Livestock list, to add or remove animals. The report has From, To, Animal status and Movement type filters. The eID report lists each selected animal with its health, withdrawals, movements and treatments. It prints and shows the farm PIC and ABN. **Export CSV** gives one row per animal. **Export full CSV** gives one row for each movement, treatment and weight. Use Record sale or transfer in the report to add a sale or transfer movement to each selected animal at once. Add the date and a destination note, such as the sale yard, abattoir or property. The report asks once for all selected animals still in withdrawal. The report updates the animal status to sold or transferred. Use **Saved destinations** in the report or the animal Movements block to store sale yards, abattoirs and properties with an optional type, PIC and contact. Saved destinations show as choices in movement note fields. A new destination in the eID report exit form is added to the list. Set the farm PIC and ABN in **Farm → Rename**.
- **Withdrawal safety**: animals show an active meat or milk withdrawal with a **Withdrawal until** badge in the list and animal form. A sale, death or transfer movement for an animal in withdrawal returns `409 withdrawal_active` with the withdrawal dates. The editor asks you to confirm, then sends `confirm_withdrawal: true`. Both dates also show in the animal record row.
- **Medicine use report**: **Medicine report** in the farm reports filters by date range, species and medicine. It lists treatment counts, animals treated, first and last date and the latest meat and milk withdrawal dates for each medicine group, with the treatment rows below. `GET ?resource=medicine-report&from=&to=&species=&medicine=` returns the same grouped data.
- **Offline map areas**: **Settings → Farm tools → Offline map area** saves a named map box and zoom range. Each row shows its expiry, and **Refresh** downloads its tiles again and restarts the 7-day expiry. **Remove** deletes the tiles of that map that no other saved area uses. **Cancel save** also removes the partial tiles it fetched. **Share** copies a read-only link to the map area view.
- **Garden plantings and irrigation zones**: with shape editing on, select a garden or crop area to add plantings in the **Plantings** block: crop, variety, count, planted date, expected harvest date, spacing and status. The block shows the total plant count and each row has a delete button. Each planting also shows its harvest plan: a ready warning when harvest is due, and for cut-and-come-again plants the days between picks and the next pick dates. The **+** button on a garden or crop bed label opens the plantings panel on the map: add, edit or remove plantings, mark a planting harvested with one click, or pick a cut-and-come-again plant and plan its next pick. The panel checks the plant count against the bed area and spacing, lists every plant name, and every plant image opens the panel. Global search finds beds by plant name. The **Plantings** report lists beds, plants, counts, dates, totals and the ready list. The **Planting calendar** report lists plant, pick and harvest dates by month, and the **Pick list** report lists what is ready now or due in the next 7 days for each bed. Due planting harvests also show in the **Worklist** and **Reminders**; a click opens the bed plantings panel. The panel offers a **Log** button on each planting to save a dated harvest entry with count, weight and notes, and lists recent entries with a delete button. **Plant again** in the edit form adds a new planting of the same crop with today as the planted date. **Use about N plants** fills the count from the bed size and plant spacing. The form warns about crop rotation in the same bed and about companion or keep-apart plants. The edit form can set **Days between picks** for one planting, which overrides the plant default. When more than one planting is ready, the panel header offers **Pick all ready** or **Harvest all ready**. Each planted harvest entry is stored in `?resource=garden-harvests` (`planting_id`, `harvested_on`, `quantity`, `weight_kg`, `notes`). Every area also has an **Irrigation zones** block. Add a zone name, water asset, irrigation type, emitter rate (L/h), run minutes, interval days and start time. Each row shows litres per run, and you can turn the zone off or on or delete it. The area sheet lists both blocks. Use `GET`, `POST`, `PATCH ?id=ID` and `DELETE ?id=ID` on `?resource=garden-plantings`, `?resource=garden-harvests` and `?resource=irrigation-zones`; `GET` accepts `feature=AREA_ID` for all three, `planting=PLANTING_ID` and date filters for harvests, and `status` for plantings. Update requests send `base_version`, and a stale version returns `409 stale_version`.
- **Plants**: the **Plants** page (`/plants`, also in the main menu; the old `/plant-settings` address still opens it) lists every built-in crop, garden, tree and shrub plant, plus any plant you add. Each plant can hold a sub species or cultivar (for example a rose or tomato cultivar), group, growing season, suitable regions (comma list, such as Temperate, Tropical, Arid or Cool), soil types, lowest and highest soil pH, water needs (Low to Very high), shade and light needs (Full sun, Part shade, Full shade or Filtered light), plant spacing, row spacing, days to harvest, cut and come again, days between harvests, average full height, years to first fruit, years to full size, life span, companion plants, plants to keep apart and notes. Built-in plants start with guides for Australian and southern hemisphere conditions. The care fields use public OpenPlantDB data (CC0-1.0, whatcaniplantnow.com), and native plant notes use Atlas of Living Australia species and occurrence data (ala.org.au). Use **Edit** to adjust details, **Duplicate** to copy a plant into an editable new plant, **Add plant** to add a new plant, and **Search** or the **Group** filter to find plants. Use **Plant groups** to add a group or rename any group; renaming a group moves its plants to the new name. **Delete plant** removes a custom plant; **Reset details** clears the saved details of a built-in plant and returns its built-in guide. Custom plants also appear in the crop, garden and tree or shrub type selectors and in the plantings list. All signed-in users can view every plant. A manager edits plants directly. A manager can also tick **Allow this user to manage plants** on a user edit page; that user can send plant and group changes, which wait in **Plant changes for approval** for a manager to approve or reject. Other users see plant information without edit controls. Plants and plant groups are included in backup export and restore; a restore clears waiting plant changes. Use `GET`, `POST`, `PATCH ?id=ID` and `DELETE ?id=ID` on `?resource=plant-types` and `?resource=plant-groups`; update sends `base_version` and a stale version returns `409 stale_version`. Non-manager writes return `202` with `{pending:true, change}`. Managers list, approve and reject waiting changes with `GET` and `POST` (`decision`: `approve` or `reject`) on `?resource=plant-type-changes&id=ID`. Trees and shrubs are map areas with the `tree` category; each placed tree or shrub has one round resize handle and a tree or shrub type from the Plants page.
- **Edit lock and planning calculators**: each area sheet has an **Edit lock** block. **Lock editing** stops other users from saving shape or area changes for 15 minutes. The owner or a manager can unlock it. `GET`, `POST` (`feature_id`) and `DELETE` (`id`, optional `force`) on `?resource=edit-locks` list, lock and unlock areas. A locked save returns `409 edit_locked`. The **Planning calculators** block shows the perimeter or fence length and fence cost from a cost per metre you enter, the plant count that fits from plant and row spacing, and the water litres and run time from a water target and total flow.
- **Rainfall log**: **Rainfall → Rainfall log** records rain amount, date, area or whole farm, and note. **Add** opens the form in a dialog. Each row has **Edit** and **Delete** buttons. Edit opens the same dialog with the row values. Delete removes the row, and the toast offers **Undo** to add it back as a new row. Add, Edit and Delete wait in the offline queue when the connection is down. Update a row with `PATCH ?resource=rainfall&id=ID` and send `rain_date`, `amount_mm`, `area_id`, `note` and `base_version`. A stale version returns `409 stale_version`. A resting area shows the rain total for the last 90 days in its sheet. **Reports → Rainfall chart** shows a bar per month with From, To and Area filters, a monthly table, rain by area and whole farm total, print and CSV export. `GET ?resource=rain-report&from=&to=` returns the same report.
- **API tokens and webhooks**: managers can create API tokens and view the token value once. A token has a scope: `read` (default) or `write`, and an optional expiry date. Expired or revoked tokens return `401 invalid_token`. Apps send `Authorization: Bearer <token>` or `X-Farm-API-Token`. Read tokens can only use GET and HEAD and cannot read secrets. Write tokens can send writes to the daily farm resources. Tokens can read farms and the medicine report but cannot change farm settings. The token list shows scope, expiry, expired state and last used time and IP, and never shows the hash. Webhooks get a signed POST (`X-Farm-Signature`) for each change; managers can pause, resume, rotate the secret with `PATCH rotate_secret=true` or delete them.
- **Quick field entry and phone use**: **Quick entry** in the map toolbar opens a one-handed form for a weight, treatment, rainfall record, animal area move, reminder completion or photo with a caption. The photo form asks for a photo time and keeps the latitude and longitude from **Use my location**. It also has **Use my location** to save the current position and **Add photo** to attach a photo. Rainfall records and reminder completion do not need an animal. Entries wait in the offline queue when the connection is down. The app installs to a home screen from `manifest.webmanifest`, and **Layers** shows **Install app** when the browser offers it. Photos shrink further when needed, strip metadata and are re-encoded by the server.
- **Date-range reports and activity export**: herd, animal and area reports have From and To date fields for weights, treatments and records. Farm history exports CSV for the selected date range and user.
- **Archived farm export and delete**: **Archived** farms have **Export** to download the full farm JSON and **Delete** to remove the farm and its photos after typing the farm name. The server keeps at least one active farm.
- **Roles for recovery and access**: a viewer reads only, but every role can read plant information. An editor can change daily farm records. A user with the plant option can send plant changes, which wait for manager approval. Only a manager can approve plant changes, read or download a backup, restore or import a backup, export farm data, delete or export an archived farm, or manage API tokens, webhooks and outside-editor alerts. The server returns `403 forbidden_role` with **Only a manager can do that.** and the editor hides these controls for other roles.
- **Accessible dialogs and fields**: dialogs and reports act as modal dialogs with a heading label, focus on open, Tab trap, Escape close and focus back on the opener. Quick entry buttons have button styling and pressed state, and its status and error text are announced. Touch targets are larger, focus outlines use the solid accent colour, mobile inputs are 16 px to stop zoom, low-contrast labels are fixed, and repeated buttons name their row. Tooltips show on hover or keyboard focus and on a long press on touch screens. Escape closes an open tooltip, and any tooltip can show an `aria-description` after its label.
- **Area report**: the farm summary has a map snapshot, farm setup details, farm notes, an **Animal count and stocking rate by area** table with the animal count, area size and animals in the farm's chosen area unit (`animals/ac`, `animals/ha` or `animals/m²`), and animals by species. Animals with no area show as **Unassigned** without a rate. Print keeps report sections and table rows together, repeats a farm and date header, and adds page numbers where the browser supports page counters. If the browser has no print action, the summary downloads as a printable HTML file. On a narrow screen the stocking table shows card rows and keeps its real table headers for assistive technology.

## Final follow-up tools

- **Farm time zone**: choose a time zone in the farm dialog (**Rename** in the
  farm box, or **New**). Reminders, treatments, withdrawals, rain records and
  reports use that farm's local date. The server also uses the farm date for
  due reminders and default record dates. The farm summary report lists the
  time zone.
- **Backup drill and alarms**: **Restore drill** in **Settings → Farm tools → Backup** checks
  the newest automatic backup without changing live data. **Layers** shows the
  last drill result and a warning when a backup is missing, the last backup
  failed, the newest backup is over 36 hours old, or the last drill failed.
  The backup download now includes history changes as well as areas, animals,
  records, photos, reminders and settings. Restore shows its checked preview
  first, counts the saved history changes, and imports those rows too.
- **Server safety**: webhook links to localhost, private networks and reserved
  addresses are rejected. CSV exports prefix cells that start with a formula
  character (`=`, `+`, `-`, `@`, tab or carriage return) with an apostrophe.
  Photo uploads must be JPEG, PNG or WebP within the size limit, and the server
  re-encodes them to JPEG so EXIF and other metadata are removed.
- **Lists without the canvas**: **By list** in **Areas & features** creates an
  area or fence from typed latitude and longitude lines. The shape point editor
  also accepts a point list. Gates have a numbered selector, a position field and **Add at start**.
  Select a gate on the map or in the gate list to highlight it and name it in the right panel.
  Gate details store a name, notes, gate type, hinge type, lock type, condition log and
  service reminder. Choose an edge and distance from the corner, or step the gate
  0.5 m along the boundary. Escape clears the gate selection.
  Animal records have optional latitude and longitude fields.
- **Worker role**: a worker sees a banner and can add records, weights, photos
  and reminders, but structure controls and exports are hidden and blocked on
  both the client and the server. **Audit report** in **Layers** or the farm
  summary opens a printable change report with **Export CSV**.
- **Offline guide**: **Settings → Farm tools → Waiting changes** shows the last sync time and a
  short guide for **Compare**, **Mine**, **Server**, **Keep mine** and **Use
  server**. The offline banner uses the same words.
- **Print-safe map patterns**: **Layers → Patterns (print safe)** adds
  category-specific hatch patterns and fence line style changes, so map items
  do not rely on colour alone.
- **My location distance**: **My location** draws your position and accuracy
  on the map and shows the distance to the selected area, fence or animal.
- **Remote backup check and restore**: **Settings → Farm tools → Backup safety** shows the
  remote check time, result and checksum. Managers can check the remote copy
  and restore it after a confirm; the server keeps a safety snapshot first.
- **Alert job watchdog**: **Settings → Farm tools → Outside-editor alerts** shows the last
  alert job run and a warning when `bin/send-reminders.php` has not run for 36
  hours or its last run failed.
- **Offline data budget and expiry**: **Save offline** refuses a view over 500
  tiles or 50 MB and keeps the old map. Saved data, extra lists, views and map
  tiles expire after 7 days. **Settings → Farm tools → Offline storage** shows tile count and size.
- **Photo time and place**: each photo has **Time and place** fields for a
  photo time, latitude and longitude. New photos keep the file time, and quick
  photo entry sends its time and the current place. Photos offline keep these
  fields and sync them.
- **App lock**: **Settings → Farm tools → Offline storage → App lock** sets an optional digit
  passcode for this browser. The app locks after 15 minutes without use or
  with **Lock now**, closes open dialogs and reports, hides farm data behind a
  lock screen, and unlocks with the passcode. When the app is online, unlock
  asks the server to confirm the signed-in user. If the server says the session
  ended, the app clears the local farm copy and asks for sign in. A network
  problem still lets the saved copy unlock. **Remove app lock** clears it. The
  passcode is stored as a salted hash.
- **Layouts and performance**: small phones (320 px), foldables, tablets,
  landscape screens and live split-window resizes are checked, plus a
  500-area and 400-animal performance budget check.

## New follow-up tools

- **Harvest yield and report**: harvest records have optional **Yield amount**
  and **Yield unit** fields (`kg`, `t`, `lb`, `bu`, `bales`). The server checks
  the amount and unit, keeps them on edit and restore, and includes them in
  backup, CSV export and import. **Reports → Harvest yield** shows
  totals by area and unit for a date range, with **Export CSV**. The API route
  is `harvest-report`; API tokens can read it, and read-only share links
  cannot use it.
- **Maintenance service reminders**: the water and irrigation maintenance form
  has a **Service reminder** repeat list. When you add maintenance with a
  repeat, the app creates a linked reminder with kind `maintenance`. The
  maintenance block lists its service reminders and lets you mark one done;
  a repeating reminder moves to its next due date.
- **Nearby list**: after **My location**, the map shows a **Nearest** list of
  close animals, areas and fences with distances. Choose an item to open it.
- **Photo time and place from the file**: the app reads time and GPS place from
  JPEG EXIF data in the browser. **Quick entry → Add photo** fills the photo
  time and place fields, and gallery uploads keep the EXIF time and place when
  no other value is given. Photos with a place draw a marker on the map.
- **Offline map area**: **Settings → Farm tools → Offline map area** saves a named map box
  and zoom range for the current farm. It shows progress, offers **Cancel
  save**, counts tiles and bytes, keeps the 50 MB and 1600-tile budget, and
  lists saved maps with **Show** and **Remove**. Saved maps stay separate for
  each farm.
- **IndexedDB offline storage**: saved farm data, extra lists, waiting changes
  and queued photo images live in IndexedDB. The browser database copy is
  encrypted with AES-GCM. The small localStorage copy is not encrypted; it
  leaves out photo image data, and with the app lock on it also leaves out farm
  notes and queue rows. **Settings → Farm tools → Offline storage** shows browser usage
  and quota, warns when space is low, and offers **Ask browser to keep data**
  (`navigator.storage.persist()`).
- **Background sync**: the service worker sends the stored queue from
  IndexedDB when a sync event fires and no app window is open. Open windows
  still send their own changes and receive the result.
- **Bulk non-shape conflicts**: when several changes for the same resource and
  method conflict (for example two livestock edits), the conflict dialog
  offers **Keep mine for all** and **Use server for all** for that group, next
  to the existing shape bulk actions.
- **Worker task sheet**: the area form has **Task sheet**. It opens a
  printable sheet with the area name, size, crop dates, a map snapshot, area
  notes, open saved and derived reminders for the area and its animals,
  treatment second dose and withdrawal check tasks, and a list of animals in
  the area. Task rows show the due date, type, note and status. It works
  offline.
- **Task assignment and completion proof**: reminders have an **Assign to
  worker** field. The reminder list shows the assignee, the worker who marked
  it done, the time it was marked done and a **Proof photo** upload. Proof
  photos are stored on the server as `reminder` photos and show as a small
  preview on the reminder row.
- **Pasture cover and feed budget**: area forms have **Pasture cover
  (kg DM/ha)** and **Cover date** fields. **Reports → Grazing plan**
  adds pasture cover and estimated feed days for each area. Feed days use 70%
  of the cover on the grazed area and 2.5% of animal body weight per day
  (500 kg when no weight is set).
- **Spray and fertiliser records**: record kinds now include **Fertiliser**.
  Spray and fertiliser records store product, rate, re-entry date and harvest
  withholding date. The record row shows them. Active dates show as a warning
  on the area form, the worker task sheet and the farm map pack.
- **QR labels**: **Reports → QR labels** makes a printable label sheet
  with a QR code for each area, water asset and gate. Codes open the linked
  map item. Gate codes use the stable gate id, so an old label still opens the
  right gate after gates are reordered or removed. Links printed before gate
  ids existed use the gate position and still open that gate row.
- **Scouting issues**: record kind **Scouting issue** stores issue type,
  severity, status, a map pin and notes. **Use my location** fills the pin from
  the phone. Open issues draw red or amber diamond pins on the map, and a tap
  on a pin opens the issue record. Each issue row can add a photo and **Make
  task** opens a prefilled task form with a due date and worker field.
  **Reports → Scouting issues** lists issues with date, type,
  severity, status and area filters, totals and CSV export. The API route is
  `GET ?resource=issue-report&farm=FARM_ID`, with optional `from`, `to`, `type`,
  `severity`, `status` and `area` filters.
- **Pest management**: crops, pasture and garden beds have a **Pest
  management** block. Pest records are scouting issue records with animal pest,
  weed, weed pest, invasive plant and invasive weed types. Each row can add a
  photo, **Make task**, edit or delete, and the records appear in the Scouting
  issues report and on the map when they have a pin. Pest records store a pest
  name with suggestions from past records, pest count and affected area
  percent. A treatment can link to chemical stock, subtract the used quantity,
  fill the product name, rate and withholding dates from the stock preset, set
  re-entry and grazing or harvest withholding dates, and add a follow-up check
  date. The follow-up date creates one linked **Pest check** task and moves it
  when the pest record changes. An open task closes when the date is cleared
  or the record stops being a pest issue. A saved check with no next date stays
  as a done task. Areas with open pest issues show a **Pest** badge, and
  **Layers** has **Only areas with open pests**. The Scouting issues report and
  CSV include pest and treatment fields. Pest rows show all photos, a pest
  pressure history and trend list, filters for name, severity, status, treatment
  and follow-up date, bulk status and severity updates, and an overdue follow-up
  check list. A linked **Pest check** task can save a result and a next check
  date. Chemical stock records store a default rate, re-entry days and
  withholding days. A treatment cannot use more stock than is available, and
  edit or delete puts the used quantity back.
- **Gate details and placement**: each gate stores a name, notes or access note,
  gate type, hinge type, lock type, condition log, last service date and service
  reminder. Select a gate to choose its edge and distance from the corner in
  metres, step it 0.5 m along the boundary, zoom to it, copy a gate link, or add
  a linked service task. A selected gate shows the areas that touch it, its own
  history of saved changes, and a photo on each condition log entry. The gate
  list warns when two gates overlap or sit too close, and Escape clears the gate
  selection. **Check gates** shows bulk edits. Search gates by name, type,
  condition or service, or open the printable **Gate inspection report** from the
  gate block or **Reports**. The report can change condition and notes, add a
  photo, and save all changes in one action. Connections include fence lines and
  show the side of the gate opening. Completing a gate service task sets the last
  service date, also after the gate is renamed.
- **Sale-ready list**: animals have a **Target sale weight (kg)** field.
  **Reports → Sale-ready list** shows current weight, target weight,
  weight to go and status (Ready, Under target or Withdrawal) and prints.
- **OpenWeatherMap forecast**: A draggable weather widget shows the current day
  with temperature, icon, description and wind, the next 6 days, later days in
  **More forecast**, a trend line, rain and wind details, alerts and farm
  advice. **Settings → Site settings → Weather API key** holds the key, **Test key** button and
  location controls. See **Weather widget and API** below for setup, limits,
  thresholds and routes.
- **KML, KMZ, GPX, GeoJSON and shapefile import**: **Import GeoJSON** reads
  KML, KMZ, GPX, GeoJSON and shapefile ZIP files in the browser and shows the
  same preview before it saves polygons and lines. The preview draws the shapes
  on a small map. Points, GPX waypoints, KML inner rings and duplicate names are
  listed as skipped. Shapefiles must use WGS 84.
- **Printable farm map pack**: **Reports → Farm map pack** opens a
  printable pack with a map snapshot, a numbered list of areas and fences,
  pasture cover, active withholding and open scouting issues.
- **Real-device checklist**: `tests/device-checklist.md` adds steps for these
  tools. The iPhone and Android runs still need a real phone.
- **Cross-browser key checks**: `tests/cross-browser/run.sh` now runs the
  large-text and keyboard page in Chrome and Firefox, then runs the
  `final-followups.html`, `new-followups.html`, `offline-persistence.html` and
  `new-tools.html` key check pages in Firefox through
  `tests/cross-browser-page.html`. WebKit and Safari still print a clear SKIP
  when no supported WebKit browser is installed.

## Weather widget and API

### Setup and keys

- A manager sets the key in **Settings → Site settings → Weather API key**. The key is stored on
  the server for the whole site, so every farm and location shows the weather widget. It is never sent back to the browser. Backups do not
  include the key.
- Set `key_secret` in the `weather` block, or set `FARM_WEATHER_KEY_SECRET`, to
  encrypt a saved key. Without that it uses `auth.share_secret` or
  `backups.key`.
- Set `openweather_api_key` in the `weather` block of `core/config.local.php`, or
  set `FARM_OPENWEATHER_API_KEY` in the environment, to use a config key
  instead. A saved key takes the place of the config key.
- `provider` in `core/config.local.php` sets the default source: `forecast` (5-day
  key) or `onecall` (One Call 3.0 key, up to 8 days and official alerts). A
  manager can change the source in **Settings → Site settings → Weather API key** with **Save
  source**. A saved source applies to every farm and takes the place of the
  config default. The panel shows the active mode.
- A 5-day key fails One Call 3.0. OpenWeatherMap rejects the key. In One Call
  mode the app shows "OpenWeatherMap rejected the API key for One Call 3.0. A
  5-day key cannot call One Call 3.0. Check the key in Settings > Weather API
  key, or switch the forecast source to 5-day forecast." Saving a key in One
  Call mode tests the key too and returns a `warning` with that message when
  the key is rejected. To check which key type is set, look at the mode in
  **Settings → Site settings → Weather API key**: **5-day forecast** means a 5-day key and **One
  Call** means a One Call 3.0 key. **Test key** checks the current weather
  endpoint, and in One Call mode it also checks the One Call 3.0 endpoint.
- `cache_seconds` defaults to 600. `stale_seconds` defaults to 86400.
  `request_limit` defaults to 10 provider calls per farm and action each
  minute. Set it to 0 to turn the limit off.
- The manager can save a town, postcode or `lat,lng` pin for the forecast, or
  use the farm centre. The weather location belongs to one farm, so each farm
  can show its own forecast. Farm forecast details show only in the map widget.
- The saved key and forecast source apply to every farm. The saved forecast is
  shared by provider and position, and the weather request limit is shared by
  the site. A manager must confirm before clearing the site weather key.
- Set the farm timezone to match the forecast location so daylight saving times
  stay correct with the fixed offset from the 5-day source.

### Widget behavior

- Drag the header, or use its arrow keys, to move the widget. The position is
  saved. **Reset position** and **Minimise** have touch-friendly targets.
- The widget uses the forecast time zone, with the farm time zone as fallback.
  Day names and alert times follow local time and daylight saving.
- The compact list shows up to the next 6 days. The list label matches the
  number of future days. Later days and all 3-hour periods are in **More
  forecast**. Each day row and 3-hour row shows rain, chance and wind or gust.
- With **Minimise**, the widget shows only the current day: icon, current
  temperature, description, today's high and low, and today's rain and wind
  summary. Expand it again to see alerts and the full forecast.
- **Refresh forecast** adds `refresh=1`, skips the saved forecast and fetches
  new data. It shows a busy state and has a server side limit. The widget also
  refreshes with the saved forecast when the tab is visible again or the
  connection returns. A screen reader status message announces each refresh.
- The header shows the update time and age. If the provider fails and a saved
  forecast exists, the widget shows the saved forecast with a clear warning and
  its age.
- The last forecast for each farm is saved in browser storage. If a page load
  or refresh cannot reach the server, the widget shows that saved forecast with
  its age and a clear note. When the app lock is on, the editor clears any
  saved forecast copy and does not save a new one.
- Rain and wind forecast alerts show a High or Watch badge, time window and
  detail. Same-type alerts on the same local day are grouped. Official alerts
  come first, then other rows in time order. Up to 8 rows show; the response
  keeps the full count in `alert_total` and the widget states how many rows are
  hidden.
- The widget states that forecast alerts and farm advice are not official
  warnings. Values use metric units: °C, km/h and mm.
- Forecast alert thresholds: rain 10 mm, or 1 mm with a 70% chance; wind
  10 m/s or gusts of 15 m/s.
- Farm advice: frost risk (low of 2 °C or less; High if 0 °C or less), heat
  stress (30 °C or more; High if 35 °C or more) and poor spray window. A poor
  spray window shows when fewer than two calm 3-hour slots exist in the next
  24 hours and no alert overlaps that span. A calm slot has wind of 4.5 m/s or
  less, gusts of 8 m/s or less, rain under 1 mm and rain chance under 50%.
- One Call 3-hour rows add the rain from all three hours in the window and keep
  the highest wind, gust and chance.

### API routes

All routes need a signed-in user. Manager routes also need the manager role.
Share links cannot call weather routes. API tokens with read scope can call
`GET weather`.

- `GET ?resource=weather&farm=FARM_ID` returns the forecast. Optional `lat` and
  `lng` set the position. `refresh=1` skips the saved forecast and needs a
  manager. The response
  has `provider`, `lat`, `lng`, `updated_at`, `timezone`, `timezone_offset`,
  `current`, `items`, optional `days`, `alerts`, `alert_total`, `cached` and
  `stale`. A stale fallback also has `warning`.
- `GET ?resource=weather-settings&farm=FARM_ID` returns `configured`, `source`,
  `provider`, `mode` (`forecast` or `onecall`) and `location`. `mode` comes
  from the farm source setting or the config default.
- `POST` or `PATCH ?resource=weather-settings&farm=FARM_ID` saves `api_key`,
  `provider` (`forecast` or `onecall`) and/or `location` with optional `lat`
  and `lng`. Saving a key in One Call mode adds `warning` to the reply when
  the key check fails. `DELETE` clears the
  saved key. These calls need a manager.
- `POST ?resource=weather-test&farm=FARM_ID` with optional `api_key` tests a
  pasted key, or the saved key when `api_key` is empty. It checks the One Call
  endpoint too in `onecall` mode. This call needs a manager.
- `POST ?resource=weather-location-search&farm=FARM_ID` with `query` finds up to
  5 place matches for a town, postcode or `lat,lng` pair. This call needs a
  manager.
- Status `400` means a bad key, location, coordinates or town. `403` means the
  role or share link cannot use the route. `429` with code
  `weather_rate_limited` means too many provider calls; it also sends
  `retry_after` and a `Retry-After` header. `502` means OpenWeatherMap could not
  be reached, rejected the key or hit its own rate limit. A rejected key in
  One Call mode names the One Call 3.0 endpoint and the 5-day key limit.
- The 5-day provider builds `current` from the first forecast row and city data,
  so one cache fill makes one provider call. That row is the next 3-hour slot,
  so in 5-day mode `current` can be up to 3 hours from now. The One Call
  provider builds `current` from the One Call `current` block, also one call
  per cache fill. `weather-test` still calls the current weather endpoint.
- Forecasts are cached for the provider and position, so farms at the same
  position share a forecast. A key change or source change removes all saved
  forecasts. The request limit is per action for the site.
  `stale_seconds` controls how long the last saved forecast can show after a
  provider failure. `cache_seconds` controls normal reuse. A forced refresh
  skips normal reuse.
- To check a real key against the live service, run
  `FARM_OPENWEATHER_API_KEY=yourkey php tests/weather-live-check.php`. Add
  `FARM_WEATHER_PROVIDER=onecall` to check the One Call forecast data. The
  script tests both endpoints, prints the key type and uses a temporary
  database. It is optional and not part of `bin/check-all.sh`.
  `php tests/new-tools-check.php` and
  `bash bin/check-all.sh browser:new-tools.html` cover the weather checks.
  `tests/cross-browser/run.sh` runs `new-tools.html` in Firefox too.

## Real-device checklist

The automated checks cover Chrome, Firefox, a real Orca screen reader, touch
profile, soft-keyboard overlap, 320 px to tablet layouts and live resizes.
Firefox also runs the key follow-up check pages. WebKit/Safari is skipped when
no WebKit browser is installed. Before a release,
use `tests/device-checklist.md` on an iPhone with Safari and VoiceOver and on
an Android phone with Chrome and TalkBack. Do not use real farm data for these
steps.

## Checks

Run every check with one command:

```bash
bin/check-all.sh
```

It copies the app without `core/config.local.php`, makes a temporary database, sets
the `FARM_` database environment variables and starts one temporary PHP server on
a free local port that serves the copy. Then it runs the PHP checks, the real-API
browser check, the service worker, PDF, browser smoke, touch profile,
large-text, contrast, axe accessibility scan, accessibility viewport, cross-browser, optional screen-reader
and dist checks and every browser check page, including device profiles,
performance budgets and the final follow-ups. It drops the temporary database and removes the temporary
files at the end. It never opens or changes the farm database. It prints PASS or
FAIL for each check and exits non-zero when one fails. Use `bin/check-all.sh --list`
to list check names, and add part of a name to run only matching checks, for
example `bin/check-all.sh browser:additions` or `bin/check-all.sh php:schema-check`.

Run one check at a time with these commands:

```bash
php tests/all-followups-api-check.php
php tests/schema-check.php
php tests/migration-backup-check.php
php tests/live-schema-check.php
php tests/followups-store-check.php
php tests/followups-api-check.php
php tests/access-check.php
php tests/auth-hardening-check.php
php tests/standalone-check.php
php tests/remaining-followups-check.php
php tests/ten-followups-api-check.php
php tests/extras-api-check.php
php tests/final-followups-api-check.php
php tests/new-followups-api-check.php
php tests/new-tools-check.php
php tests/docs-sync-check.php
php tests/embedding-guide-check.php
php tests/area-divide-api-check.php
php tests/merge-api-check.php
php tests/photo-delete-api-check.php
php tests/real-api/run.php
bash tests/service-worker/run.sh
bash tests/print-pdf/run.sh
bash tests/browser-smoke/run.sh
bash tests/touch/run.sh
node tests/qr-check.mjs
node tests/map-import-check.mjs
bash tests/large-text/run.sh
bash tests/contrast/run.sh
bash tests/axe/run.sh
bash tests/a11y/run.sh
bash tests/cross-browser/run.sh
bash tests/screen-reader/run.sh
```

`schema-check.php` loads `schema.sql` into two temporary databases and
compares them with the table setup the API makes. It drops them at the end. It
never opens the farm database. It fails when `schema.sql` and the API setup
drift apart. `migration-backup-check.php` makes an older temporary database
and checks that a schema upgrade saves a pre-upgrade backup before it changes
tables, stops when that backup fails, and reports the migration status. It also makes an old farm table without the label fields and
checks that the API setup adds them with their defaults. It checks that the
farm keeps the names-only and per-layer label choices.

`live-schema-check.php` compares the farm database with `schema.sql` without
changing it. Run it after a deploy to see the version and any missing field or
key. The API checks use the running site and remove the rows they make.
`embedding-guide-check.php` runs the complete seed example and the API
examples from sections 5.2 to 5.12 of `EMBEDDING.md` against the real PHP API
on a temporary database in open, login and CMS mode. It checks guide tables,
links, copy list, code blocks, syntax, roles, errors, API tokens, backup preview
and full restore. It also runs the built `dist/` embed files in headless Chrome
for the minimal embed, seed, host lifecycle and role pages. It fails when the
guide and the code drift apart.

Open these pages in a browser for the visual checks:

- `tests/eid.html`
- `tests/area-tools.html`
- `tests/area-extras.html`
- `tests/shape-followups.html`
- `tests/shape-layout.html`
- `tests/followups.html`
- `tests/next-followups.html`
- `tests/remaining-followups.html`
- `tests/ten-followups.html`
- `tests/extras.html`
- `tests/lock-calculators.html`
- `tests/browser-smoke.html`
- `tests/additions.html`
- `tests/cms-bridge.html`
- `tests/photo-gallery.html`
- `tests/marquee-select.html`
- `tests/gates.html`
- `tests/gate-pest.html`
- `tests/labels.html`
- `tests/responsive.html`
- `tests/aria.html`
- `tests/toasts.html`
- `tests/dist-bundle.html`
- `tests/safety.html`
- `tests/offline-persistence.html`
- `tests/keyboard.html`
- `tests/races.html`
- `tests/farm-isolation.html`
- `tests/errors.html`
- `tests/mobile-panels.html`
- `tests/undo.html`
- `tests/large-farm.html`
- `tests/new-tools.html`
- `tests/panel-handles.html`

The pages fake the API, so they read and write no farm data.

`new-followups.html` checks harvest yield fields and the harvest report,
maintenance service reminders, the nearby list, EXIF photo prefill and map
photo pins, offline map areas with cancel, keep-data storage, bulk conflicts for
one resource, the stripped localStorage photo queue copy, the app lock moving
local farm notes and queue rows out of localStorage, the Camera and Take photo
button click paths, and the server check on unlock. `new-followups-api-check.php` checks the matching store and API in a
temporary server and database: yield fields, validation, harvest report totals,
date filter, restore, CSV columns and maintenance reminders. `tests/service-worker/check.mjs`
also dispatches a background sync event with no window open and checks that the
worker sends the stored queue and clears it.

`new-tools.html` checks task assignment and proof photos, pasture cover and feed
days, sale-ready weights and withdrawal status, spray and fertiliser fields,
scouting issues and pins, QR labels with stable gate ids and old numeric gate
links, the weather widget drag, keyboard move, reset, minimise, theme and
contrast checks, 6-day compact list, 5-day and 1-day labels, dropdown, updated
time, timezone and daylight-saving display, partial and malformed days, offline
and online refresh, alert levels and grouping, official One Call alerts, the
weather key and location controls, location choices, busy key test state,
**Test saved key** label, **Refresh forecast** and visible-tab refresh, rain,
chance and wind details, farm advice, widget retry after a provider
error, the worker task sheet, map pack, issue report, GeoJSON import undo, and
KMZ, GPX and shapefile ZIP import in the browser with a fake API.
`docs-sync-check.php` reads `README.md` and `core/docs.php` and fails when a shared area help sentence is missing from one of them.
`new-tools-check.php` checks the matching store and API on a temporary server
and database: proof photos, cover and target weight limits, bad dates and pins,
gate ids, weather key encryption, key test success and rejection for 5-day and
One Call, town search matches and picked locations, coordinate locations, farm
with no area, grouped alerts and timezone offset, frost, heat and poor spray
advice, One Call forecast data, forecast cache reuse, expiry, shared position cache,
location change cache, stale fallback and error messages, report filters, KML export and
share limits. `tests/qr-check.mjs` checks the QR
code matrix and SVG output against the spec vectors.
`tests/map-import-check.mjs` checks KML, KMZ, GPX, GeoJSON and shapefile ZIP
parsing. `tests/print-pdf/run.sh` also prints the QR label sheet and checks its
pages and text.

`php tests/real-api/run.php` runs a browser check against the real PHP API in a
temporary database, then removes it. `php tests/auth-hardening-check.php` checks
session expiry, sign-in lockout, the sign-in audit log, signed share links,
revocation, read-only share writes, photo quotas and the change feed against a
temporary server and database. `php tests/standalone-check.php` makes a
temporary folder, database and server and checks the install fallback, server
and JavaScript checks, SQL accounts, settings, manager users and feature pages,
feature blocking, email 2FA, password reset tokens and sign-out. `tests/service-worker/run.sh` runs a real browser
check for offline start and cache updates with a temporary server.
`tests/print-pdf/run.sh` prints the farm summary report with headless Chrome and
checks the PDF pages and text, including the map snapshot, farm setup, farm
notes, page counters and hidden action buttons. It also prints with 32 px root
text and checks the larger PDF pages and pre-print layout. `tests/browser-smoke/run.sh`
serves the short smoke page and checks it in headless Chrome and Firefox. The
Firefox screenshot check needs Python 3 with Pillow (PIL). Safari is only on
macOS, so the script prints SKIP on Linux and tells you how to run the same page
in Safari there. `tests/touch/run.sh` drives Chrome with a 390 x 844 touch profile
and safe-area insets; it checks coarse-pointer 16 px form text, 36 px touch
buttons and safe-area padding on reports and dialogs. `tests/large-text/run.sh`
sets Chrome's browser default font size to 32 px, not page zoom. It runs
desktop, phone, landscape, 200% page zoom and two WCAG text-spacing profiles.
Long names, notes and failed states must keep the Layers panel, the medicine
report and the restore preview inside the screen with reachable actions and no
clipped controls. `tests/contrast/run.sh` checks light, dark and high-contrast
theme contrast and forced-colours mode. `tests/axe/run.sh` runs the vendored
axe-core 4.10.2 on the main editor states (initial view, area form, Layers
panel, new farm dialog, restore preview, medicine report and audit report) in
the light, dark and high-contrast themes. It fails on any axe violation,
including colour contrast and ARIA rules. `tests/a11y/run.sh` drives Chrome with a
phone profile, checks a focused field and the report and dialog after the
viewport shortens for a keyboard, turns on reduced motion and rotates open
panels, reports and dialogs to landscape. `tests/cross-browser/run.sh` checks
large text and keyboard map use in Chrome, Firefox and WebKit when available.
`tests/screen-reader/run.sh`
is an optional real Orca check that opens the restore preview, the medicine and
audit reports, the backup warning, the offline guide, the pattern toggle and
the worker banner. It skips cleanly when Orca,
Xvfb, Speech Dispatcher, Chrome, xte, metacity or Python websockets are missing.

`next-followups.html` checks per-link share labels and revoke, one-step bulk
history undo, overlap warnings, animal outside-area alerts, global search,
offline auto-retry status, the generic conflict review, CSRF header capture and
per-farm tile caches cleared on sign out.

`remaining-followups.html` checks share layers, hidden notes, passcodes and
usage text, per-field conflict merge, CSV import undo, backup snapshot restore
and delete, active sessions and revoke, the private calendar feed, sign-in log
filters and CSV export, live presence, printable area and animal sheets, item
deep links and links that clear `item`. `remaining-followups-check.php` checks
the matching real-server API and store behaviour, including schema fields,
retention pruning and turning the calendar feed off.

`ten-followups-api-check.php` checks automatic backup files, share passcode
limits and edits, treatment fields and alerts, stale record edits, grazing and
rest days, the herd report CSV, search data, Bin restore for every type and
farm archive/restore against a temporary server and database.
`ten-followups.html` checks the matching browser flows with a fake API:
automatic backup download, share passcode and expiry edits, treatment fields,
record edit conflicts, reminder notices, rotation warnings, herd report and
CSV export, global search, Bin restore and farm archive/restore.
`extras.html` checks Quick entry, the new Layers boxes, treatment withdrawal
rules, the rainfall log and area rain hints, livestock movements, API tokens,
webhooks and the treatment register date range with a fake API.
`lock-calculators.html` checks the edit lock block with two users: one user
locks an area, the other user sees the owner, a disabled Save button, a clear
locked error and no change to the area, then the owner and a manager unlock it.
It also checks plant access and approval: a viewer reads plants, a viewer with
the plant option sends an edit that waits for approval, a manager approves or
rejects it, and a manager can edit plants directly. It also checks that the fence
cost, plant count and water results change when their inputs change, and that
the saved fence rate returns after a reload.
`all-followups-api-check.php` checks movement edit and delete sync, withdrawal
blocks and confirm, backup restore by stable IDs with duplicate area names,
restore preview counts, token scope and expiry, webhook secret rotation, role
rules, medicine report filters, paging and per-channel alert retry against a
temporary server and database.

`safety.html` checks unsafe text in names, notes, captions, reminders, previews,
reports and messages. `offline-persistence.html` checks queued changes after a
reload and shared between two editors, unrelated changes syncing past a failed
change, 7-day offline data expiry, app lock, idle lock and conflicts for each
item type.
`keyboard.html` checks dialog and panel focus, Escape, Tab wrap in dialogs,
empty-dialog Tab handling, Layers panel focus after a full refresh, Tab order
and keyboard map use, including P corners at the map centre and Enter to finish
the area or place a gate. `races.html` checks double clicks, slow replies and farm switches.
`farm-isolation.html` checks that farm data, selections, forms and the Bin do
not move between farms. `errors.html` checks validation and failed replies for
saves, deletes, photos, backups and CSV imports. `mobile-panels.html` checks new
panels on narrow and short screens, button sizes, overflow and touch gestures.
`undo.html` checks undo across reloads, queue sync, conflicts, divide and merge.
`large-farm.html` checks a large farm, repeated mount and destroy, and handler
cleanup.

`responsive.html` loads the editor in narrow frames. It checks the map toolbar
at 320 px and at 941, 950 and 1024 px, the close control on the mobile list
panel, and that touch controls are at least 24 px. It also checks the restore
preview, the token, webhook and alert rows and forms, and the medicine report
layout on 320 px and 390 px phone-width frames. It checks a short 390 x 420
phone screen and a 720 x 500 window at 200% zoom, and confirms the viewport and
fixed phone sheets keep clear of safe-area insets.

`aria.html` checks the area and animal row controls, the map menu arrow keys,
the light-theme code contrast, the main heading, the mobile list toggle, live
status regions, validation error focus and links, and save and report update
announcements.

`toasts.html` checks the standalone AuroraToasts project linked at
`vendor/aurora-toasts`: show, configure, actions, focus, timers, the Toastr
facade, and the phone layout in a 390 px frame. It runs the checks on the
source files and the minified toast and Toastr files. The editor uses AuroraToasts for
its message cards and Undo actions.

`dist-bundle.html` loads the minified files in `dist/` and mounts the editor on
a fake API. It checks that the bundle loads and that the context menu, a copy
placed with a click and a row copy still work. Run `bin/build-dist.sh` first,
or the page fails.

`area-extras.html` also checks garden bed presets, mirrored copies and grid
copies with row spacing, beside the existing row copy and turn checks.

`bin/check-dist.sh` builds the files again in a temporary folder and compares
them with `dist/`. It fails when `dist/` is older than the sources. Run it after
a change, or in the same step as a deploy.

The `additions.html` check uses mock helpers from `tests/mock-api.js`:
waiting, clicking, form changes, JSON replies, mock fetch setup, test hosts and
the Layers panel opener. Other browser checks keep their own local helpers.

`labels.html` checks the Labels choice, the names-only option, the per-layer
label buttons, the gate width rules, the label edge clamp, the hover lookup
cache, the hover on the live shape and after a drag, the side label spots and
the hidden-name notice, the animal names, hovered animals and marker clearance,
labels that wait while the map moves, the label size cache, the farm settings, the **L** key,
the screen-reader text, the **Read labels** button and the touch long press.

`marquee-select.html` checks the shift drag selection box and Ctrl+click selection on the map, and the "N items selected" panel with its Delete, Merge and Move actions.

`final-followups-api-check.php` checks farm time zones and local dates, backup
restore drills and warnings, blocked private webhook links, CSV formula
escaping, photo metadata stripping, archive history and worker role rules
against a temporary server and database. `final-followups.html` checks the
matching editor flows with a fake API: local dates, time zone dialog,
backup drill and warning, remote backup check and restore, alert job warning,
archive preview, audit report, map patterns, typed coordinates and point lists,
gate position, photo time and place fields, quick photo metadata, my-location
distance, bulk shape conflict resolve, last sync time, conflict guide and
worker access.

`device-profiles.html` checks 320 px phone, foldable, tablet portrait,
landscape and live split-window resize frames with a fake API.
`performance.html` checks budgets for 500 areas and 400 animals: load, search,
select, open Layers and map pan/zoom.

`tests/device-checklist.md` is the manual pass for iOS Safari with VoiceOver
and Android Chrome with TalkBack when real devices are available. WebKit runs
below the optional `WEBKIT` setting in the cross-browser check.

It also checks the keyboard selection on the map and in the lists:
- `A` adds the nearest item, `Shift+A` adds every item in view, `Ctrl+A` adds every item.
- `Shift` and an arrow key moves the group, and `Delete` moves the selection to the bin.
- `Ctrl+Z` undoes the newest change, and the toast Undo undoes the change before it.
- The **Select box** button drags a box without the Shift key, which suits a touch screen.

## Release checklist

Before a release:

1. Update `CHANGELOG.md` with the changes for the new version.
2. Update `VERSION` to the new version, without a leading `v`. The tag must be `v` plus this value, for example `v1.0.2`.
3. Run `bash bin/build-dist.sh` to rebuild `dist/`.
4. Run focused checks for the changed parts, then `bash bin/check-all.sh dist:check-dist`. Run the full `bash bin/check-all.sh` when time allows.
5. Commit the source, test, documentation and rebuilt `dist/` changes.
6. Tag the release with the matching tag, for example `git tag v1.0.2`, then push the commit and tag. Pushing the tag runs `.github/workflows/release.yml`, which builds `dist/` and publishes the release ZIP. The workflow also signs `dist/` when the optional `FARM_UPDATE_SIGNING_KEY` repository secret is set.
