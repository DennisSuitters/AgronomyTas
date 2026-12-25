AgronomyTas (standalone)

Files
  index.php             Protected editor page (redirects to login or install)
  login.php             Public sign-in page (own page, outside the editor)
  login-background.php  Public image endpoint for the login background
  docs.php              Public documentation pages
  router.php            Clean URLs and gate for editor files (PHP built-in server)
  .htaccess             Apache mod_rewrite rules for clean URLs and the gate
  install.php           Installation page and server check
  forgot-password.php   Request a password reset link
  reset-password.php    Set a new password from the reset link
  account.php           Your settings page (profile, password, 2FA, login background)
  admin-users.php       Manager: list users
  admin-user.php        Manager: create or edit one user
  admin-features.php    Preferences page: feature flags, weather key and farm tools
  reports.php           Reports page
  rainfall.php          Rainfall log page
  logout.php            Sign out
  farm-editor.js        Editor scripts, combined and minified
  farm-editor.css       Editor styles and vendor styles, minified
  assets/logo.svg       AgronomyTas logo and browser tab icon
  assets/icon-*.png     App icons for home screens (192, 512 and maskable)
  assets/apple-touch-icon.png  Apple home screen icon
  uploads/login/.htaccess      Blocks direct access to background images
  icons/                Icons the editor loads by name
  vendor/               AuroraBox script and styles
  api.php, lib/         PHP API, SQL accounts and feature flags
  schema.sql            Database tables (optional by-hand setup)
  bin/                  Command-line tools: load-schema.php, migrate.php, send-reminders.php
  sw.js                 Offline map worker
  config.php            Default settings
  config.example.php    Copy of the settings, ready to edit
  version.txt           Build stamp
  VERSION               App version (1.0.0)
  LICENSE               MIT license

To run it
  1. Serve this folder with PHP 8 and the router:
       php -S 127.0.0.1:8790 router.php
     The router keeps editor files behind sign-in and serves clean URLs such
     as /login, /account, /users and /docs. Apache uses the included .htaccess
     mod_rewrite rules. For Nginx, send requests to router.php or use matching
     try_files rules, deny /uploads/login, and keep editor files behind the
     session check.
  2. Open http://127.0.0.1:8790/ in a browser.
  3. The app opens install. Check the server check list, enter the database
     details and the first administrator account, then sign in.
     If you prefer, copy config.example.php to config.local.php first and set
     the database login. install.php then asks only for the first account.
  4. Sign in at /login. Use the read-only demo account with the demo button to
     view all features without changing the example farm. Managers can open
     Users and Preferences from the navigation bar or the editor side panel.
  5. Managers can open Settings to add, replace or remove a login page
     background image, and choose its focal point. The app resizes the image,
     converts it to JPEG and removes photo metadata. Files are stored in
     uploads/login and served by login-background.php.
  6. Set mail.from in config.local.php so password reset links and email
     sign-in codes can be sent. Messages include the AgronomyTas name and logo.
     For local tests set mail.log_file (or FARM_MAIL_LOG) to write messages to a
     file.
  7. Optional command-line tools run from this folder:
       php bin/load-schema.php       Load schema.sql into the configured database
       php bin/migrate.php           Update the database tables to this build
       php bin/send-reminders.php    Send due outside-editor alerts (run from cron)

Server requirements
  PHP 8.0 or newer, PDO MySQL, sessions, JSON, mbstring, OpenSSL,
  password_hash/password_verify and random_bytes. mail() is needed for
  password resets and email two-factor codes. install.php and login.php check
  these and show a warning if something is missing. Both pages also warn when
  JavaScript is turned off.

The app makes its own tables on install or the first API request. It adds one
example farm with areas, fences, gates, animals, records, reminders and
rainfall when the database is new. The example farm shows every feature area.

The app version
  VERSION holds the app version, for example 1.0.0. The editor shows it next
  to the title at the top of the left panel.

The build stamp
  version.txt holds the build time in UTC and a short fingerprint of the
  editor files, for example 2026-12-14.0930-1a2b3c4.
