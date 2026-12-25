#!/usr/bin/env python3
"""Run tests/cross-browser.html in Chrome and Firefox.

Chrome uses CDP with Page.setFontSizes at 32 px. Firefox uses a temporary
profile with its default western font size at 32 px and a screenshot result.
WebKit/Safari is skipped when no supported WebKit browser is available.
"""
import asyncio
import functools
import http.server
import json
import os
import shutil
import socket
import struct
import subprocess
import sys
import tempfile
import threading
import time
import urllib.request
import zlib
from pathlib import Path

try:
    import websockets
except ImportError:
    websockets = None

try:
    from PIL import Image
except ImportError:
    Image = None


CROSS_DONE = threading.Event()
CROSS_REPORT = ""
TINY_PNG = (
    b"\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01"
    b"\x08\x02\x00\x00\x00\x90wS\xde\x00\x00\x00\x0cIDATx\x9cc````\x00"
    b"\x00\x00\x04\x00\x01\xf6\x178U\x00\x00\x00\x00IEND\xaeB`\x82"
)


def free_port():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


class QuietHandler(http.server.SimpleHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        if self.path.startswith("/__cross_done"):
            CROSS_DONE.set()
            self.send_response(204)
            self.send_header("Cache-Control", "no-store")
            self.end_headers()
            return
        if self.path.startswith("/__cross_wait"):
            # Firefox --screenshot waits for the load event. Hold this image open
            # until the page writes its green or red result.
            CROSS_DONE.wait(45)
            try:
                self.send_response(200)
                self.send_header("Content-Type", "image/png")
                self.send_header("Content-Length", str(len(TINY_PNG)))
                self.send_header("Cache-Control", "no-store")
                self.end_headers()
                self.wfile.write(TINY_PNG)
            except (BrokenPipeError, ConnectionResetError):
                pass
            return
        super().do_GET()

    def do_POST(self):
        if not self.path.startswith("/__cross_report"):
            self.send_error(404)
            return
        global CROSS_REPORT
        length = int(self.headers.get("Content-Length") or 0)
        CROSS_REPORT = self.rfile.read(length).decode("utf-8", "replace")
        self.send_response(204)
        self.end_headers()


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
        return result.get("result", {}).get("value")


def browser_path(name):
    env = os.environ.get(name.upper())
    if env:
        return env
    choices = {
        "chrome": ["google-chrome", "chromium", "chromium-browser"],
        "firefox": ["firefox", "firefox-esr"],
    }
    for item in choices[name]:
        found = shutil.which(item)
        if found:
            return found
    return ""


async def run_chrome(url):
    chrome = browser_path("chrome")
    if not chrome or not os.access(chrome, os.X_OK):
        print("SKIP Chrome: google-chrome or chromium was not found.")
        return True
    if websockets is None:
        print("SKIP Chrome: python3 websockets is not available.")
        return True
    debug_port = free_port()
    profile = tempfile.mkdtemp(prefix="aurora-cross-chrome-")
    CROSS_DONE.clear()
    process = subprocess.Popen(
        [
            chrome, "--headless=new", "--no-sandbox", "--disable-gpu", "--hide-scrollbars",
            "--no-first-run", "--disable-background-networking",
            f"--remote-debugging-port={debug_port}", f"--user-data-dir={profile}",
            "--window-size=1024,768", "about:blank",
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
            print("FAIL Chrome: debugging endpoint did not start")
            return False
        async with CDP(page["webSocketDebuggerUrl"]) as cdp:
            await cdp.call("Page.enable")
            await cdp.call("Emulation.setDeviceMetricsOverride", {
                "width": 1024, "height": 768, "deviceScaleFactor": 1, "mobile": False,
            })
            await cdp.call("Page.setFontSizes", {"fontSizes": {"standard": 32, "fixed": 32}})
            await cdp.call("Page.navigate", {"url": url})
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
            print(f"{'PASS' if status == 'pass' else 'FAIL'} Chrome: {title or 'no result'}")
            for line in output.splitlines():
                if status != "pass" or line.startswith("FAIL"):
                    print(f"  {line}")
            if status != "pass" and not output:
                print("  FAIL Chrome check did not finish")
            return status == "pass"
    finally:
        process.terminate()
        try:
            process.wait(timeout=5)
        except subprocess.TimeoutExpired:
            process.kill()
        shutil.rmtree(profile, ignore_errors=True)


def read_png_pixel(path, x=None, y=None):
    data = Path(path).read_bytes()
    if data[:8] != b"\x89PNG\r\n\x1a\n":
        raise RuntimeError("result screenshot is not a PNG")
    pos = 8
    width = height = color_type = None
    idat = bytearray()
    while pos + 8 <= len(data):
        length = struct.unpack(">I", data[pos:pos + 4])[0]
        kind = data[pos + 4:pos + 8]
        chunk = data[pos + 8:pos + 8 + length]
        pos += 12 + length
        if kind == b"IHDR":
            width, height, bit_depth, color_type = struct.unpack(">IIBB", chunk[:10])
            if bit_depth != 8 or color_type not in (2, 6):
                raise RuntimeError("unsupported PNG format")
        elif kind == b"IDAT":
            idat.extend(chunk)
        elif kind == b"IEND":
            break
    if not width or not height:
        raise RuntimeError("PNG has no size")
    channels = 3 if color_type == 2 else 4
    raw = zlib.decompress(bytes(idat))
    stride = width * channels
    previous = bytearray(stride)
    rows = []
    at = 0
    for _ in range(height):
        filter_type = raw[at]
        at += 1
        row = bytearray(raw[at:at + stride])
        at += stride
        for i in range(stride):
            left = row[i - channels] if i >= channels else 0
            up = previous[i]
            up_left = previous[i - channels] if i >= channels else 0
            if filter_type == 1:
                row[i] = (row[i] + left) & 255
            elif filter_type == 2:
                row[i] = (row[i] + up) & 255
            elif filter_type == 3:
                row[i] = (row[i] + ((left + up) // 2)) & 255
            elif filter_type == 4:
                p = left + up - up_left
                pa, pb, pc = abs(p - left), abs(p - up), abs(p - up_left)
                predictor = left if pa <= pb and pa <= pc else up if pb <= pc else up_left
                row[i] = (row[i] + predictor) & 255
        rows.append(row)
        previous = row
    px = width // 2 if x is None else max(0, min(width - 1, x))
    py = height // 2 if y is None else max(0, min(height - 1, y))
    start = px * channels
    return tuple(rows[py][start:start + 3])


def run_firefox_shot(url, label, large_text=False):
    global CROSS_REPORT
    firefox = browser_path("firefox")
    if not firefox or not os.access(firefox, os.X_OK):
        print("SKIP Firefox: firefox was not found.")
        return True
    tmp = tempfile.mkdtemp(prefix="aurora-cross-firefox-")
    profile = os.path.join(tmp, "profile")
    os.makedirs(profile, exist_ok=True)
    CROSS_DONE.clear()
    CROSS_REPORT = ""
    prefs_lines = [
        'user_pref("browser.shell.checkDefaultBrowser", false);',
        'user_pref("browser.startup.homepage_override.mstone", "ignore");',
        'user_pref("datareporting.policy.dataSubmissionEnabled", false);',
        'user_pref("app.update.enabled", false);',
        'user_pref("toolkit.telemetry.enabled", false);',
        'user_pref("browser.aboutwelcome.enabled", false);',
        'user_pref("sidebar.revamp", false);',
    ]
    if large_text:
        prefs_lines = [
            'user_pref("font.size.variable.x-western", 32);',
            'user_pref("font.size.fixed.x-western", 32);',
            'user_pref("font.minimum-size.x-western", 0);',
        ] + prefs_lines
    Path(profile, "user.js").write_text("\n".join(prefs_lines) + "\n", encoding="utf-8")
    shot = os.path.join(tmp, "firefox.png")
    env = os.environ.copy()
    env["MOZ_HEADLESS"] = "1"
    try:
        result = subprocess.run(
            [
                firefox, "--headless", "--no-remote", "--profile", profile,
                "--window-size", "1024,768", "--screenshot", shot, url,
            ],
            env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=180,
        )
        if result.returncode != 0 or not os.path.exists(shot):
            print(f"FAIL Firefox {label}: browser command failed")
            print((result.stderr or b"").decode("utf-8", "replace")[-500:].strip())
            return False
        try:
            if Image is not None:
                image = Image.open(shot).convert("RGB")
                width, height = image.size
                samples = [image.getpixel((10, 10)), image.getpixel((width // 2, height // 2)), image.getpixel((width - 10, 10))]
            else:
                samples = [read_png_pixel(shot, 10, 10)]
        except Exception as exc:
            print(f"FAIL Firefox {label}: could not read the result screenshot: {exc}")
            return False
        green = [rgb for rgb in samples if rgb[1] > 90 and rgb[0] < 60 and rgb[2] < 60]
        red = [rgb for rgb in samples if rgb[0] > 90 and rgb[1] < 60 and rgb[2] < 60]
        if green and not red:
            print(f"PASS Firefox {label}: checks are green")
            return True
        if red and not green:
            print(f"FAIL Firefox {label}: checks are red")
        else:
            print(f"FAIL Firefox {label}: result screenshot was not green or red (pixels {samples})")
        report = CROSS_REPORT.strip()
        for line in report.splitlines():
            print(f"  {line}")
        if not report:
            print("  the page did not report a failure line")
        return False
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


def run_firefox(url):
    return run_firefox_shot(url, "large-text and keyboard", large_text=True)


def webkit_status():
    if os.environ.get("WEBKIT"):
        return os.environ["WEBKIT"]
    for name in ("MiniBrowser", "webkit2gtk-driver", "safaridriver"):
        found = shutil.which(name)
        if found:
            return found
    return ""


async def run(root):
    server = http.server.ThreadingHTTPServer(
        ("127.0.0.1", 0),
        functools.partial(QuietHandler, directory=str(root)),
    )
    port = server.server_address[1]
    threading.Thread(target=server.serve_forever, daemon=True).start()
    url = f"http://127.0.0.1:{port}/tests/cross-browser.html"
    try:
        results = []
        if browser_path("chrome"):
            results.append(await run_chrome(url))
        else:
            print("SKIP Chrome: google-chrome or chromium was not found.")
        if browser_path("firefox"):
            results.append(await asyncio.to_thread(run_firefox, url))
            for page in ("final-followups.html", "new-followups.html", "offline-persistence.html", "new-tools.html"):
                page_url = f"http://127.0.0.1:{port}/tests/cross-browser-page.html?page={page}"
                results.append(await asyncio.to_thread(run_firefox_shot, page_url, f"{page} key checks"))
        else:
            print("SKIP Firefox: firefox was not found.")
        if not webkit_status():
            print("SKIP WebKit/Safari: no supported headless WebKit browser is available on this system.")
        else:
            print(f"SKIP WebKit/Safari: the WebKit runner is not available for {webkit_status()} on this system. Run tests/cross-browser/run.sh on macOS for Safari.")
        if not any(browser_path(name) for name in ("chrome", "firefox")):
            print("FAIL no supported browser was found.")
            return False
        return all(results)
    finally:
        server.shutdown()


if __name__ == "__main__":
    root = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[2]
    sys.exit(0 if asyncio.run(run(root)) else 1)
