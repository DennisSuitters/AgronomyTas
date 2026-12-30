#!/usr/bin/env bash
# Build the dist folder: the complete standalone app, ready to run.
# The editor scripts and styles are combined and minified. The PHP pages, API,
# libraries, icons and vendor files are copied.
# Run: bin/build-dist.sh
set -euo pipefail
cd "$(dirname "$0")/.."
APP_VERSION="$(tr -d '[:space:]' < VERSION)"

BUN="${BUN:-$(command -v bun || true)}"
if [ -z "$BUN" ] || [ ! -x "$BUN" ]; then
  echo "bun is needed to build the dist folder. Set BUN to the bun program." >&2
  exit 1
fi

if [ ! -f vendor/aurora-toasts/auroratoasts.mjs ]; then
  echo "AuroraToasts is missing. Keep the AuroraToasts project next to this folder so vendor/aurora-toasts links to it." >&2
  exit 1
fi

# Keep a local config.local.php in dist/core/ across a rebuild.
LOCAL_CONFIG=""
if [ -f dist/core/config.local.php ]; then
  LOCAL_CONFIG="$(mktemp)"
  cp dist/core/config.local.php "$LOCAL_CONFIG"
fi

rm -rf dist
mkdir -p dist/core dist/icons dist/assets dist/vendor dist/lib dist/bin dist/uploads/login

echo "Bundling the scripts and the styles…"
"$BUN" build assets/editor.js --minify --format=esm --outfile dist/farm-editor.js
"$BUN" build assets/style.css --minify --outfile dist/farm-editor.css
# The page loads the app styles first, then the vendor styles.
cat vendor/aurorabox.min.css >> dist/farm-editor.css

cp icons/*.svg dist/icons/
cp assets/logo.svg assets/icon-192.png assets/icon-512.png assets/icon-maskable-512.png assets/apple-touch-icon.png dist/assets/
cp -R assets/plants dist/assets/
cp uploads/login/.htaccess dist/uploads/login/.htaccess
cp vendor/aurorabox.min.js vendor/aurorabox.min.css dist/vendor/
cp sw.js manifest.webmanifest schema.sql VERSION LICENSE dist/

# Standalone pages, API, router and config live in core/. Only index.php is in the root.
cp index.php .htaccess dist/
cp core/api.php core/config.php core/login.php core/logout.php core/install.php dist/core/
cp core/account.php core/forgot-password.php core/reset-password.php core/login-background.php dist/core/
cp core/admin-users.php core/admin-user.php core/admin-features.php core/reports.php core/chemical-stock.php core/feed-stock.php core/equipment.php core/sensors.php core/soil.php core/rainfall.php core/plant-settings.php core/photos.php core/docs.php core/router.php dist/core/

# These files are all the app needs at run time.
cp lib/FarmStore.php lib/FarmApi.php lib/FarmAccess.php lib/FarmAccounts.php \
   lib/FarmMail.php lib/FarmRuntime.php lib/FarmPage.php lib/FarmUpdater.php \
   lib/geometry.php lib/password_compat.php lib/schema.php dist/lib/

# Run-from-folder tools: database load/upgrade and outside-editor alerts.
cp bin/load-schema.php bin/migrate.php bin/send-reminders.php dist/bin/

if [ -n "$LOCAL_CONFIG" ]; then
  cp "$LOCAL_CONFIG" dist/core/config.local.php
  rm -f "$LOCAL_CONFIG"
fi

# The stamp names this build: the time plus a short fingerprint of the files.
STAMP_TIME="$(date -u +%Y-%m-%d.%H%M)"
STAMP_HASH="$(cat dist/farm-editor.js dist/farm-editor.css | sha256sum | cut -c1-7)"
BUILD_STAMP="$STAMP_TIME-$STAMP_HASH"
printf '%s\n' "$BUILD_STAMP" > dist/version.txt

cat > dist/index.html <<'EOF'
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#2f5d8a">
  <link rel="icon" type="image/svg+xml" href="assets/logo.svg">
  <meta http-equiv="refresh" content="0; url=index.php">
  <title>AgronomyTas</title>
</head>
<body>
  <p><a href="index.php">Open AgronomyTas</a></p>
</body>
</html>
EOF

cat > dist/core/config.example.php <<'EOF'
<?php
// Copy this file to core/config.local.php and change the values, or open /install
// in a browser and let the installer write config.local.php for you.
return [
    'dsn' => 'mysql:host=127.0.0.1;dbname=farm;charset=utf8mb4',
    'user' => 'farm_user',
    'password' => 'change-me',
    'prefix' => 'farm_',
    // Public base URL for password reset links. Empty uses the request host.
    'site_url' => '',
    // Standalone sign-in. Accounts live in the SQL users table.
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
        // Minutes a sign-in email code stays valid, and the number of tries.
        'two_factor_ttl' => 600,
        'two_factor_max_attempts' => 5,
    ],
    // Password reset links and email sign-in codes.
    'mail' => [
        'from' => 'farm@example.com',
        'from_name' => 'AgronomyTas',
        // Write mail to a file instead of sending it. Useful for tests.
        'log_file' => '',
        'reset_ttl' => 3600,
    ],
    // Optional photo folder and public URL. Empty uses uploads/photos.
    // 'photos' => [
    //     'dir' => '',
    //     'url' => '',
    //     'quota_bytes' => 52428800,
    // ],
    // Optional OpenWeatherMap key for the weather widget.
    // provider: forecast (5-day key) or onecall (One Call 3.0 key, 8 days).
    // 'weather' => [
    //     'openweather_api_key' => 'change-me',
    //     'provider' => 'forecast',
    //     'key_secret' => 'optional-key-encryption-secret',
    //     'cache_seconds' => 600,
    //     'stale_seconds' => 86400,
    // ],
    // Optional automatic backup folder and copies to keep.
    // 'backups' => [
    //     'dir' => '',
    //     'keep' => 7,
    //     'key' => 'optional-encryption-secret',
    //     'remote_url' => 'https://backup.example/upload',
    //     'remote_token' => 'change-me',
    // ],
    // Optional alerts sent outside the editor. Run bin/send-reminders.php from cron.
    // 'notifications' => [
    //     'email_to' => 'owner@example.com',
    //     'from' => 'farm@example.com',
    //     'webhook_url' => 'https://alerts.example/hook',
    //     'webhook_token' => 'change-me',
    // ],
    // Optional retention limits in days. Set a value to 0 to keep that data.
    // 'retention' => [
    //     'auth_log_days' => 365,
    //     'history_days' => 730,
    //     'client_ops_days' => 30,
    //     'snapshot_days' => 90,
    // ],
];
EOF

cat > dist/README.txt <<'EOF'
AgronomyTas (standalone)

Files
  index.php             The only PHP file in the root: protected editor page
  core/router.php       Clean URLs and gate for editor files (PHP built-in server)
  core/api.php          PHP API
  core/config.php       Default settings
  core/config.example.php  Copy of the settings, ready to edit
  core/config.local.php    Your database login (made on install or by hand)
  core/login.php        Public sign-in page (own page, outside the editor)
  core/login-background.php  Public image endpoint for the login background
  core/docs.php         Public documentation pages
  core/install.php      Installation page and server check
  core/forgot-password.php   Request a password reset link
  core/reset-password.php    Set a new password from the reset link
  core/account.php      Your settings page (theme and manager site settings)
  core/admin-users.php  Manager: list users
  core/admin-user.php   Manager: create or edit one user
  core/admin-features.php    Redirect old settings paths to /account#site-settings
  core/reports.php      Reports page
  core/chemical-stock.php   Chemical stock page
  core/feed-stock.php   Feed stock page
  core/rainfall.php     Rainfall log page
  core/plant-settings.php Plants page
  core/logout.php       Sign out
  .htaccess             Apache mod_rewrite rules for clean URLs and the gate
  farm-editor.js        Editor scripts, combined and minified
  farm-editor.css       Editor styles and vendor styles, minified
  assets/logo.svg       AgronomyTas logo and browser tab icon
  assets/icon-*.png     App icons for home screens (192, 512 and maskable)
  assets/apple-touch-icon.png  Apple home screen icon
  uploads/login/.htaccess      Blocks direct access to background images
  icons/                Icons the editor loads by name
  vendor/               AuroraBox script and styles
  lib/                  PHP libraries: SQL accounts, feature flags and helpers
  schema.sql            Database tables (optional by-hand setup)
  bin/                  Command-line tools: load-schema.php, migrate.php, send-reminders.php
  sw.js                 Offline map worker
  version.txt           Build stamp
  VERSION               App version ($APP_VERSION)
  LICENSE               MIT license

To run it
  1. Serve this folder with PHP 8 and the root index.php (or core/router.php):
       php -S 127.0.0.1:8790 index.php
     The router keeps editor files behind sign-in and serves clean URLs such
     as /login, /account, /users and /docs. Apache uses the included .htaccess
     mod_rewrite rules. For Nginx, send requests to core/router.php or use
     matching try_files rules, deny /core and /uploads/login, and keep editor
     files behind the session check.
  2. Open http://127.0.0.1:8790/ in a browser.
  3. The app opens install. Check the server check list, enter the database
     details and the first administrator account, then sign in.
     If you prefer, copy core/config.example.php to core/config.local.php first and set
     the database login. core/install.php then asks only for the first account.
  4. Sign in at /login. Managers can add user accounts on the Users page,
     including a read-only account, and open Settings from the navigation bar
     or the editor side panel.
  5. Managers can open Settings to add, replace or remove a login page
     background image, and choose its focal point. The app resizes the image,
     converts it to JPEG and removes photo metadata. Files are stored in
     uploads/login and served by login-background.php.
  6. Set mail.from in core/config.local.php so password reset links and email
     sign-in codes can be sent. Messages include the AgronomyTas name and logo.
     For local tests set mail.log_file (or FARM_MAIL_LOG) to write messages to a
     file.
  7. Optional command-line tools run from this folder:
       php bin/load-schema.php       Load schema.sql into the configured database
       php bin/migrate.php           Update the database tables to this build
       php bin/send-reminders.php    Send due outside-editor alerts (run from cron)

Server requirements
  PHP 8.0 or newer, PDO MySQL, sessions, JSON, mbstring, OpenSSL,
  password_hash/password_verify and random_bytes. PHP Sodium is needed for
  signed app updates and release signing. mail() is needed for
  password resets and email two-factor codes. core/install.php and core/login.php check
  these and show a warning if something is missing. Both pages also warn when
  JavaScript is turned off.

The app makes its own tables on install or the first API request. It adds one
example farm with areas, fences, gates, animals, records, reminders and
rainfall when the database is new. The example farm shows every feature area.

The app version
  VERSION holds the app version, for example $APP_VERSION. The editor shows it next
  to the title at the top of the left panel.

The build stamp
  version.txt holds the build time in UTC and a short fingerprint of the
  editor files, for example 2026-12-14.0930-1a2b3c4.
EOF
sed 's/\$APP_VERSION/'"$APP_VERSION"'/g' dist/README.txt > dist/README.txt.tmp
mv dist/README.txt.tmp dist/README.txt

echo "Done: dist/ $BUILD_STAMP"
