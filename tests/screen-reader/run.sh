#!/usr/bin/env bash
# Optional real screen-reader smoke check with Orca and Chrome.
# Skips cleanly when Orca, Xvfb, Speech Dispatcher, Chrome or Python
# websockets are not installed.
set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
for tool in orca xvfb-run dbus-run-session speech-dispatcher xte metacity; do
  if ! command -v "$tool" >/dev/null 2>&1; then
    echo "SKIP screen-reader check: $tool is not available."
    exit 0
  fi
done
CHROME="${CHROME:-$(command -v google-chrome || command -v chromium || command -v chromium-browser || true)}"
if [ -z "$CHROME" ] || [ ! -x "$CHROME" ]; then
  echo "SKIP screen-reader check: Chrome or Chromium is not available."
  exit 0
fi
if ! python3 -c 'import websockets' >/dev/null 2>&1; then
  echo "SKIP screen-reader check: python3 websockets is not available."
  exit 0
fi
CHROME="$CHROME" exec dbus-run-session -- xvfb-run -a python3 "$ROOT/tests/screen-reader/check.py" "$ROOT"
