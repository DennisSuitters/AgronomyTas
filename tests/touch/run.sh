#!/usr/bin/env bash
# Check the phone touch profile: coarse pointer, 16 px form text, touch targets
# and safe-area padding. Skips when Chrome or Python websockets is missing.
set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
CHROME="${CHROME:-$(command -v google-chrome || command -v chromium || command -v chromium-browser || true)}"
if [ -z "$CHROME" ] || [ ! -x "$CHROME" ]; then
  echo "SKIP touch check: Chrome or Chromium is not available."
  exit 0
fi
if ! python3 -c 'import websockets' >/dev/null 2>&1; then
  echo "SKIP touch check: python3 websockets is not available."
  exit 0
fi
CHROME="$CHROME" exec python3 "$ROOT/tests/touch/check.py" "$ROOT"
