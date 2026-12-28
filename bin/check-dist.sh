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

PHP="${PHP:-$(command -v php || true)}"
if [ -z "$PHP" ] || [ ! -x "$PHP" ]; then
  echo "php is needed for this check." >&2
  exit 1
fi

TMP="$(mktemp -d)"
ROUTE_PID=""
trap 'if [ -n "$ROUTE_PID" ]; then kill "$ROUTE_PID" 2>/dev/null || true; fi; rm -rf "$TMP"' EXIT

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

for file in index.php .htaccess \
    core/api.php core/config.php core/login.php core/logout.php core/install.php \
    core/account.php core/forgot-password.php core/reset-password.php core/login-background.php \
    core/admin-users.php core/admin-user.php core/admin-features.php core/reports.php core/chemical-stock.php core/feed-stock.php core/rainfall.php core/plant-settings.php core/photos.php core/docs.php core/router.php \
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

if [ ! -f dist/core/config.example.php ] || [ ! -f dist/index.html ] || [ ! -f dist/version.txt ] || [ ! -f dist/VERSION ] || [ ! -f dist/LICENSE ] \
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
if ! grep -q "'mode' => 'login'" dist/core/config.example.php; then
  echo "dist/core/config.example.php must show the standalone login mode."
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

# The built-in router must serve the pages and redirect old .php addresses.
ROUTE_PORT="$("$PHP" -r '$s = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr); echo substr(strrchr(stream_socket_get_name($s, false), ":"), 1); fclose($s);')"
"$PHP" -S "127.0.0.1:$ROUTE_PORT" -t dist dist/core/router.php >/dev/null 2>&1 &
ROUTE_PID=$!
"$PHP" -r '
  $base = "http://127.0.0.1:" . $argv[1];
  $opts = ["http" => ["ignore_errors" => true, "follow_location" => 0]];
  $fetchStatus = static function (string $path) use ($base, $opts): int {
    @file_get_contents($base . $path, false, stream_context_create($opts));
    $code = 0;
    foreach ($http_response_header ?? [] as $line) {
      if (preg_match("#^HTTP/\\S+ (\\d+)#", $line, $m)) $code = (int) $m[1];
    }
    return $code;
  };
  for ($i = 0; $i < 100 && $fetchStatus("/login") === 0; $i++) usleep(100000);
  $fail = false;
  foreach (["/reports", "/rainfall", "/preferences"] as $path) {
    $code = $fetchStatus($path);
    if (!in_array($code, [200, 301, 302, 303], true)) {
      echo "dist route $path returned $code. Check dist/core/router.php.\n";
      $fail = true;
    }
  }
  foreach (["/reports.php", "/rainfall.php", "/admin-features.php"] as $path) {
    $code = $fetchStatus($path);
    if ($code !== 301) {
      echo "dist old address $path returned $code, expected 301.\n";
      $fail = true;
    }
  }
  exit($fail ? 1 : 0);
' "$ROUTE_PORT" || status=1
kill "$ROUTE_PID" 2>/dev/null || true
wait "$ROUTE_PID" 2>/dev/null || true
ROUTE_PID=""

if [ "$status" -eq 0 ]; then
  echo "dist/ matches the sources."
fi
exit "$status"
