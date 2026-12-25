#!/usr/bin/env bash
# Check that dist/ is the same as the sources it is built from.
# It builds the files again in a temporary folder and compares them.
# Run: bin/check-dist.sh
set -euo pipefail
cd "$(dirname "$0")/.."

BUN="${BUN:-$(command -v bun || true)}"
if [ -z "$BUN" ] || [ ! -x "$BUN" ]; then
  echo "bun is needed for this check. Set BUN to the bun program." >&2
  exit 1
fi

if [ ! -f vendor/aurora-toasts/auroratoasts.mjs ]; then
  echo "AuroraToasts is missing. Keep the AuroraToasts project next to this folder so vendor/aurora-toasts links to it." >&2
  exit 1
fi

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

"$BUN" build assets/editor.js --minify --format=esm --outfile "$TMP/farm-editor.js" >/dev/null
"$BUN" build assets/style.css --minify --outfile "$TMP/farm-editor.css" >/dev/null
cat vendor/aurorabox.min.css >> "$TMP/farm-editor.css"

status=0
for file in farm-editor.js farm-editor.css; do
  if ! cmp -s "$TMP/$file" "dist/$file"; then
    echo "dist/$file does not match the sources. Run bin/build-dist.sh."
    status=1
  fi
done

for file in api.php config.php index.php login.php logout.php install.php \
    account.php forgot-password.php reset-password.php login-background.php \
    admin-users.php admin-user.php admin-features.php reports.php rainfall.php docs.php router.php .htaccess \
    sw.js manifest.webmanifest assets/logo.svg assets/icon-192.png assets/icon-512.png \
    assets/icon-maskable-512.png assets/apple-touch-icon.png uploads/login/.htaccess \
    lib/FarmStore.php lib/FarmApi.php lib/FarmAccess.php lib/FarmAccounts.php \
    lib/FarmMail.php lib/FarmRuntime.php lib/FarmPage.php lib/geometry.php \
    lib/password_compat.php lib/schema.php vendor/aurorabox.min.js vendor/aurorabox.min.css \
    schema.sql VERSION LICENSE bin/load-schema.php bin/migrate.php bin/send-reminders.php; do
  if ! cmp -s "$file" "dist/$file"; then
    echo "dist/$file does not match the sources. Run bin/build-dist.sh."
    status=1
  fi
done

if [ ! -f dist/config.example.php ] || [ ! -f dist/index.html ] || [ ! -f dist/version.txt ] || [ ! -f dist/VERSION ] || [ ! -f dist/LICENSE ] \
    || [ ! -f dist/bin/load-schema.php ] || [ ! -f dist/bin/migrate.php ] \
    || [ ! -f dist/bin/send-reminders.php ] || [ ! -f dist/schema.sql ]; then
  echo "dist/ is missing a required file. Run bin/build-dist.sh."
  status=1
fi

# The fallback page must keep the safe-area viewport and point at index.php.
if ! grep -q 'viewport-fit=cover' dist/index.html || ! grep -q 'index.php' dist/index.html; then
  echo "dist/index.html must point at index.php and keep viewport-fit=cover."
  status=1
fi
if ! grep -q "'mode' => 'login'" dist/config.example.php; then
  echo "dist/config.example.php must show the standalone login mode."
  status=1
fi

# The server files carry the gate work: the demo seed and the stored SVG.
if ! grep -q "'gates' => \[\['at'" lib/FarmStore.php; then
  echo "The demo seed has no gate. Add one to lib/FarmStore.php."
  status=1
fi
if ! grep -q 'data-role="gate"' lib/geometry.php; then
  echo "The stored SVG has no gate. Add it to lib/geometry.php."
  status=1
fi

if [ "$status" -eq 0 ]; then
  echo "dist/ matches the sources."
fi
exit "$status"
