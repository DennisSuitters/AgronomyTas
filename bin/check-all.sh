#!/usr/bin/env bash
# Run every AgronomyTas check with one command.
# Run: bin/check-all.sh            (all checks)
#      bin/check-all.sh --list     (list the check names)
#      bin/check-all.sh browser    (only checks whose name contains "browser")
#      bin/check-all.sh php: schema
#
# It copies the app without core/config.local.php, makes a temporary database, exports
# FARM_DSN and the other FARM_ database settings, and starts one temporary PHP
# server on a free local port that serves the copy. Then it runs the PHP checks,
# the real-API browser check, the service worker check, the PDF check, the browser
# smoke check, the dist check and every browser check page. Browser pages run in
# parallel; set BROWSER_JOBS to change how many run at once (default 4). Temporary files stay
# in the system temp folder and are removed, and the temporary database is dropped,
# at the end. It never opens or changes the farm database. The API checks that
# call the running site add their own rows and remove them again in the copy.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

PHP="${PHP:-$(command -v php || true)}"
CHROME="${CHROME:-$(command -v google-chrome || command -v chromium || command -v chromium-browser || true)}"

if [ -z "$PHP" ] || [ ! -x "$PHP" ]; then
  echo "php is needed for this check." >&2
  exit 1
fi

PHP_CHECKS=(
  schema-check
  migration-backup-check
  live-schema-check
  followups-store-check
  gate-pest-followups-store-check
  soil-sections-store-check
  soil-api-check
  equipment-api-check
  sensor-api-check
  followups-api-check
  access-check
  auth-hardening-check
  standalone-check
  remaining-followups-check
  ten-followups-api-check
  extras-api-check
  all-followups-api-check
  final-followups-api-check
  new-followups-api-check
  new-tools-check
  docs-sync-check
  embedding-guide-check
  area-divide-api-check
  merge-api-check
  photo-delete-api-check
)

BROWSER_PAGES=(
  additions.html
  area-extras.html
  area-tools.html
  aria.html
  cms-bridge.html
  dist-bundle.html
  device-profiles.html
  eid.html
  errors.html
  all-followups.html
  extras.html
  farm-isolation.html
  final-followups.html
  followups.html
  gates.html
  gate-pest.html
  gate-pest-followups.html
  keyboard.html
  labels.html
  large-farm.html
  lock-calculators.html
  marquee-select.html
  mobile-panels.html
  native-dialogs.html
  next-followups.html
  new-followups.html
  new-tools.html
  offline-persistence.html
  offline-stock.html
  pages.html
  panel-handles.html
  performance.html
  photo-gallery.html
  races.html
  remaining-followups.html
  responsive.html
  safety.html
  shape-followups.html
  shape-layout.html
  soil-offline.html
  equipment.html
  sensors.html
  sensor-followups.html
  sensor-settings.html
  soil-sections.html
  ten-followups.html
  toasts.html
  undo.html
)

ALL_NAMES=()
for name in "${PHP_CHECKS[@]}"; do ALL_NAMES+=("php:$name"); done
ALL_NAMES+=("php:real-api")
ALL_NAMES+=("script:service-worker" "script:print-pdf" "script:browser-smoke" "script:touch-profile" "script:qr-check" "script:map-import-check" "script:large-text" "script:contrast" "script:tooltips-check" "script:axe" "script:axe-standalone" "script:a11y-viewport" "script:cross-browser" "script:screen-reader" "dist:check-dist")
for page in "${BROWSER_PAGES[@]}"; do ALL_NAMES+=("browser:$page"); done

if [ "${1:-}" = "--list" ]; then
  printf '%s\n' "${ALL_NAMES[@]}"
  exit 0
fi

FILTERS=("$@")
selected() {
  local name="$1"
  if [ "${#FILTERS[@]}" -eq 0 ]; then
    return 0
  fi
  local filter
  for filter in "${FILTERS[@]}"; do
    case "$name" in
      *"$filter"*) return 0 ;;
    esac
  done
  return 1
}

if [ -z "$CHROME" ] || [ ! -x "$CHROME" ]; then
  echo "Chrome or Chromium is needed for the browser checks." >&2
  exit 1
fi

TMP="$(mktemp -d "${TMPDIR:-/tmp}/farm-check-all-XXXXXX")"
APP="$TMP/app"
SERVER_PID=""
DB_NAME=""
cleanup() {
  if [ -n "$SERVER_PID" ] && kill -0 "$SERVER_PID" 2>/dev/null; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
  fi
  if [ -n "$DB_NAME" ]; then
    "$PHP" -r '
      $dsn = (string) getenv("FARM_DSN");
      if (!preg_match("/dbname=([A-Za-z0-9_]+)/", $dsn, $m)) exit(0);
      $name = $m[1];
      if (!preg_match("/^farm_checkall_[A-Za-z0-9_]+$/", $name)) exit(0);
      $server = trim((string) preg_replace("/dbname=[^;]*;?/", "", $dsn), ";");
      try {
        $pdo = new PDO($server, (string) getenv("FARM_DB_USER"), (string) getenv("FARM_DB_PASSWORD"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("DROP DATABASE IF EXISTS `$name`");
      } catch (Throwable $error) {}
    ' >/dev/null 2>&1 || true
  fi
  rm -rf "$TMP"
}
trap cleanup EXIT

mkdir -p "$APP"
tar -C "$ROOT" --exclude=.git --exclude=core/config.local.php --dereference -cf - . | tar -C "$APP" -xf -
DB_NAME="farm_checkall_$(date +%s)_$$_$RANDOM"
eval "$("$PHP" -r '
  $root = $argv[1];
  $db = $argv[2];
  $c = require $root . "/core/config.php";
  $dsn = (string) $c["dsn"];
  if (!preg_match("/dbname=([^;]+)/", $dsn, $m) || $m[1] === $db) {
    fwrite(STDERR, "config.php does not give a database connection.\n");
    exit(1);
  }
  $server = trim((string) preg_replace("/dbname=[^;]*;?/", "", $dsn), ";");
  $pdo = new PDO($server, (string) $c["user"], (string) $c["password"], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $pdo->exec("CREATE DATABASE `" . $db . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
  $tempDsn = preg_match("/dbname=/", $dsn)
    ? preg_replace("/dbname=[^;]*/", "dbname=" . $db, $dsn)
    : rtrim($dsn, ";") . ";dbname=" . $db;
  echo "export FARM_DSN=" . escapeshellarg((string) $tempDsn) . "\n";
  echo "export FARM_DB_USER=" . escapeshellarg((string) $c["user"]) . "\n";
  echo "export FARM_DB_PASSWORD=" . escapeshellarg((string) $c["password"]) . "\n";
  echo "export FARM_TABLE_PREFIX=" . escapeshellarg((string) ($c["prefix"] ?? "farm_")) . "\n";
' "$ROOT" "$DB_NAME")"
(cd "$APP" && "$PHP" -r '
  require "lib/FarmStore.php";
  $config = require "core/config.php";
  $pdo = new PDO($config["dsn"], $config["user"], $config["password"], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
  $store = new FarmStore($pdo, (string) $config["prefix"], $config);
  $store->ensureSchema();
  $store->seedIfEmpty();
  $prefix = (string) ($config["prefix"] ?? "farm_");
  $stmt = $pdo->prepare("INSERT IGNORE INTO `{$prefix}users` (`username`, `name`, `email`, `password_hash`, `role`, `farms`, `active`) VALUES (?, ?, ?, ?, ?, ?, 1)");
  $stmt->execute(["check-manager", "Check Manager", "check-manager@example.test", password_hash("check-pass-123", PASSWORD_DEFAULT), "manager", "*"]);
') >"$TMP/seed.log" 2>&1 || { cat "$TMP/seed.log" >&2; exit 1; }

PORT="$("$PHP" -r '$s = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr); echo substr(strrchr(stream_socket_get_name($s, false), ":"), 1); fclose($s);')"
# The test server runs in login mode with a temporary manager account.
# The API checks sign in with these values through FARM_CHECK_USER and
# FARM_CHECK_PASSWORD. The app default login mode is not changed.
CHECK_USER="check-manager"
CHECK_PASSWORD="check-pass-123"
CHECK_AUTH_USERS="$("$PHP" -r '
  echo json_encode([$argv[1] => [
    "name" => "Check Manager",
    "password_hash" => password_hash($argv[2], PASSWORD_DEFAULT),
    "role" => "manager",
    "farms" => "*",
  ]], JSON_UNESCAPED_SLASHES);
' "$CHECK_USER" "$CHECK_PASSWORD")"
export FARM_CHECK_USER="$CHECK_USER"
export FARM_CHECK_PASSWORD="$CHECK_PASSWORD"
FARM_ALLOW_TESTS=1 FARM_AUTH_MODE=login FARM_AUTH_USERS="$CHECK_AUTH_USERS" \
  FARM_SESSION_NAME="farm_check_all_session" \
  "$PHP" -S "127.0.0.1:$PORT" -t "$APP" "$APP/index.php" >"$TMP/server.log" 2>&1 &
SERVER_PID=$!

READY=0
for _ in $(seq 1 100); do
  if "$PHP" -r '$c = stream_context_create(["http" => ["timeout" => 2, "ignore_errors" => true]]); exit(@file_get_contents($argv[1], false, $c) === false ? 1 : 0);' "http://127.0.0.1:$PORT/install" >/dev/null 2>&1; then
    READY=1
    break
  fi
  if ! kill -0 "$SERVER_PID" 2>/dev/null; then
    break
  fi
  sleep 0.1
done
if [ "$READY" -ne 1 ]; then
  echo "FAIL: the temporary PHP server did not start." >&2
  cat "$TMP/server.log" >&2 || true
  exit 1
fi
export FARM_URL="http://127.0.0.1:$PORT"

PASSED=0
FAILED=0
SKIPPED=0
STARTED_AT="$(date +%s)"
FAILED_NAMES=()

show_failure() {
  local name="$1" log="$2"
  echo "  --- last lines of $name ---"
  tail -n 40 "$log" 2>/dev/null | sed 's/^/  /' || true
}

# Run one command check. The command writes to the log file.
run_command_check() {
  local name="$1"
  shift
  if ! selected "$name"; then
    return 0
  fi
  local log="$TMP/check.log"
  local cwd="${CHECK_CWD:-$ROOT}"
  : >"$log"
  echo "RUN  $name"
  if (cd "$cwd" && timeout 600 "$@") >"$log" 2>&1; then
    echo "PASS $name"
    PASSED=$((PASSED + 1))
  else
    echo "FAIL $name"
    show_failure "$name" "$log"
    FAILED=$((FAILED + 1))
    FAILED_NAMES+=("$name")
  fi
}

BROWSER_JOBS="${BROWSER_JOBS:-4}"
BROWSER_RESULTS="$TMP/browser-results"
mkdir -p "$BROWSER_RESULTS"

run_browser_page() {
  local page="$1"
  local name="browser:$page"
  local result="$BROWSER_RESULTS/$page"
  if [ "$page" = "dist-bundle.html" ] && ! selected "dist:check-dist"; then
    # dist-bundle needs dist/ to match the sources. Skip it when the user only asks for other checks.
    if [ "${#FILTERS[@]}" -gt 0 ]; then
      case " ${FILTERS[*]} " in
        *browser*|*dist*) ;;
        *) return 0 ;;
      esac
    fi
  fi
  local profile="$TMP/chrome-$page"
  local dom="$TMP/dom-$page.html"
  local log="$TMP/chrome-$page.log"
  mkdir -p "$profile"
  echo "RUN  $name"
  # Virtual time runs ahead of slow real work when several browsers run at once.
  if timeout 150 "$CHROME" --headless=new --no-sandbox --disable-gpu \
      --user-data-dir="$profile" --window-size=1440,1000 \
      --virtual-time-budget=60000 --dump-dom \
      "http://127.0.0.1:$PORT/tests/$page" >"$dom" 2>"$log"; then
    local title
    title="$(grep -o '<title>[^<]*</title>' "$dom" | head -1 | sed 's/<\/\?title>//g')"
    if grep -q '<title>[^<]* PASS</title>' "$dom" && ! grep -q '<title>[^<]* FAIL</title>' "$dom"; then
      echo "PASS $name ($title)" > "$result"
    else
      echo "FAIL $name (${title:-no title})" > "$result"
      {
        echo "Title: ${title:-no title}"
        if grep -q 'id="check-output"' "$dom"; then
          "$PHP" -r '
            $html = file_get_contents($argv[1]);
            if (preg_match("#<pre[^>]*id=\"check-output\"[^>]*>(.*?)</pre>#s", $html, $m)) {
              echo html_entity_decode(strip_tags($m[1])) . "\n";
            }
          ' "$dom" | grep -E '^FAIL' | head -40 || true
        fi
        cat "$log" | tail -5
      } >"$TMP/fail-$page.log" 2>&1
      show_failure "$name" "$TMP/fail-$page.log"
    fi
  else
    echo "FAIL $name (browser command failed)" > "$result"
    show_failure "$name" "$log"
  fi
  rm -rf "$profile" "$dom"
}

CHECK_CWD="$APP"
for name in "${PHP_CHECKS[@]}"; do
  run_command_check "php:$name" "$PHP" "tests/$name.php"
done
run_command_check "php:real-api" "$PHP" tests/real-api/run.php
CHECK_CWD="$ROOT"
run_command_check "script:service-worker" bash tests/service-worker/run.sh
run_command_check "script:print-pdf" bash tests/print-pdf/run.sh
run_command_check "script:browser-smoke" bash tests/browser-smoke/run.sh
run_command_check "script:touch-profile" bash tests/touch/run.sh
run_command_check "script:qr-check" node tests/qr-check.mjs
run_command_check "script:map-import-check" node tests/map-import-check.mjs
run_command_check "script:large-text" bash tests/large-text/run.sh
run_command_check "script:contrast" bash tests/contrast/run.sh
run_command_check "script:tooltips-check" bash tests/tooltips/run.sh
run_command_check "script:axe" bash tests/axe/run.sh
run_command_check "script:axe-standalone" bash tests/axe-standalone/run.sh
run_command_check "script:a11y-viewport" bash tests/a11y/run.sh
run_command_check "script:cross-browser" bash tests/cross-browser/run.sh
run_command_check "script:screen-reader" bash tests/screen-reader/run.sh
run_command_check "dist:check-dist" bash bin/check-dist.sh
BROWSER_RUNNING=()
for page in "${BROWSER_PAGES[@]}"; do
  if ! selected "browser:$page"; then
    continue
  fi
  run_browser_page "$page" &
  BROWSER_RUNNING+=("$!")
  while [ "${#BROWSER_RUNNING[@]}" -ge "$BROWSER_JOBS" ]; do
    wait -n 2>/dev/null || true
    STILL_RUNNING=()
    for pid in "${BROWSER_RUNNING[@]}"; do
      if kill -0 "$pid" 2>/dev/null; then STILL_RUNNING+=("$pid"); fi
    done
    BROWSER_RUNNING=("${STILL_RUNNING[@]}")
  done
done
for pid in "${BROWSER_RUNNING[@]}"; do
  wait "$pid" 2>/dev/null || true
done
for page in "${BROWSER_PAGES[@]}"; do
  if [ -f "$BROWSER_RESULTS/$page" ]; then
    line="$(cat "$BROWSER_RESULTS/$page")"
    echo "$line"
    case "$line" in
      PASS*) PASSED=$((PASSED + 1)) ;;
      *) FAILED=$((FAILED + 1)); FAILED_NAMES+=("browser:$page") ;;
    esac
  fi
done

ELAPSED=$(( $(date +%s) - STARTED_AT ))
echo "----------------------------------------"
echo "Checks: $((PASSED + FAILED)) run, $PASSED passed, $FAILED failed ($ELAPSED s)"
if [ "$FAILED" -gt 0 ]; then
  echo "Failed checks: ${FAILED_NAMES[*]}"
  exit 1
fi
echo "ALL CHECKS PASS"
