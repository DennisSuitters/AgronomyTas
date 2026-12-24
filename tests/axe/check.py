#!/usr/bin/env python3
"""Run tests/axe.html in Chrome and scan the main editor states in each theme with axe-core."""
import asyncio
import functools
import http.server
import json
import sys
import threading
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from axe_common import open_chrome


class QuietHandler(http.server.SimpleHTTPRequestHandler):
    def log_message(self, *args):
        pass


STATES = [
    ("initial", "initial editor"),
    ("area-form", "area form"),
    ("layers", "Layers panel"),
    ("new-farm", "New farm dialog"),
    ("restore-preview", "Restore preview dialog"),
    ("medicine-report", "Medicine report"),
    ("audit-report", "Audit report"),
]
THEMES = ["light", "dark", "hc"]

LOG = []


def check(name, ok, detail=""):
    LOG.append(("PASS " if ok else "FAIL ") + name + ("" if ok or not detail else " :: " + detail))


def format_violations(violations):
    parts = []
    for item in violations:
        node_text = ""
        if item["nodes"]:
            node = item["nodes"][0]
            node_text = f" [{node['target']}: {node['summary']}]"
        parts.append(f"{item['id']} ({item['impact']}) x{len(item['nodes'])}{node_text}")
    return " | ".join(parts[:8])


async def run(root):
    server = http.server.ThreadingHTTPServer(
        ("127.0.0.1", 0), functools.partial(QuietHandler, directory=str(root)),
    )
    port = server.server_address[1]
    threading.Thread(target=server.serve_forever, daemon=True).start()
    try:
        async with open_chrome("aurora-axe-") as cdp:
            await cdp.call("Page.enable")
            await cdp.call("Emulation.setDeviceMetricsOverride", {
                "width": 1280, "height": 900, "deviceScaleFactor": 1, "mobile": False,
            })
            await cdp.call("Page.navigate", {"url": f"http://127.0.0.1:{port}/tests/axe.html"})
            await cdp.wait_for("window.__axePage && window.__axePage.ready === true", "page ready", 20)
            await cdp.wait_for("document.querySelectorAll('.fe-feature-row').length === 1", "farm rows", 10)

            version = await cdp.evaluate("window.axe && window.axe.version || ''")
            check("axe-core 4.10.2 loads", version == "4.10.2", str(version))

            errors = await cdp.evaluate("window.__axePage.errors || []")
            check("no page errors on load", not errors, " | ".join(errors[:2]))

            for state, label in STATES:
                try:
                    await cdp.evaluate(f"window.__axePage.open({json.dumps(state)})")
                    opened = True
                    detail = ""
                except Exception as error:
                    opened = False
                    detail = str(error)
                check(f"{label} opens", opened, detail)
                if not opened:
                    continue
                for theme in THEMES:
                    name = f"{label} ({theme} theme)"
                    try:
                        result = await cdp.evaluate(f"window.__axePage.scan({json.dumps(theme)})")
                        violations = result.get("violations") or []
                        check(name, len(violations) == 0, format_violations(violations))
                    except Exception as error:
                        check(name, False, str(error))

            errors = await cdp.evaluate("window.__axePage.errors || []")
            check("no page errors", not errors, " | ".join(errors[:2]))
    finally:
        server.shutdown()

    failed = sum(1 for line in LOG if line.startswith("FAIL"))
    title = f"AXE {len(LOG) - failed}/{len(LOG)} {'PASS' if not failed else 'FAIL'}"
    print(title)
    for line in LOG:
        print(line)
    return 0 if not failed else 1


if __name__ == "__main__":
    root = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[2]
    sys.exit(asyncio.run(run(root)))
