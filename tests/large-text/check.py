#!/usr/bin/env python3
"""Run tests/large-text.html with browser font scaling and text spacing profiles."""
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


PROFILES = [
    {
        "name": "desktop", "width": 1024, "height": 768, "mobile": False,
        "touch": False, "dpr": 1, "spacing": False, "insets": None,
    },
    {
        "name": "phone", "width": 390, "height": 844, "mobile": True,
        "touch": True, "dpr": 1, "spacing": False,
        "insets": {"top": 24, "right": 16, "bottom": 20, "left": 16},
    },
    {
        "name": "landscape", "width": 667, "height": 375, "mobile": True,
        "touch": True, "dpr": 1, "spacing": False,
        "insets": {"top": 0, "right": 16, "bottom": 12, "left": 16},
    },
    {
        "name": "zoom200", "width": 512, "height": 384, "mobile": False,
        "touch": False, "dpr": 2, "spacing": False, "insets": None,
    },
    {
        "name": "spacing-desktop", "width": 1024, "height": 768, "mobile": False,
        "touch": False, "dpr": 1, "spacing": True, "insets": None,
    },
    {
        "name": "spacing-phone", "width": 390, "height": 844, "mobile": True,
        "touch": True, "dpr": 1, "spacing": True,
        "insets": {"top": 24, "right": 16, "bottom": 20, "left": 16},
    },
]


async def run_profile(cdp, port, profile):
    query = f"?profile={profile['name']}" + ("&spacing=1" if profile["spacing"] else "")
    await cdp.call("Page.enable")
    await cdp.call("Emulation.setDeviceMetricsOverride", {
        "width": profile["width"], "height": profile["height"],
        "deviceScaleFactor": profile["dpr"], "mobile": profile["mobile"],
        "screenWidth": profile["width"], "screenHeight": profile["height"],
    })
    if profile["touch"]:
        await cdp.call("Emulation.setTouchEmulationEnabled", {"enabled": True, "maxTouchPoints": 5})
    else:
        await cdp.call("Emulation.setTouchEmulationEnabled", {"enabled": False})
    insets = profile["insets"] or {"top": 0, "right": 0, "bottom": 0, "left": 0}
    try:
        await cdp.call("Emulation.setSafeAreaInsetsOverride", {"insets": insets})
    except Exception:
        pass
    if profile["spacing"]:
        await cdp.call("Page.setFontSizes", {"fontSizes": {"standard": 16, "fixed": 16}})
    else:
        await cdp.call("Page.setFontSizes", {"fontSizes": {"standard": 32, "fixed": 32}})
    await cdp.call("Page.navigate", {
        "url": f"http://127.0.0.1:{port}/tests/large-text.html{query}",
    })

    deadline = time.time() + 35
    status = ""
    while time.time() < deadline:
        try:
            status = await cdp.evaluate("document.body?.dataset?.checkStatus || ''")
        except Exception:
            status = ""
        if status in ("pass", "fail"):
            break
        await asyncio.sleep(0.2)
    title = await cdp.evaluate("document.title || ''")
    output = await cdp.evaluate("document.querySelector('#check-output')?.textContent || ''")
    print(title or f"{profile['name']} no result")
    if output:
        print(output)
    elif status != "pass":
        print(f"FAIL {profile['name']} check did not finish")
    return status == "pass"


async def run(root):
    server = http.server.ThreadingHTTPServer(
        ("127.0.0.1", 0),
        functools.partial(QuietHandler, directory=str(root)),
    )
    port = server.server_address[1]
    threading.Thread(target=server.serve_forever, daemon=True).start()
    debug_port = free_port()
    profile_dir = tempfile.mkdtemp(prefix="aurora-large-text-")
    chrome = subprocess.Popen(
        [
            os.environ.get("CHROME") or shutil.which("google-chrome") or shutil.which("chromium") or "google-chrome",
            "--headless=new", "--no-sandbox", "--disable-gpu", "--hide-scrollbars",
            "--no-first-run", "--disable-background-networking",
            f"--remote-debugging-port={debug_port}",
            f"--user-data-dir={profile_dir}",
            "--window-size=1024,768",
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

        passed = True
        async with CDP(page["webSocketDebuggerUrl"]) as cdp:
            for profile in PROFILES:
                print(f"--- profile: {profile['name']} ({profile['width']}x{profile['height']}, font {'16 px spacing' if profile['spacing'] else '32 px'}) ---")
                if not await run_profile(cdp, port, profile):
                    passed = False
        return 0 if passed else 1
    finally:
        chrome.terminate()
        try:
            chrome.wait(timeout=5)
        except subprocess.TimeoutExpired:
            chrome.kill()
        server.shutdown()
        shutil.rmtree(profile_dir, ignore_errors=True)


if __name__ == "__main__":
    root = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[2]
    sys.exit(asyncio.run(run(root)))
