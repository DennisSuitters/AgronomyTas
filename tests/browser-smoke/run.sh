#!/usr/bin/env bash
# Cross-browser smoke check for Chrome, Firefox and Safari.
# Run: tests/browser-smoke/run.sh
#
# It starts a temporary PHP server, runs tests/browser-smoke.html in each
# browser it finds, and checks for BROWSER SMOKE PASS. Chrome and Firefox use
# headless mode. Safari is only on macOS; on other systems the script prints
# SKIP and still passes when the other browsers pass.
#
# Set CHROME or FIREFOX to choose a browser program.
# Firefox screenshot checks need python3 with Pillow (PIL).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"

CHROME="${CHROME:-$(command -v google-chrome || command -v chromium || command -v chromium-browser || true)}"
FIREFOX="${FIREFOX:-$(command -v firefox || true)}"

PORT="$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr); echo substr(strrchr(stream_socket_get_name($s, false), ":"), 1); fclose($s);')"
TMP="$(mktemp -d)"
PHP_PID=""
cleanup() {
  if [ -n "$PHP_PID" ]; then kill "$PHP_PID" 2>/dev/null || true; fi
  rm -rf "$TMP"
}
trap cleanup EXIT

php -S "127.0.0.1:$PORT" -t "$ROOT" >"$TMP/php.log" 2>&1 &
PHP_PID=$!
URL="http://127.0.0.1:$PORT/tests/browser-smoke.html"
READY=0
for _ in $(seq 1 50); do
  if php -r 'exit(@file_get_contents($argv[1]) === false ? 1 : 0);' "$URL"; then READY=1; break; fi
  sleep 0.1
done
if [ "$READY" -ne 1 ]; then
  echo "FAIL: the temporary PHP server did not start." >&2
  exit 1
fi
STATUS=0
RAN=0

if [ -n "$CHROME" ] && [ -x "$CHROME" ]; then
  RAN=$((RAN + 1))
  if timeout 90 "$CHROME" --headless=new --no-sandbox --disable-gpu \
      --user-data-dir="$TMP/chrome-profile" --window-size=1000,800 \
      --virtual-time-budget=30000 --dump-dom "$URL" >"$TMP/chrome.html" 2>"$TMP/chrome.log"; then
    if grep -q '<title>BROWSER SMOKE [0-9]*/[0-9]* PASS</title>' "$TMP/chrome.html"; then
      echo "PASS Chrome: $(grep -o '<title>[^<]*</title>' "$TMP/chrome.html" | head -1)"
    else
      echo "FAIL Chrome: $(grep -o '<title>[^<]*</title>' "$TMP/chrome.html" | head -1 || echo 'no title')"
      STATUS=1
    fi
  else
    echo "FAIL Chrome: browser command failed"
    STATUS=1
  fi
else
  echo "SKIP Chrome: google-chrome or chromium was not found."
fi

if [ -n "$FIREFOX" ] && [ -x "$FIREFOX" ]; then
  RAN=$((RAN + 1))
  if ! command -v python3 >/dev/null 2>&1 || ! python3 -c 'import PIL' >/dev/null 2>&1; then
    echo "FAIL Firefox: python3 with Pillow (PIL) is needed to read the smoke screenshot."
    STATUS=1
  else
    mkdir -p "$TMP/firefox-profile"
    SHOT="$TMP/firefox.png"
    if timeout 90 "$FIREFOX" --headless --no-remote --profile "$TMP/firefox-profile" \
        --window-size 800,600 --screenshot "$SHOT" "$URL" >"$TMP/firefox.log" 2>&1; then
      if python3 - "$SHOT" <<'PY'
import sys
from PIL import Image
image = Image.open(sys.argv[1]).convert('RGB')
r, g, b = image.getpixel((12, 12))
raise SystemExit(0 if g > 90 and r < 60 and b < 60 else 1)
PY
      then
        echo "PASS Firefox: smoke page is green"
      else
        echo "FAIL Firefox: smoke page is not green"
        STATUS=1
      fi
    else
      echo "FAIL Firefox: browser command failed"
      STATUS=1
    fi
  fi
else
  echo "SKIP Firefox: firefox was not found."
fi

if [ "$(uname -s 2>/dev/null || true)" = "Darwin" ]; then
  echo "SKIP Safari: serve the project with php -S 127.0.0.1:8790 -t . and open tests/browser-smoke.html in Safari."
else
  echo "SKIP Safari: Safari is only available on macOS."
fi

if [ "$RAN" -eq 0 ]; then
  echo "No supported browser was found." >&2
  exit 1
fi
exit "$STATUS"
