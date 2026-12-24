#!/usr/bin/env bash
# Real browser check for the offline service worker.
# Run: tests/service-worker/run.sh
# It uses a temporary app copy, a fake API and a temporary Chrome profile.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
BUN="${BUN:-$(command -v bun || true)}"
if [ -z "$BUN" ] || [ ! -x "$BUN" ]; then
  echo "bun is needed to run this check. Set BUN to the bun program." >&2
  exit 1
fi

exec "$BUN" "$(dirname "$0")/check.mjs" "$ROOT"
