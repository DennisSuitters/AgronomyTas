#!/usr/bin/env bash
# Check keyboard overlap, reduced motion and orientation changes in Chrome.
set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
CHROME="${CHROME:-$(command -v google-chrome || command -v chromium || command -v chromium-browser || true)}"
if [ -z "$CHROME" ] || [ ! -x "$CHROME" ]; then
  echo "SKIP accessibility viewport check: Chrome or Chromium is not available."
  exit 0
fi
if ! python3 -c 'import websockets' >/dev/null 2>&1; then
  echo "SKIP accessibility viewport check: python3 websockets is not available."
  exit 0
fi
CHROME="$CHROME" exec python3 "$ROOT/tests/a11y/check.py" "$ROOT"
