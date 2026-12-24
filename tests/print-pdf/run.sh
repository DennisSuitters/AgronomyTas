#!/usr/bin/env bash
# Real browser check for the printable farm summary PDF.
# Run: tests/print-pdf/run.sh
# It starts a temporary PHP server, checks the report layout with a 32 px root
# font size, prints tests/print-report.html at normal and large text with Chrome,
# then checks the PDF pages and text. It reads and writes no farm data.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
CHROME="${CHROME:-$(command -v google-chrome || command -v chromium || true)}"
if [ -z "$CHROME" ] || [ ! -x "$CHROME" ]; then
  echo "Chrome or Chromium is needed for the PDF check." >&2
  exit 1
fi
for tool in php pdftotext pdfinfo; do
  if ! command -v "$tool" >/dev/null 2>&1; then
    echo "$tool is needed for the PDF check." >&2
    exit 1
  fi
done

TMP="$(mktemp -d)"
PORT="$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); $n = stream_socket_get_name($s, false); echo substr($n, strrpos($n, ":") + 1);')"
BASE="http://127.0.0.1:$PORT"
PDF="$TMP/farm-summary.pdf"
LARGE_PDF="$TMP/farm-summary-large.pdf"
LOG="$TMP/server.log"
SERVER_PID=""

cleanup() {
  if [ -n "$SERVER_PID" ] && kill -0 "$SERVER_PID" 2>/dev/null; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
  fi
  rm -rf "$TMP"
}
trap cleanup EXIT

php -S "127.0.0.1:$PORT" -t "$ROOT" >"$LOG" 2>&1 &
SERVER_PID=$!
READY=0
for _ in $(seq 1 80); do
  if curl -fsS "$BASE/tests/print-report.html" >/dev/null 2>&1; then
    READY=1
    break
  fi
  sleep 0.1
done
if [ "$READY" -ne 1 ]; then
  echo "The temporary PHP server did not start." >&2
  cat "$LOG" >&2 || true
  exit 1
fi

print_pdf() {
  local url="$1"
  local out="$2"
  local profile="$3"
  local log="$4"
  mkdir -p "$profile"
  timeout 90 "$CHROME" --headless=new --no-sandbox --disable-gpu \
    --user-data-dir="$profile" --no-first-run --disable-background-networking \
    --virtual-time-budget=8000 --no-pdf-header-footer \
    --print-to-pdf="$out" "$url" >"$log" 2>&1
}

FAILED=0

# Check the large-text report in the browser before printing it.
if timeout 90 "$CHROME" --headless=new --no-sandbox --disable-gpu \
  --user-data-dir="$TMP/chrome-profile-layout" --no-first-run --disable-background-networking \
  --window-size=1100,900 --virtual-time-budget=12000 --dump-dom \
  "$BASE/tests/print-report.html?large=1&inspect=1" \
  >"$TMP/large-layout.html" 2>"$TMP/large-layout.log"; then
  LAYOUT_TITLE="$(grep -o '<title>[^<]*</title>' "$TMP/large-layout.html" | head -1 | sed 's/<\/\?title>//g')"
  if grep -q '<title>PRINT LARGE LAYOUT [0-9]*/[0-9]* PASS</title>' "$TMP/large-layout.html"; then
    echo "PASS the large-text report fits before printing ($LAYOUT_TITLE)"
  else
    echo "FAIL the large-text report fits before printing (${LAYOUT_TITLE:-no title})"
    if grep -q 'id="print-layout-output"' "$TMP/large-layout.html"; then
      php -r '
        $html = file_get_contents($argv[1]);
        if (preg_match("#<pre[^>]*id=\"print-layout-output\"[^>]*>(.*?)</pre>#s", $html, $m)) {
          echo html_entity_decode(strip_tags($m[1])) . "\n";
        }
      ' "$TMP/large-layout.html" | grep -E '^FAIL' | head -40 || true
    fi
    tail -5 "$TMP/large-layout.log" || true
    FAILED=1
  fi
else
  echo "FAIL the large-text report layout check could not run"
  cat "$TMP/large-layout.log" >&2 || true
  FAILED=1
fi

if ! print_pdf "$BASE/tests/print-report.html" "$PDF" "$TMP/chrome-profile-normal" "$TMP/chrome.log"; then
  echo "Chrome could not print the report to PDF." >&2
  cat "$TMP/chrome.log" >&2 || true
  exit 1
fi
if [ ! -s "$PDF" ]; then
  echo "The PDF file was not made." >&2
  cat "$TMP/chrome.log" >&2 || true
  exit 1
fi

PAGES="$(pdfinfo "$PDF" | awk '/^Pages:/ { print $2 }')"
if [ -z "$PAGES" ] || [ "$PAGES" -lt 1 ]; then
  echo "FAIL PDF has no pages"
  exit 1
fi
pdftotext "$PDF" "$TMP/report.txt"
TEXT="$(tr '\n' ' ' < "$TMP/report.txt")"
check_text() {
  local label="$1"
  local pattern="$2"
  if printf '%s' "$TEXT" | grep -Eq "$pattern"; then
    echo "PASS $label"
  else
    echo "FAIL $label"
    FAILED=1
  fi
}

check_text "the PDF has the farm and report title" 'Print Farm.*Farm summary'
check_text "the PDF has the map snapshot heading" 'Map snapshot'
check_text "the PDF has farm setup details" 'Farm setup'
check_text "the PDF has farm notes" 'River paddock.*Rotate cattle every 10 days'
check_text "the PDF has the stocking table" 'Animal count and stocking rate by area'
check_text "the PDF has the reminder section" 'Check water trough'
check_text "the PDF has the generated date footer" 'Generated [0-9]{4}-[0-9]{2}-[0-9]{2}'
check_text "the PDF has page counters" 'Page 1 of [0-9]+'
if printf '%s' "$TEXT" | grep -q 'Print summary'; then
  echo "FAIL the PDF hides the report action buttons"
  FAILED=1
else
  echo "PASS the PDF hides the report action buttons"
fi

QR_PDF="$TMP/farm-qr-labels.pdf"
if ! print_pdf "$BASE/tests/print-report.html?report=qr" "$QR_PDF" "$TMP/chrome-profile-qr" "$TMP/chrome-qr.log"; then
  echo "Chrome could not print the QR label sheet to PDF." >&2
  cat "$TMP/chrome-qr.log" >&2 || true
  exit 1
fi
if [ ! -s "$QR_PDF" ]; then
  echo "FAIL the QR label PDF file was not made."
  FAILED=1
else
  pdftotext "$QR_PDF" "$TMP/qr-labels.txt"
  QR_TEXT="$(tr '\n' ' ' < "$TMP/qr-labels.txt")"
  TEXT="$QR_TEXT"
  check_text "the QR label PDF has the report title and gate label" 'QR labels.*Gate 1'
  check_text "the QR label PDF has the area names and gate width" 'Market garden.*River paddock.*3\.2 m'
  if printf '%s' "$QR_TEXT" | grep -Eq 'Print labels|Close'; then
    echo "FAIL the QR label PDF hides the report action buttons"
    FAILED=1
  else
    echo "PASS the QR label PDF hides the report action buttons"
  fi
fi

if ! print_pdf "$BASE/tests/print-report.html?large=1" "$LARGE_PDF" "$TMP/chrome-profile-large" "$TMP/chrome-large.log"; then
  echo "Chrome could not print the large-text report to PDF." >&2
  cat "$TMP/chrome-large.log" >&2 || true
  exit 1
fi
if [ ! -s "$LARGE_PDF" ]; then
  echo "The large-text PDF file was not made." >&2
  cat "$TMP/chrome-large.log" >&2 || true
  exit 1
fi

PAGES_LARGE="$(pdfinfo "$LARGE_PDF" | awk '/^Pages:/ { print $2 }')"
if [ -z "$PAGES_LARGE" ] || [ "$PAGES_LARGE" -lt 1 ]; then
  echo "FAIL the large-text PDF has no pages"
  PAGES_LARGE=0
  FAILED=1
else
  pdftotext "$LARGE_PDF" "$TMP/report-large.txt"
  TEXT="$(tr '\n' ' ' < "$TMP/report-large.txt")"
  check_text "the large-text PDF has the farm and report title" 'Print Farm.*Farm summary'
  check_text "the large-text PDF has the map snapshot heading" 'Map snapshot'
  check_text "the large-text PDF has farm setup details" 'Farm setup'
  check_text "the large-text PDF has farm notes" 'River paddock.*Rotate cattle every 10 days'
  check_text "the large-text PDF has the stocking table" 'Animal count and stocking rate by area'
  check_text "the large-text PDF has the reminder section" 'Check water trough'
  check_text "the large-text PDF has the generated date footer" 'Generated [0-9]{4}-[0-9]{2}-[0-9]{2}'
  check_text "the large-text PDF has page counters" 'Page 1 of [0-9]+'
  check_text "the large-text PDF keeps long area names and notes" 'shelter belt.*north gate.*packing shed'
  check_text "the large-text PDF keeps the long reminder title start" 'pump pressure before'
  check_text "the large-text PDF keeps the long reminder title end" 'the weekend'
  if printf '%s' "$TEXT" | grep -q 'Print summary'; then
    echo "FAIL the large-text PDF hides the report action buttons"
    FAILED=1
  else
    echo "PASS the large-text PDF hides the report action buttons"
  fi
fi

if [ "$FAILED" -eq 0 ]; then
  echo "PRINT PDF CHECK PASS (normal $PAGES page(s), large $PAGES_LARGE page(s))"
else
  echo "PRINT PDF CHECK FAIL"
  exit 1
fi
