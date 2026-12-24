#!/usr/bin/env python3
"""Optional real screen-reader smoke check with Orca, Chrome and AT-SPI."""
import asyncio
import functools
import http.server
import json
import os
import re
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


def http_json(url):
    with urllib.request.urlopen(url, timeout=2) as response:
        return json.load(response)


class QuietHandler(http.server.SimpleHTTPRequestHandler):
    def log_message(self, *args):
        pass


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

def read_log(path, offset=0):
    try:
        with open(path, "r", encoding="utf-8", errors="replace") as handle:
            handle.seek(offset)
            return handle.read(), handle.tell()
    except FileNotFoundError:
        return "", offset


def normalize(text):
    return re.sub(r"\s+", " ", text).lower()


async def run(root):
    tmp = tempfile.mkdtemp(prefix="aurora-sr-")
    runtime = os.path.join(tmp, "runtime")
    prefs = os.path.join(tmp, "prefs")
    profile = os.path.join(tmp, "chrome")
    for folder in (runtime, prefs):
        os.makedirs(folder, exist_ok=True)
    os.chmod(runtime, 0o700)
    debug_file = os.path.join(tmp, "orca-debug.out")
    env = os.environ.copy()
    env["XDG_RUNTIME_DIR"] = runtime
    env["XDG_CONFIG_HOME"] = os.path.join(tmp, "config")
    env["XDG_CACHE_HOME"] = os.path.join(tmp, "cache")
    env["NO_AT_BRIDGE"] = "0"
    os.makedirs(env["XDG_CONFIG_HOME"], exist_ok=True)
    os.makedirs(env["XDG_CACHE_HOME"], exist_ok=True)
    spd_config = os.path.join(env["XDG_CONFIG_HOME"], "speech-dispatcher")
    spd_log = os.path.join(tmp, "spd-log")
    os.makedirs(spd_config, exist_ok=True)
    os.makedirs(spd_log, exist_ok=True)
    with open(os.path.join(spd_config, "speechd.conf"), "w", encoding="utf-8") as conf:
        conf.write(f'DefaultModule dummy\nAddModule "dummy" "sd_dummy" ""\nLogLevel 3\nLogDir "{spd_log}"\n')

    server = http.server.ThreadingHTTPServer(
        ("127.0.0.1", 0),
        functools.partial(QuietHandler, directory=str(root)),
    )
    port = server.server_address[1]
    threading.Thread(target=server.serve_forever, daemon=True).start()

    wm = None
    speechd = None
    orca = None
    chrome = None
    speechd_pidfile = os.path.join(tmp, "speechd.pid")
    try:
        if shutil.which("metacity"):
            wm = subprocess.Popen(
                ["metacity", "--sm-disable"], env=env,
                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
            )
            await asyncio.sleep(0.5)
        # Speech Dispatcher stores its socket under XDG_RUNTIME_DIR.
        os.makedirs(os.path.join(runtime, "speech-dispatcher"), exist_ok=True)
        speechd = subprocess.Popen(
            ["speech-dispatcher", "-d", "-P", speechd_pidfile],
            env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        )
        socket_path = os.path.join(runtime, "speech-dispatcher", "speechd.sock")
        deadline = time.time() + 6
        while time.time() < deadline and not os.path.exists(socket_path):
            time.sleep(0.1)

        orca = subprocess.Popen(
            ["orca", f"--debug-file={debug_file}", "--replace", "-u", prefs],
            env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        )
        await asyncio.sleep(2.0)

        debug_port = free_port()
        chrome = subprocess.Popen(
            [
                os.environ.get("CHROME") or shutil.which("google-chrome") or shutil.which("chromium") or "google-chrome",
                "--no-sandbox", "--disable-gpu", "--disable-dev-shm-usage",
                "--force-renderer-accessibility", "--no-first-run",
                "--disable-background-networking", "--disable-default-apps",
                "--password-store=basic", "--use-mock-keychain",
                f"--remote-debugging-port={debug_port}",
                f"--user-data-dir={profile}",
                "--window-size=1200,900",
                f"http://127.0.0.1:{port}/tests/screen-reader.html",
            ],
            env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        )

        deadline = time.time() + 20
        page = None
        while time.time() < deadline:
            try:
                pages = http_json(f"http://127.0.0.1:{debug_port}/json/list")
                page = next((item for item in pages if item.get("type") == "page"), None)
                if page and page.get("webSocketDebuggerUrl"):
                    break
            except Exception:
                pass
            await asyncio.sleep(0.25)
        if not page:
            raise RuntimeError("Chrome debugging endpoint did not start")

        failures = []
        async with CDP(page["webSocketDebuggerUrl"]) as cdp:
            deadline = time.time() + 20
            ready = False
            while time.time() < deadline:
                try:
                    ready = bool(await cdp.evaluate("Boolean(window.__srReady)"))
                except Exception:
                    ready = False
                if ready:
                    break
                await asyncio.sleep(0.25)
            if not ready:
                try:
                    info = await cdp.evaluate("({ url: location.href, title: document.title, text: document.body?.innerText?.slice(0, 400) })")
                except Exception as exc:
                    info = repr(exc)
                raise RuntimeError(f"screen-reader test page did not finish loading: {info}")

            # Give Chrome real X11 focus with a click on the start button.
            await cdp.call("Page.bringToFront")
            win = await cdp.call("Browser.getWindowForTarget", {"targetId": page["id"]})
            bounds = win.get("bounds", {})
            geometry = await cdp.evaluate("({ innerWidth, innerHeight, outerWidth, outerHeight })")
            chrome_h = max(0, geometry.get("outerHeight", 900) - geometry.get("innerHeight", 800))
            chrome_w = max(0, geometry.get("outerWidth", 1200) - geometry.get("innerWidth", 1200))
            sx = int(bounds.get("left", 0) + chrome_w / 2 + 80)
            sy = int(bounds.get("top", 0) + chrome_h + 40)
            result = await asyncio.to_thread(
                subprocess.run,
                ["xte", f"mousemove {sx} {sy}", "mouseclick 1"],
                env=os.environ, timeout=5, capture_output=True,
            )
            if result.returncode != 0:
                raise RuntimeError(f"xte click failed: {result.stderr!r}")
            await asyncio.sleep(3.0)

            offset = 0
            log_text, offset = read_log(debug_file, offset)

            restore = await cdp.evaluate("window.__sr.openRestore()")
            await asyncio.sleep(1.3)
            log_text, offset = read_log(debug_file, offset)
            spoken = normalize(log_text)
            restore_ok = (
                "check this backup before restore" in spoken
                and ("this removes 3 items" in spoken or "backup restore counts" in spoken)
            )
            print(("PASS " if restore_ok else "FAIL ")
                  + "Orca speaks the restore preview heading and summary"
                  + ("" if restore_ok else f" (focus {restore}, log {spoken[-300:]})"))
            if not restore_ok:
                failures.append("restore preview speech")

            await cdp.evaluate("window.__sr.closeDialog()")
            await asyncio.sleep(0.5)

            medicine = await cdp.evaluate("window.__sr.openMedicine()")
            await asyncio.sleep(1.5)
            new_log, offset = read_log(debug_file, offset)
            spoken = normalize(new_log)
            medicine_ok = (
                "medicine use and withdrawal report" in spoken
                or ("medicine use" in spoken and "print report" in spoken)
            )
            print(("PASS " if medicine_ok else "FAIL ")
                  + "Orca speaks the medicine report name"
                  + ("" if medicine_ok else f" (focus {medicine}, log {spoken[-300:]})"))
            if not medicine_ok:
                failures.append("medicine report speech")

            await cdp.evaluate("window.__sr.closeReport()")
            await asyncio.sleep(0.3)

            extra_checks = [
                ("focusBackupWarning", "Orca speaks the backup warning", "backup warning",
                 lambda spoken: "last restore drill failed" in spoken),
                ("focusOfflineGuide", "Orca speaks the offline conflict guide", "offline guide",
                 lambda spoken: "changed on server" in spoken and "use server" in spoken),
                ("focusPatternToggle", "Orca speaks the print-safe pattern toggle", "pattern toggle",
                 lambda spoken: "patterns" in spoken or "print safe" in spoken),
                ("openAudit", "Orca speaks the change and audit report", "audit report",
                 lambda spoken: "audit" in spoken and "report" in spoken),
                ("focusWorkerBanner", "Orca speaks the worker banner", "worker banner",
                 lambda spoken: "worker access" in spoken or "add records" in spoken),
            ]
            for method, label, short, predicate in extra_checks:
                await cdp.evaluate(f"window.__sr.{method}()")
                await asyncio.sleep(1.5)
                new_log, offset = read_log(debug_file, offset)
                spoken = normalize(new_log)
                ok = predicate(spoken)
                print(("PASS " if ok else "FAIL ") + label
                      + ("" if ok else f" (log {spoken[-300:]})"))
                if not ok:
                    failures.append(short)
                if method == "openAudit":
                    await cdp.evaluate("window.__sr.closeReport()")
                    await asyncio.sleep(0.3)

        return 1 if failures else 0
    finally:
        for proc in (chrome, orca, speechd, wm):
            if proc and proc.poll() is None:
                proc.terminate()
        try:
            if os.path.exists(speechd_pidfile):
                pid = int(Path(speechd_pidfile).read_text().strip())
                try:
                    os.kill(pid, 15)
                except ProcessLookupError:
                    pass
        except Exception:
            pass
        for proc in (chrome, orca, speechd, wm):
            if proc:
                try:
                    proc.wait(timeout=4)
                except subprocess.TimeoutExpired:
                    proc.kill()
        server.shutdown()
        shutil.rmtree(tmp, ignore_errors=True)


if __name__ == "__main__":
    root = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[2]
    sys.exit(asyncio.run(run(root)))
