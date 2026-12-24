#!/usr/bin/env python3
"""Run tests/contrast.html in Chrome to audit colour contrast and forced colours."""
import asyncio
import functools
import http.server
import json
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import threading
import time
import urllib.request
from pathlib import Path

import websockets


def free_port():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


class QuietHandler(http.server.SimpleHTTPRequestHandler):
    def log_message(self, *args):
        pass


def http_json(url):
    with urllib.request.urlopen(url, timeout=2) as response:
        return json.load(response)


class CDP:
    def __init__(self, ws_url):
        self.ws_url = ws_url
        self.ws = None
        self.seq = 0

    async def __aenter__(self):
        self.ws = await websockets.connect(self.ws_url, max_size=None)
        return self

    async def __aexit__(self, *exc):
        if self.ws:
            await self.ws.close()

    async def call(self, method, params=None):
        self.seq += 1
        call_id = self.seq
        await self.ws.send(json.dumps({"id": call_id, "method": method, "params": params or {}}))
        while True:
            message = json.loads(await asyncio.wait_for(self.ws.recv(), timeout=20))
            if message.get("id") == call_id:
                if "error" in message:
                    raise RuntimeError(f"{method}: {message['error']}")
                return message.get("result", {})

    async def evaluate(self, expression):
        result = await self.call("Runtime.evaluate", {
            "expression": expression,
            "returnByValue": True,
            "awaitPromise": True,
        })
        if "exceptionDetails" in result:
            raise RuntimeError(f"evaluate failed: {result['exceptionDetails']}")
        return result.get("result", {}).get("value")


async def run(root):
    server = http.server.ThreadingHTTPServer(
        ("127.0.0.1", 0),
        functools.partial(QuietHandler, directory=str(root)),
    )
    port = server.server_address[1]
    threading.Thread(target=server.serve_forever, daemon=True).start()
    debug_port = free_port()
    profile = tempfile.mkdtemp(prefix="aurora-contrast-")
    chrome = subprocess.Popen(
        [
            os.environ.get("CHROME") or shutil.which("google-chrome") or shutil.which("chromium") or "google-chrome",
            "--headless=new", "--no-sandbox", "--disable-gpu", "--hide-scrollbars",
            "--no-first-run", "--disable-background-networking",
            f"--remote-debugging-port={debug_port}",
            f"--user-data-dir={profile}",
            "--window-size=1280,900",
            "about:blank",
        ],
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    try:
        deadline = time.time() + 15
        page = None
        while time.time() < deadline:
            try:
                pages = http_json(f"http://127.0.0.1:{debug_port}/json/list")
                page = next((item for item in pages if item.get("type") == "page"), None)
                if page and page.get("webSocketDebuggerUrl"):
                    break
            except Exception:
                pass
            await asyncio.sleep(0.2)
        if not page:
            raise RuntimeError("Chrome debugging endpoint did not start")

        async with CDP(page["webSocketDebuggerUrl"]) as cdp:
            await cdp.call("Page.enable")
            await cdp.call("Emulation.setDeviceMetricsOverride", {
                "width": 1280, "height": 900, "deviceScaleFactor": 1, "mobile": False,
            })
            await cdp.call("Page.navigate", {"url": f"http://127.0.0.1:{port}/tests/contrast.html"})
            deadline = time.time() + 25
            ready = False
            while time.time() < deadline:
                try:
                    ready = bool(await cdp.evaluate("Boolean(window.__contrastReady)"))
                except Exception:
                    ready = False
                if ready:
                    break
                await asyncio.sleep(0.2)
            if not ready:
                raise RuntimeError("contrast test page did not finish loading")

            theme_results = await cdp.evaluate("window.__contrast.runThemes()")
            await cdp.call("Emulation.setEmulatedMedia", {
                "media": "screen",
                "features": [{"name": "forced-colors", "value": "active"}],
            })
            await asyncio.sleep(0.15)
            # Send a real Tab key so keyboard focus modality is active for :focus-visible.
            await cdp.call("Input.dispatchKeyEvent", {"type": "rawKeyDown", "key": "Tab", "code": "Tab", "windowsVirtualKeyCode": 9})
            await cdp.call("Input.dispatchKeyEvent", {"type": "keyUp", "key": "Tab", "code": "Tab", "windowsVirtualKeyCode": 9})
            await asyncio.sleep(0.1)
            forced_results = await cdp.evaluate("window.__contrast.runForced()")
            await cdp.call("Emulation.setEmulatedMedia", {"media": "", "features": []})
            area_results = await cdp.evaluate("window.__contrast.runAreaPills()")
            errors = await cdp.evaluate("window.__contrastError || ''")
            results = list(theme_results or []) + list(forced_results or []) + list(area_results or [])
            if errors and not any(item.get("name") == "app loads" for item in results):
                results.append({"name": "app loads", "ok": False, "detail": errors})
            failed = [item for item in results if not item.get("ok")]
            print(f"CONTRAST {len(results) - len(failed)}/{len(results)} {'FAIL' if failed else 'PASS'}")
            for item in results:
                prefix = "PASS" if item.get("ok") else "FAIL"
                print(f"{prefix} {item.get('name', '')}" + ("" if item.get("ok") or not item.get("detail") else f" :: {item['detail']}"))
            return 1 if failed else 0
    finally:
        chrome.terminate()
        try:
            chrome.wait(timeout=5)
        except subprocess.TimeoutExpired:
            chrome.kill()
        server.shutdown()
        shutil.rmtree(profile, ignore_errors=True)


if __name__ == "__main__":
    root = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[2]
    sys.exit(asyncio.run(run(root)))
