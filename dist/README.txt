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
  VERSION               App version (1.0.3)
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
  VERSION holds the app version, for example 1.0.3. The editor shows it next
  to the title at the top of the left panel.

The build stamp
  version.txt holds the build time in UTC and a short fingerprint of the
  editor files, for example 2026-12-14.0930-1a2b3c4.
