#!/usr/bin/env bash
# Check large text and keyboard map use in Chrome and Firefox.
# Reports SKIP for WebKit/Safari when no supported browser is available.
# Run: bash tests/cross-browser/run.sh
set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
exec python3 "$ROOT/tests/cross-browser/check.py" "$ROOT"
