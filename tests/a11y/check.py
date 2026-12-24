#!/usr/bin/env python3
"""Run tests/a11y.html in Chrome with phone, keyboard, motion and rotation emulation."""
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

    async def wait_for(self, expression, label, timeout=10):
        deadline = time.time() + timeout
        last_error = None
        while time.time() < deadline:
            try:
                value = await self.evaluate(expression)
                if value:
                    return value
            except Exception as error:
                last_error = error
            await asyncio.sleep(0.12)
        raise RuntimeError(f"timeout: {label} ({last_error or 'false'})")


LOG = []


def check(name, ok, detail=""):
    LOG.append(("PASS " if ok else "FAIL ") + name + ("" if ok or not detail else " :: " + detail))


async def set_viewport(cdp, width, height, mobile=True, touch=True):
    await cdp.call("Emulation.setDeviceMetricsOverride", {
        "width": width, "height": height, "deviceScaleFactor": 1, "mobile": mobile,
        "screenWidth": width, "screenHeight": height,
    })
    await cdp.call("Emulation.setTouchEmulationEnabled", {
        "enabled": touch, **({"maxTouchPoints": 5} if touch else {}),
    })
    try:
        await cdp.call("Emulation.setSafeAreaInsetsOverride", {
            "insets": {"top": 24 if mobile else 0, "right": 16 if mobile else 0,
                       "bottom": 20 if mobile else 0, "left": 16 if mobile else 0},
        })
    except Exception:
        pass


async def load_page(cdp, port):
    await cdp.call("Page.navigate", {"url": f"http://127.0.0.1:{port}/tests/a11y.html?t={time.time()}"})
    await cdp.wait_for("window.__a11y && window.__a11y.ready === true", "page ready", 15)
    await cdp.wait_for("document.querySelectorAll('.fe-feature-row').length === 1", "farm rows", 10)


HELPERS = """
const __a11yWait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const __a11yBox = (el) => {
  const b = el.getBoundingClientRect();
  return { left: b.left, top: b.top, right: b.right, bottom: b.bottom, width: b.width, height: b.height };
};
const __a11yVisible = (el) => {
  if (!el) return false;
  const b = el.getBoundingClientRect();
  const style = getComputedStyle(el);
  return style.display !== 'none' && style.visibility !== 'hidden'
    && b.width > 0 && b.height > 0 && !el.closest('[hidden]');
};
const __a11yInside = (inner, outer, pad = 1) => inner.left >= outer.left - pad && inner.right <= outer.right + pad
  && inner.top >= outer.top - pad && inner.bottom <= outer.bottom + pad;
"""


async def test_keyboard_overlap(cdp, port):
    await set_viewport(cdp, 390, 844)
    await load_page(cdp, port)
    focused = await cdp.evaluate(f"""
    (async () => {{
      {HELPERS}
      document.querySelector('[data-feature-row="1"]').click();
      for (let i = 0; i < 100 && !document.querySelector('form[data-form="feature"] input[name="name"]'); i += 1) {{
        await __a11yWait(30);
      }}
      const input = document.querySelector('form[data-form="feature"] input[name="name"]');
      input.focus();
      await __a11yWait(150);
      const box = __a11yBox(input);
      return {{ tag: document.activeElement?.tagName || '', top: box.top, bottom: box.bottom, vh: innerHeight }};
    }})()
    """)
    await set_viewport(cdp, 390, 480)
    await asyncio.sleep(0.45)
    shrunk = await cdp.evaluate(f"""
    (async () => {{
      {HELPERS}
      await __a11yWait(80);
      const active = document.activeElement;
      const box = active ? __a11yBox(active) : null;
      const mount = document.querySelector('.fe-mount');
      return {{
        tag: active?.tagName || '',
        name: active?.getAttribute?.('name') || '',
        top: box?.top ?? -999,
        bottom: box?.bottom ?? 9999,
        vh: window.visualViewport?.height || innerHeight,
        fevh: getComputedStyle(mount).getPropertyValue('--fe-vh').trim(),
        innerW: innerWidth,
        scrollW: document.documentElement.scrollWidth,
      }};
    }})()
    """)
    check(
        "the focused field stays above an on-screen keyboard that shortens the viewport",
        shrunk["tag"] == "INPUT" and shrunk["name"] == "name"
        and shrunk["top"] >= -1 and shrunk["bottom"] <= shrunk["vh"] + 1
        and shrunk["fevh"] == "480px",
        f"before {focused}, after {shrunk}",
    )

    report = await cdp.evaluate(f"""
    (async () => {{
      {HELPERS}
      document.querySelector('[data-action="toggle-layers"]').click();
      let button = null;
      for (let i = 0; i < 100 && !(button = document.querySelector('[data-action="medicine-report"]')); i += 1) {{
        await __a11yWait(30);
      }}
      button.click();
      let node = null;
      for (let i = 0; i < 150; i += 1) {{
        node = document.querySelector('[data-el="report"]');
        if (node && !node.hidden && node.querySelector('[data-medicine-medicine]') && node.querySelector('.fe-medicine-group')) break;
        await __a11yWait(30);
      }}
      await __a11yWait(80);
      const box = __a11yBox(node);
      const card = node.querySelector('.fe-report-card');
      const title = node.querySelector('#fe-report-title');
      const actions = [...node.querySelectorAll('.fe-report-actions > *')].filter((item) => item.matches('button, input, select'));
      const reachable = [];
      for (const action of actions) {{
        action.scrollIntoView({{ block: 'nearest', inline: 'nearest' }});
        await __a11yWait(25);
        reachable.push(__a11yVisible(action) && __a11yBox(action).height >= 24 && __a11yInside(__a11yBox(action), __a11yBox(node)));
      }}
      node.scrollTop = 0;
      await __a11yWait(25);
      const titleBox = __a11yBox(title);
      return {{
        height: box.height, vh: innerHeight, width: box.width, innerW: innerWidth,
        reportOverflow: node.scrollWidth - node.clientWidth,
        cardOverflow: card.scrollWidth - card.clientWidth,
        titleVisible: __a11yVisible(title) && titleBox.top >= box.top - 1,
        actions: actions.length,
        reachable: reachable.every(Boolean),
      }};
    }})()
    """)
    check(
        "the medicine report fits and its actions stay reachable after the viewport shortens",
        report["height"] <= report["vh"] + 1 and report["width"] <= report["innerW"] + 1
        and report["reportOverflow"] <= 1 and report["cardOverflow"] <= 1
        and report["titleVisible"] and report["actions"] >= 4 and report["reachable"],
        str(report),
    )

    dialog = await cdp.evaluate(f"""
    (async () => {{
      {HELPERS}
      document.querySelector('[data-report-close]').click();
      await __a11yWait(80);
      document.querySelector('[data-action="rename-farm"]').click();
      let node = null;
      for (let i = 0; i < 150; i += 1) {{
        node = document.querySelector('dialog.aurorabox[data-fe-modal="farm-dialog"]');
        if (node && node.open && node.querySelector('.fe-dialog-card')) break;
        await __a11yWait(30);
      }}
      await __a11yWait(420);
      const panel = node.querySelector('.ab-panel') || node.querySelector('.fe-dialog-card');
      const card = node.querySelector('.fe-dialog-card');
      const panelBox = __a11yBox(panel);
      const buttons = [...node.querySelectorAll('.fe-dialog-card button')].filter(__a11yVisible);
      const reachable = [];
      for (const button of buttons) {{
        button.scrollIntoView({{ block: 'nearest', inline: 'nearest' }});
        await __a11yWait(25);
        reachable.push(__a11yVisible(button) && __a11yInside(__a11yBox(button), __a11yBox(panel)));
      }}
      return {{
        open: node.open,
        top: panelBox.top, bottom: panelBox.bottom, left: panelBox.left, right: panelBox.right,
        vh: innerHeight, vw: innerWidth,
        panelOverflow: panel.scrollWidth - panel.clientWidth,
        cardOverflow: card.scrollWidth - card.clientWidth,
        buttons: buttons.length,
        reachable: reachable.every(Boolean),
      }};
    }})()
    """)
    check(
        "the farm dialog fits and its buttons stay reachable after the viewport shortens",
        dialog["open"] and dialog["top"] >= -1 and dialog["bottom"] <= dialog["vh"] + 1
        and dialog["left"] >= -1 and dialog["right"] <= dialog["vw"] + 1
        and dialog["panelOverflow"] <= 1 and dialog["cardOverflow"] <= 1
        and dialog["buttons"] >= 2 and dialog["reachable"],
        str(dialog),
    )


async def test_reduced_motion(cdp, port):
    await set_viewport(cdp, 390, 844)
    await load_page(cdp, port)
    await cdp.call("Emulation.setEmulatedMedia", {
        "features": [{"name": "prefers-reduced-motion", "value": "reduce"}],
    })
    await asyncio.sleep(0.15)
    motion = await cdp.evaluate(f"""
    (async () => {{
      {HELPERS}
      const app = document.querySelector('.fe-app');
      const button = app.querySelector('.fe-btn');
      const card = document.querySelector('.fe-dialog-card');
      const panel = document.querySelector('dialog.aurorabox .ab-panel');
      const spinner = document.querySelector('.fe-spinner');
      const sample = (node) => {{
        if (!node) return {{}};
        const s = getComputedStyle(node);
        return {{ transition: s.transitionProperty, duration: s.transitionDuration, animation: s.animationName }};
      }};
      return {{
        matches: matchMedia('(prefers-reduced-motion: reduce)').matches,
        app: {{ scroll: getComputedStyle(app).scrollBehavior, ...sample(app) }},
        button: sample(button),
        card: sample(card),
        panel: sample(panel),
        spinner: sample(spinner),
      }};
    }})()
    """)
    off = lambda item: not item or (
        set(part.strip() for part in str(item.get("duration", "")).split(",")) <= {"0s"}
        and item.get("animation") == "none"
    )
    check(
        "reduced motion turns off animations, transitions and smooth scrolling",
        motion["matches"] and motion["app"]["scroll"] == "auto"
        and off(motion["app"]) and off(motion["button"]) and off(motion["card"])
        and off(motion["panel"]) and off(motion["spinner"]),
        str(motion),
    )
    await cdp.call("Emulation.setEmulatedMedia", {"features": []})


async def test_orientation(cdp, port):
    await set_viewport(cdp, 390, 844)
    await load_page(cdp, port)
    panel_open = await cdp.evaluate(f"""
    (async () => {{
      {HELPERS}
      document.querySelector('[data-action="toggle-layers"]').click();
      for (let i = 0; i < 120; i += 1) {{
        const panel = document.querySelector('[data-el="layers-panel"]');
        if (panel && !panel.hidden) return true;
        await __a11yWait(30);
      }}
      return false;
    }})()
    """)
    await set_viewport(cdp, 844, 390)
    await asyncio.sleep(0.45)
    panel_after = await cdp.evaluate(f"""
    (async () => {{
      {HELPERS}
      const panel = document.querySelector('[data-el="layers-panel"]');
      const box = __a11yBox(panel);
      const options = [...panel.querySelectorAll('button, input, select')].filter(__a11yVisible);
      const last = options[options.length - 1];
      if (last) {{
        last.scrollIntoView({{ block: 'nearest', inline: 'nearest' }});
        await __a11yWait(40);
      }}
      const lastBox = last ? __a11yBox(last) : null;
      return {{
        hidden: panel.hidden,
        left: box.left, right: box.right, top: box.top, bottom: box.bottom,
        vw: innerWidth, vh: innerHeight,
        overflow: panel.scrollWidth - panel.clientWidth,
        lastVisible: Boolean(last) && __a11yVisible(last) && !last.disabled
          && (panel.scrollHeight <= panel.clientHeight + 1 || panel.scrollTop > 0),
        lastInPanel: Boolean(lastBox) && __a11yInside(lastBox, __a11yBox(panel)),
      }};
    }})()
    """)
    check(
        "the open Layers panel stays usable after rotating to landscape",
        panel_open and not panel_after["hidden"] and panel_after["left"] >= -1
        and panel_after["right"] <= panel_after["vw"] + 1
        and panel_after["overflow"] <= 1 and panel_after["lastVisible"] and panel_after["lastInPanel"],
        str(panel_after),
    )

    await set_viewport(cdp, 390, 844)
    await load_page(cdp, port)
    report_open = await cdp.evaluate(f"""
    (async () => {{
      {HELPERS}
      document.querySelector('[data-action="toggle-layers"]').click();
      let button = null;
      for (let i = 0; i < 100 && !(button = document.querySelector('[data-action="medicine-report"]')); i += 1) await __a11yWait(30);
      button.click();
      for (let i = 0; i < 150; i += 1) {{
        const node = document.querySelector('[data-el="report"]');
        if (node && !node.hidden && node.querySelector('[data-medicine-medicine]') && node.querySelector('.fe-medicine-group')) return true;
        await __a11yWait(30);
      }}
      return false;
    }})()
    """)
    await set_viewport(cdp, 844, 390)
    await asyncio.sleep(0.45)
    report_after = await cdp.evaluate(f"""
    (async () => {{
      {HELPERS}
      const node = document.querySelector('[data-el="report"]');
      const box = __a11yBox(node);
      const card = node.querySelector('.fe-report-card');
      const title = node.querySelector('#fe-report-title');
      const actions = [...node.querySelectorAll('.fe-report-actions > *')].filter((item) => item.matches('button, input, select'));
      const reachable = [];
      for (const action of actions) {{
        action.scrollIntoView({{ block: 'nearest', inline: 'nearest' }});
        await __a11yWait(30);
        reachable.push(__a11yVisible(action) && __a11yBox(action).height >= 24 && __a11yInside(__a11yBox(action), __a11yBox(node)));
      }}
      node.scrollTop = 0;
      await __a11yWait(25);
      const titleBox = __a11yBox(title);
      return {{
        hidden: node.hidden,
        width: box.width, height: box.height, vw: innerWidth, vh: innerHeight,
        overflow: node.scrollWidth - node.clientWidth,
        cardOverflow: card.scrollWidth - card.clientWidth,
        titleVisible: __a11yVisible(title) && titleBox.top >= box.top - 1 && titleBox.top < box.top + 190,
        actions: actions.length,
        reachable: reachable.every(Boolean),
      }};
    }})()
    """)
    check(
        "the open medicine report fits after rotating to landscape with reachable actions",
        report_open and not report_after["hidden"] and report_after["width"] <= report_after["vw"] + 1
        and report_after["height"] <= report_after["vh"] + 1 and report_after["overflow"] <= 1
        and report_after["cardOverflow"] <= 1 and report_after["titleVisible"]
        and report_after["actions"] >= 4 and report_after["reachable"],
        str(report_after),
    )

    await set_viewport(cdp, 390, 844)
    await load_page(cdp, port)
    dialog_open = await cdp.evaluate(f"""
    (async () => {{
      {HELPERS}
      document.querySelector('.fe-left-toggle').click();
      for (let i = 0; i < 100; i += 1) {{
        if (document.querySelector('.fe-app')?.classList.contains('show-left')) break;
        await __a11yWait(30);
      }}
      const rename = document.querySelector('[data-action="rename-farm"]');
      rename.click();
      for (let i = 0; i < 150; i += 1) {{
        const node = document.querySelector('dialog.aurorabox[data-fe-modal="farm-dialog"]');
        if (node && node.open && node.querySelector('.fe-dialog-card')) return true;
        await __a11yWait(30);
      }}
      return false;
    }})()
    """)
    await set_viewport(cdp, 844, 390)
    await asyncio.sleep(0.55)
    dialog_after = await cdp.evaluate(f"""
    (async () => {{
      {HELPERS}
      const node = document.querySelector('dialog.aurorabox[data-fe-modal="farm-dialog"]');
      if (!node || !node.open) return {{ open: false }};
      const panel = node.querySelector('.ab-panel') || node.querySelector('.fe-dialog-card');
      const card = node.querySelector('.fe-dialog-card');
      const panelBox = __a11yBox(panel);
      const buttons = [...node.querySelectorAll('.fe-dialog-card button')].filter(__a11yVisible);
      const reachable = [];
      for (const button of buttons) {{
        button.scrollIntoView({{ block: 'nearest', inline: 'nearest' }});
        await __a11yWait(30);
        reachable.push(__a11yVisible(button) && __a11yInside(__a11yBox(button), __a11yBox(panel)));
      }}
      return {{
        open: node.open,
        left: panelBox.left, right: panelBox.right, top: panelBox.top, bottom: panelBox.bottom,
        vw: innerWidth, vh: innerHeight,
        panelOverflow: panel.scrollWidth - panel.clientWidth,
        cardOverflow: card.scrollWidth - card.clientWidth,
        buttons: buttons.length,
        reachable: reachable.every(Boolean),
      }};
    }})()
    """)
    check(
        "the open farm dialog fits after rotating to landscape with reachable buttons",
        dialog_open and dialog_after.get("open") and dialog_after.get("top", -99) >= -1
        and dialog_after.get("bottom", 9999) <= dialog_after.get("vh", 0) + 1
        and dialog_after.get("left", -99) >= -1 and dialog_after.get("right", 9999) <= dialog_after.get("vw", 0) + 1
        and dialog_after.get("panelOverflow", 99) <= 1 and dialog_after.get("cardOverflow", 99) <= 1
        and dialog_after.get("buttons", 0) >= 2 and dialog_after.get("reachable"),
        str(dialog_after),
    )


async def run(root):
    server = http.server.ThreadingHTTPServer(
        ("127.0.0.1", 0), functools.partial(QuietHandler, directory=str(root)),
    )
    port = server.server_address[1]
    threading.Thread(target=server.serve_forever, daemon=True).start()
    debug_port = free_port()
    profile_dir = tempfile.mkdtemp(prefix="aurora-a11y-")
    chrome = subprocess.Popen(
        [
            os.environ.get("CHROME") or shutil.which("google-chrome") or shutil.which("chromium") or "google-chrome",
            "--headless=new", "--no-sandbox", "--disable-gpu", "--hide-scrollbars",
            "--no-first-run", "--disable-background-networking",
            f"--remote-debugging-port={debug_port}",
            f"--user-data-dir={profile_dir}",
            "--window-size=390,844",
            "about:blank",
        ],
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
    )
    try:
        deadline = time.time() + 15
        ws_url = None
        while time.time() < deadline:
            try:
                targets = http_json(f"http://127.0.0.1:{debug_port}/json")
                page_target = next((item for item in targets if item.get("type") == "page"), None)
                if page_target:
                    ws_url = page_target["webSocketDebuggerUrl"]
                    break
            except Exception:
                pass
            await asyncio.sleep(0.15)
        if not ws_url:
            print("FAIL a11y browser did not start")
            return 1
        async with CDP(ws_url) as cdp:
            await cdp.call("Page.enable")
            await cdp.call("Runtime.enable")
            for label, func in (
                ("keyboard overlap", test_keyboard_overlap),
                ("reduced motion", test_reduced_motion),
                ("orientation", test_orientation),
            ):
                try:
                    await func(cdp, port)
                except Exception as error:
                    check(f"{label} test ran to completion", False, str(error))
            errors = await cdp.evaluate("window.__a11y?.errors || []")
            check("no page errors", not errors, " | ".join(errors[:2]))
    finally:
        chrome.terminate()
        try:
            chrome.wait(timeout=5)
        except subprocess.TimeoutExpired:
            chrome.kill()
        server.shutdown()
        shutil.rmtree(profile_dir, ignore_errors=True)

    failed = sum(1 for line in LOG if line.startswith("FAIL"))
    title = f"A11Y {len(LOG) - failed}/{len(LOG)} {'PASS' if not failed else 'FAIL'}"
    print(title)
    for line in LOG:
        print(line)
    return 0 if not failed else 1


if __name__ == "__main__":
    root = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[2]
    sys.exit(asyncio.run(run(root)))
