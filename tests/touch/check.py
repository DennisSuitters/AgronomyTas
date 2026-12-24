#!/usr/bin/env python3
"""Run tests/touch.html in Chrome with touch, phone and safe-area emulation."""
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
            message = json.loads(await asyncio.wait_for(self.ws.recv(), timeout=15))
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
        return result.get("result", {}).get("value")


async def run(root):
    server = http.server.ThreadingHTTPServer(
        ("127.0.0.1", 0),
        functools.partial(QuietHandler, directory=str(root)),
    )
    port = server.server_address[1]
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    debug_port = free_port()
    profile = tempfile.mkdtemp(prefix="aurora-touch-")
    chrome = subprocess.Popen(
        [
            os.environ.get("CHROME") or shutil.which("google-chrome") or shutil.which("chromium") or "google-chrome",
            "--headless=new", "--no-sandbox", "--disable-gpu", "--hide-scrollbars",
            "--no-first-run", "--disable-background-networking",
            f"--remote-debugging-port={debug_port}",
            f"--user-data-dir={profile}",
            "--window-size=430,900",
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
                "width": 390, "height": 844, "deviceScaleFactor": 1, "mobile": True,
                "screenWidth": 390, "screenHeight": 844,
            })
            await cdp.call("Emulation.setTouchEmulationEnabled", {"enabled": True, "maxTouchPoints": 5})
            await cdp.call("Emulation.setSafeAreaInsetsOverride", {
                "insets": {"top": 24, "right": 16, "bottom": 20, "left": 16},
            })
            await cdp.call("Page.navigate", {"url": f"http://127.0.0.1:{port}/tests/touch.html"})

            deadline = time.time() + 30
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
            print(title or "TOUCH no result")
            if output:
                print(output)
            if status != "pass":
                if not output:
                    print("FAIL touch check did not finish")
                return 1
            return 0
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
