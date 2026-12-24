#!/usr/bin/env bash
# Check the standalone login, install, settings, admin and docs pages with axe-core.
# Starts a temporary app copy and database, then removes them. Skips when Chrome
# or Python websockets is missing.
set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
CHROME="${CHROME:-$(command -v google-chrome || command -v chromium || command -v chromium-browser || true)}"
if [ -z "$CHROME" ] || [ ! -x "$CHROME" ]; then
  echo "SKIP standalone axe check: Chrome or Chromium is not available."
  exit 0
fi
if ! python3 -c 'import websockets' >/dev/null 2>&1; then
  echo "SKIP standalone axe check: python3 websockets is not available."
  exit 0
fi
if [ ! -f "$ROOT/vendor/axe-core/axe.min.js" ]; then
  echo "FAIL standalone axe check: vendor/axe-core/axe.min.js is missing." >&2
  exit 1
fi
CHROME="$CHROME" exec python3 "$ROOT/tests/axe-standalone/check.py" "$ROOT"
