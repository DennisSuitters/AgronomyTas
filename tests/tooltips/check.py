#!/usr/bin/env python3
"""Check tooltips in Chrome with real mouse hover, real keyboard focus and screenshots."""
import asyncio
import base64
import functools
import http.server
import io
import json
import math
import sys
import threading
from pathlib import Path

from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from axe_common import open_chrome


class QuietHandler(http.server.SimpleHTTPRequestHandler):
    def log_message(self, *args):
        pass


LOG = []


def check(name, ok, detail=""):
    LOG.append(("PASS " if ok else "FAIL ") + name + ("" if ok or not detail else " :: " + detail))


TIP_STATE = r"""
(() => {
  const el = document.querySelector(__SELECTOR__);
  if (!el) return { missing: true };
  const r = el.getBoundingClientRect();
  const s = getComputedStyle(el, '::after');
  const es = getComputedStyle(el);
  const n = (value) => parseFloat(value) || 0;
  const vw = document.documentElement.clientWidth || window.innerWidth;
  const vh = document.documentElement.clientHeight || window.innerHeight;
  const w = n(s.width);
  const h = n(s.height);
  const matrix = s.transform && s.transform !== 'none'
    ? new DOMMatrixReadOnly(s.transform)
    : { m41: 0, m42: 0 };
  let top = s.top !== 'auto' ? n(s.top) + n(s.marginTop) : vh - n(s.bottom) - n(s.marginBottom) - h;
  let left = s.left !== 'auto' ? n(s.left) + n(s.marginLeft) : vw - n(s.right) - n(s.marginRight) - w;
  top += matrix.m42 || 0;
  left += matrix.m41 || 0;
  return {
    missing: false,
    label: el.getAttribute('aria-label'),
    description: el.getAttribute('aria-description'),
    keyshortcuts: el.getAttribute('aria-keyshortcuts'),
    side: el.dataset.tooltip,
    rect: { left: r.left, top: r.top, right: r.right, bottom: r.bottom, width: r.width, height: r.height },
    hovered: el.matches(':hover'),
    tipOpen: el.classList.contains('is-tip-open'),
    pending: el.classList.contains('is-tip-pending'),
    dismissed: el.classList.contains('is-tip-dismissed'),
    outlineStyle: es.outlineStyle,
    outlineWidth: es.outlineWidth,
    focused: document.activeElement === el,
    focusVisible: el.matches(':focus-visible'),
    visibility: s.visibility,
    opacity: s.opacity,
    content: s.content,
    background: s.backgroundColor,
    color: s.color,
    position: s.position,
    zIndex: Number(s.zIndex),
    positionAnchor: s.positionAnchor,
    anchorName: es.anchorName,
    pointerEvents: s.pointerEvents,
    width: w,
    height: h,
    box: [left, top, left + w, top + h],
    vw,
    vh,
  };
})()
"""


async def tip_state(cdp, selector):
    return await cdp.evaluate(TIP_STATE.replace("__SELECTOR__", json.dumps(selector)))


async def wait_tip(cdp, selector, timeout=3.0):
    deadline = asyncio.get_event_loop().time() + timeout
    last = None
    while asyncio.get_event_loop().time() < deadline:
        last = await tip_state(cdp, selector)
        if not last.get("missing") and last.get("visibility") == "visible" and last.get("opacity") == "1":
            return last
        await asyncio.sleep(0.05)
    return last


async def move_mouse(cdp, x, y):
    await cdp.call("Input.dispatchMouseEvent", {"type": "mouseMoved", "x": x, "y": y, "buttons": 0})
    await asyncio.sleep(0.2)


async def center_of(cdp, selector):
    return await cdp.evaluate(f"""(() => {{
      const el = document.querySelector({json.dumps(selector)});
      if (!el) return null;
      const r = el.getBoundingClientRect();
      return {{ x: r.left + r.width / 2, y: r.top + r.height / 2 }};
    }})()""")


async def press_tab(cdp, shift=False):
    modifiers = 8 if shift else 0
    for kind in ("rawKeyDown", "keyUp"):
        await cdp.call("Input.dispatchKeyEvent", {
            "type": kind,
            "key": "Tab",
            "code": "Tab",
            "windowsVirtualKeyCode": 9,
            "nativeVirtualKeyCode": 9,
            "modifiers": modifiers,
        })
    await asyncio.sleep(0.02)


async def press_escape(cdp):
    for kind in ("rawKeyDown", "keyUp"):
        await cdp.call("Input.dispatchKeyEvent", {
            "type": kind,
            "key": "Escape",
            "code": "Escape",
            "windowsVirtualKeyCode": 27,
            "nativeVirtualKeyCode": 27,
        })
    await asyncio.sleep(0.2)


async def touch(cdp, kind, x=0, y=0, ident=1):
    points = [] if kind == "touchEnd" else [
        {"x": x, "y": y, "id": ident, "radiusX": 2, "radiusY": 2, "force": 1},
    ]
    await cdp.call("Input.dispatchTouchEvent", {"type": kind, "touchPoints": points})


async def tab_until(cdp, selector, limit=180):
    """Press Tab until the selector has real keyboard focus."""
    for count in range(1, limit + 1):
        await press_tab(cdp)
        hit = await cdp.evaluate(
            f"Boolean(document.activeElement && document.activeElement.matches({json.dumps(selector)}))"
        )
        if hit:
            return count
    return 0


async def screenshot(cdp):
    result = await cdp.call("Page.captureScreenshot", {"format": "png"})
    return Image.open(io.BytesIO(base64.b64decode(result["data"]))).convert("RGB")


def pixel_check(image, state):
    """Check the drawn tooltip: black background, white text, and no clipped corners."""
    box = state["box"]
    x0 = max(0, math.floor(box[0]))
    y0 = max(0, math.floor(box[1]))
    x1 = min(image.width, math.ceil(box[2]))
    y1 = min(image.height, math.ceil(box[3]))
    if x1 - x0 < 4 or y1 - y0 < 4:
        return False, "empty tooltip area"
    region = image.crop((x0, y0, x1, y1))
    data = list(region.getdata())
    area = len(data)
    dark = sum(1 for px in data if max(px) < 45)
    bright = sum(1 for px in data if min(px) >= 200)
    # Sample the bottom padding at the left, middle and right of the tooltip.
    # A cut-off tooltip or one under another panel shows other colours here.
    sample_y = min(image.height - 1, max(0, int(box[3]) - 3))
    sample_xs = [int(box[0]) + 12, int((box[0] + box[2]) / 2), int(box[2]) - 12]
    samples = [image.getpixel((min(image.width - 1, max(0, x)), sample_y)) for x in sample_xs]
    ok = dark >= area * 0.35 and bright >= 5 and all(max(px) < 70 for px in samples)
    detail = (f"box {x0}..{x1},{y0}..{y1} image {image.width}x{image.height} "
              f"dark {dark}/{area} bright {bright} bottom {samples}")
    return ok, detail


def side_ok(state):
    """The tooltip sits 8 px from the chosen side of its control and overlaps it."""
    r = state["rect"]
    box = state["box"]
    side = state["side"]
    near = lambda a, b: abs(a - b) <= 2.5
    if side == "bottom":
        return near(box[1], r["bottom"] + 8) and box[0] <= r["right"] + 1 and box[2] >= r["left"] - 1
    if side == "top":
        return near(box[3], r["top"] - 8) and box[0] <= r["right"] + 1 and box[2] >= r["left"] - 1
    if side == "left":
        return near(box[2], r["left"] - 8) and box[1] <= r["bottom"] + 1 and box[3] >= r["top"] - 1
    if side == "right":
        return near(box[0], r["right"] + 8) and box[1] <= r["bottom"] + 1 and box[3] >= r["top"] - 1
    return False


def inside_viewport(state):
    box = state["box"]
    return (box[0] >= 7.5 and box[1] >= 7.5
            and box[2] <= state["vw"] - 7.5 and box[3] <= state["vh"] - 7.5)


def visible_style_ok(state, expected_label):
    expected_content = expected_label
    if state.get("description"):
        expected_content = f"{expected_label} \u2014 {state['description']}"
        if state.get("keyshortcuts"):
            expected_content += f" ({state['keyshortcuts']})"
    return (
        state.get("visibility") == "visible"
        and state.get("opacity") == "1"
        and state.get("content") == json.dumps(expected_content, ensure_ascii=False)
        and state.get("background") == "rgb(0, 0, 0)"
        and state.get("color") == "rgb(255, 255, 255)"
        and state.get("position") == "fixed"
        and state.get("zIndex") >= 1000
        and state.get("positionAnchor") == "auto"
        and state.get("anchorName") == "none"
        and state.get("pointerEvents") == "none"
    )


def detail(state):
    if state.get("missing"):
        return "missing"
    return (f"{state.get('label')} side {state.get('side')} dismissed {state.get('dismissed')} description {state.get('description')!r} content {state.get('content')!r} "
            f"rect {tuple(round(state['rect'][k]) for k in ('left', 'top', 'right', 'bottom'))} "
            f"box {[round(v) for v in state.get('box', [])]} vp {state.get('vw')}x{state.get('vh')} "
            f"{state.get('background')}/{state.get('color')} {state.get('position')} z {state.get('zIndex')} "
            f"anchor {state.get('positionAnchor')}/{state.get('anchorName')} pe {state.get('pointerEvents')}")


async def check_zone(cdp, name, selector, mode):
    """Hover or keyboard-focus one control and check its tooltip with a screenshot."""
    if mode == "hover":
        center = await center_of(cdp, selector)
        if not center:
            check(name, False, f"control {selector} missing")
            return
        await move_mouse(cdp, center["x"], center["y"])
    else:
        tabs = await tab_until(cdp, selector)
        if not tabs:
            check(name, False, f"Tab did not reach {selector}")
            return
        await asyncio.sleep(0.1)
    state = await wait_tip(cdp, selector)
    if state.get("missing"):
        check(name, False, f"control {selector} missing")
        return
    image = await screenshot(cdp)
    pixels_ok, pixels_detail = pixel_check(image, state) if state.get("visibility") == "visible" else (False, "not visible")
    state_ok = state.get("hovered") if mode == "hover" else (state.get("focused") and state.get("focusVisible"))
    ok = (state_ok and visible_style_ok(state, state.get("label") or "")
          and side_ok(state) and inside_viewport(state) and pixels_ok)
    check(name, ok, f"state {state_ok} style {visible_style_ok(state, state.get('label') or '')} side {side_ok(state)} view {inside_viewport(state)} pixels {pixels_ok} | {detail(state)} | {pixels_detail}")


async def run(root):
    server = http.server.ThreadingHTTPServer(
        ("127.0.0.1", 0), functools.partial(QuietHandler, directory=str(root)),
    )
    port = server.server_address[1]
    threading.Thread(target=server.serve_forever, daemon=True).start()
    try:
        async with open_chrome("farm-tooltips-", width=1440, height=1000) as cdp:
            await cdp.call("Page.enable")
            await cdp.call("Emulation.setDeviceMetricsOverride", {
                "width": 1440, "height": 1000, "deviceScaleFactor": 1, "mobile": False,
            })
            await cdp.call("Page.navigate", {"url": f"http://127.0.0.1:{port}/tests/tooltips.html"})
            await cdp.wait_for("window.__tooltipsPage && window.__tooltipsPage.ready === true", "page ready", 20)
            errors = await cdp.evaluate("window.__tooltipsPage.errors || []")
            check("tooltip test page loads without errors", not errors, " | ".join(errors[:2]))

            before = await tip_state(cdp, ".fe-sidebar.fe-left [data-action='rename-farm']")
            check("tooltips stay hidden before hover or focus",
                  not before.get("missing") and before["visibility"] == "hidden" and before["content"] == "none"
                  and before["opacity"] == "0" and before["pointerEvents"] == "none",
                  f"visibility {before.get('visibility')} content {before.get('content')}")

            # Left panel: hover and keyboard focus. The rename button is near the left edge,
            # so its long label needs clamping inside the window.
            await check_zone(cdp, "left panel hover tooltip is black, unclipped, above the panel and beside its control",
                             ".fe-sidebar.fe-left [data-action='rename-farm']", "hover")
            await move_mouse(cdp, 720, 300)
            state_left_hover = await tip_state(cdp, ".fe-sidebar.fe-left [data-action='rename-farm']")
            check("leaving a hovered left panel control hides its tooltip",
                  not state_left_hover.get("hovered") and state_left_hover.get("visibility") == "hidden",
                  detail(state_left_hover))
            await cdp.evaluate("document.activeElement && document.activeElement.blur && document.activeElement.blur()")
            await check_zone(cdp, "left panel keyboard-focus tooltip is black, unclipped, above the panel and beside its control",
                             ".fe-sidebar.fe-left [data-action='archive-farm']", "focus")

            # Map toolbar: the first button is near the map's left edge. Its tooltip crosses
            # the map pane edge and must show above the map edge and the left panel.
            await move_mouse(cdp, 720, 300)
            map_left = await cdp.evaluate("document.querySelector('.fe-map-pane').getBoundingClientRect().left")
            tip_selector = ".fe-map-toolbar [data-action='toggle-map-only']"
            center = await center_of(cdp, tip_selector)
            await move_mouse(cdp, center["x"], center["y"])
            tip = await wait_tip(cdp, tip_selector)
            image = await screenshot(cdp)
            pixels_ok, pixels_detail = pixel_check(image, tip)
            crosses = tip["box"][0] < map_left - 4
            check("map toolbar hover tooltip shows above the map edge and left panel",
                  tip.get("hovered") and visible_style_ok(tip, tip.get("label") or "") and side_ok(tip)
                  and inside_viewport(tip) and pixels_ok and crosses,
                  f"map left {round(map_left)}, crosses {crosses} | {detail(tip)} | {pixels_detail}")
            await move_mouse(cdp, 720, 300)
            await check_zone(cdp, "map toolbar keyboard-focus tooltip is black, unclipped, above the toolbar and beside its control",
                             ".fe-map-toolbar [data-action='reset-panel-layout']", "focus")

            # Handles on the map edge.
            await move_mouse(cdp, 720, 300)
            for handle, label in [(".fe-panel-handle-left", "left map handle"),
                                  (".fe-panel-handle-right", "right map handle")]:
                await check_zone(cdp, f"{label} hover tooltip is black, unclipped, beside the handle, and shows above the map",
                                 handle, "hover")
                await move_mouse(cdp, 720, 300)

            # Select the paddock with a real mouse click so the right panel shows its inspector.
            row = await center_of(cdp, ".fe-feature-main-btn")
            await move_mouse(cdp, row["x"], row["y"])
            await cdp.call("Input.dispatchMouseEvent", {"type": "mousePressed", "x": row["x"], "y": row["y"], "button": "left", "clickCount": 1})
            await cdp.call("Input.dispatchMouseEvent", {"type": "mouseReleased", "x": row["x"], "y": row["y"], "button": "left", "clickCount": 1})
            await cdp.wait_for("document.querySelectorAll('.fe-sidebar.fe-right [data-tooltip]').length >= 4", "right inspector", 10)
            await asyncio.sleep(0.4)
            tips = await cdp.evaluate(r"""(() => {
              const all = [...document.querySelectorAll('[data-tooltip]')];
              const bad = all.filter((node) => !['top', 'bottom', 'left', 'right'].includes(node.dataset.tooltip)
                || !(node.getAttribute('aria-label') || '').trim());
              return { count: all.length, bad: bad.map((node) => node.dataset.action || node.className || node.tagName) };
            })()""")
            check("every tooltip element has a side in data-tooltip and text in aria-label",
                  tips["count"] >= 10 and not tips["bad"],
                  f"{tips['count']} tooltips, bad {tips['bad']}")

            # Right panel: hover and keyboard focus. The buttons are near the right edge,
            # so their tooltips need clamping inside the window.
            await move_mouse(cdp, 720, 300)
            await cdp.evaluate("document.querySelector(\".fe-sidebar.fe-right [data-open-task-sheet='1']\")?.scrollIntoView({ block: 'center' })")
            await asyncio.sleep(0.2)
            await check_zone(cdp, "right panel hover tooltip is black, unclipped, above the panel and beside its control",
                             ".fe-sidebar.fe-right [data-open-task-sheet='1']", "hover")
            await move_mouse(cdp, 720, 300)
            await check_zone(cdp, "right panel keyboard-focus tooltip is black, unclipped, above the panel and beside its control",
                             ".fe-sidebar.fe-right [data-copy-feature='1']", "focus")

            # A focused right panel tooltip and a hovered left panel tooltip at the same time
            # must each stay at their own control.
            focus_before = await tip_state(cdp, ".fe-sidebar.fe-right [data-copy-feature='1']")
            center = await center_of(cdp, ".fe-sidebar.fe-left [data-action='rename-farm']")
            await move_mouse(cdp, center["x"], center["y"])
            hover_after = await wait_tip(cdp, ".fe-sidebar.fe-left [data-action='rename-farm']")
            focus_after = await tip_state(cdp, ".fe-sidebar.fe-right [data-copy-feature='1']")
            image = await screenshot(cdp)
            hover_pixels, _ = pixel_check(image, hover_after)
            focus_pixels, _ = pixel_check(image, focus_after)
            check("a focused right panel tooltip and a hovered left panel tooltip each stay at their own control",
                  focus_before.get("focused") and focus_before.get("focusVisible")
                  and focus_after.get("focusVisible") and visible_style_ok(hover_after, hover_after.get("label") or "")
                  and visible_style_ok(focus_after, focus_after.get("label") or "")
                  and hover_after.get("hovered") and side_ok(hover_after) and side_ok(focus_after)
                  and inside_viewport(hover_after) and inside_viewport(focus_after)
                  and hover_pixels and focus_pixels
                  and abs(hover_after["box"][0] - focus_after["box"][0]) > 8,
                  f"hover {detail(hover_after)} | focus {detail(focus_after)}")

            await move_mouse(cdp, 720, 300)
            hover_off = await tip_state(cdp, ".fe-sidebar.fe-left [data-action='rename-farm']")
            focus_still = await tip_state(cdp, ".fe-sidebar.fe-right [data-copy-feature='1']")
            check("leaving the hovered control hides only its tooltip",
                  not hover_off.get("hovered") and hover_off.get("visibility") == "hidden"
                  and focus_still.get("focused") and focus_still.get("visibility") == "visible"
                  and inside_viewport(focus_still),
                  f"hover off {hover_off.get('visibility')} | focus {detail(focus_still)}")

            # Escape dismisses a focused tooltip; moving tab focus away and back shows it again.
            focus_selector = ".fe-sidebar.fe-left [data-action='rename-farm']"
            await tab_until(cdp, focus_selector)
            await asyncio.sleep(0.1)
            await press_escape(cdp)
            escaped_focus = await tip_state(cdp, focus_selector)
            await press_tab(cdp)
            await press_tab(cdp, shift=True)
            refocused = await wait_tip(cdp, focus_selector, 1.0)
            check("Escape closes the focused tooltip, and tabbing away and back shows it again",
                  escaped_focus.get("focused") and escaped_focus.get("dismissed")
                  and escaped_focus.get("visibility") == "hidden"
                  and refocused.get("focused") and refocused.get("focusVisible")
                  and not refocused.get("dismissed") and refocused.get("visibility") == "visible",
                  f"escaped {detail(escaped_focus)} | back {detail(refocused)}")
            await cdp.evaluate("document.activeElement?.blur()")

            # Escape also dismisses a hovered tooltip until the pointer leaves and returns.
            hover_escape_selector = ".fe-sidebar.fe-left [data-action='rename-farm']"
            center = await center_of(cdp, hover_escape_selector)
            await move_mouse(cdp, center["x"], center["y"])
            await wait_tip(cdp, hover_escape_selector)
            await press_escape(cdp)
            escaped_hover = await tip_state(cdp, hover_escape_selector)
            await move_mouse(cdp, 720, 300)
            await move_mouse(cdp, center["x"], center["y"])
            rehover = await wait_tip(cdp, hover_escape_selector)
            check("Escape closes the hovered tooltip, and moving the pointer away and back shows it again",
                  escaped_hover.get("hovered") and escaped_hover.get("visibility") == "hidden"
                  and rehover.get("hovered") and not rehover.get("dismissed")
                  and rehover.get("visibility") == "visible",
                  f"escaped {detail(escaped_hover)} | back {detail(rehover)}")
            await move_mouse(cdp, 720, 300)

            # Any tooltip control adds an aria-description after its label.
            desc_selector = ".fe-map-toolbar [data-action='toggle-map-only']"
            await cdp.evaluate("document.querySelector('.fe-map-toolbar [data-action=\"toggle-map-only\"]').setAttribute('aria-description', 'Shows only the map')")
            center = await center_of(cdp, desc_selector)
            await move_mouse(cdp, center["x"], center["y"])
            desc_tip = await wait_tip(cdp, desc_selector)
            check("a tooltip on any control shows its aria-description after the label",
                  desc_tip.get("hovered") and visible_style_ok(desc_tip, desc_tip.get("label") or "")
                  and side_ok(desc_tip) and inside_viewport(desc_tip),
                  detail(desc_tip))
            await cdp.evaluate("document.querySelector('.fe-map-toolbar [data-action=\"toggle-map-only\"]').removeAttribute('aria-description')")
            await move_mouse(cdp, 720, 300)

            # Tooltips in each theme: default (light), dark and high contrast.
            theme_selector = ".fe-sidebar.fe-left [data-action='rename-farm']"
            for theme, theme_name in [("light", "default"), ("dark", "dark"), ("hc", "high contrast")]:
                await cdp.evaluate(f"document.body.dataset.theme = {json.dumps(theme)}")
                await move_mouse(cdp, 720, 300)
                center = await center_of(cdp, theme_selector)
                await move_mouse(cdp, center["x"], center["y"])
                theme_tip = await wait_tip(cdp, theme_selector)
                theme_image = await screenshot(cdp)
                theme_pixels, theme_pixels_detail = pixel_check(theme_image, theme_tip)
                check(f"the {theme_name} theme shows the tooltip in black with white text and no clipping",
                      theme_tip.get("hovered") and visible_style_ok(theme_tip, theme_tip.get("label") or "")
                      and side_ok(theme_tip) and inside_viewport(theme_tip) and theme_pixels,
                      f"theme {theme} | {detail(theme_tip)} | {theme_pixels_detail}")
                await move_mouse(cdp, 720, 300)
            await cdp.evaluate("document.body.dataset.theme = 'light'")

            # Forced colours mode gives the tooltip a visible border.
            try:
                await cdp.call("Emulation.setEmulatedMedia", {
                    "features": [{"name": "forced-colors", "value": "active"}],
                })
                center = await center_of(cdp, theme_selector)
                await move_mouse(cdp, center["x"], center["y"])
                forced_tip = await wait_tip(cdp, theme_selector)
                forced_border = await cdp.evaluate("""(() => {
                  const s = getComputedStyle(document.querySelector('.fe-sidebar.fe-left [data-action="rename-farm"]'), '::after');
                  return { width: s.borderTopWidth, style: s.borderTopStyle, visible: s.visibility };
                })()""")
                check("forced colours mode keeps a visible tooltip border",
                      forced_tip.get("hovered") and forced_border.get("visible") == "visible"
                      and forced_border.get("width") == "1px" and forced_border.get("style") == "solid",
                      f"border {forced_border}")
            finally:
                await cdp.call("Emulation.setEmulatedMedia", {"features": []})
                await move_mouse(cdp, 720, 300)

            # Real touch input through Chrome DevTools Protocol (not synthetic pointer events).
            await cdp.call("Emulation.setTouchEmulationEnabled", {"enabled": True, "maxTouchPoints": 1})
            try:
                await cdp.call("Emulation.setEmulatedMedia", {"features": []})
                await move_mouse(cdp, 720, 300)

                # Touch drag on the left panel handle captures the pointer and resizes the panel.
                drag_selector = ".fe-panel-handle-left"
                await cdp.evaluate("""(() => {
                  const handle = document.querySelector('.fe-panel-handle-left');
                  window.__touchDrag = { down: null };
                  handle.addEventListener('pointerdown', (event) => {
                    if (event.pointerType === 'touch') window.__touchDrag.down = { id: event.pointerId, x: event.clientX, y: event.clientY };
                  });
                })()""")
                width_before = await cdp.evaluate("Math.round(document.querySelector('#fe-left-panel').getBoundingClientRect().width)")
                center = await center_of(cdp, drag_selector)
                await cdp.call("Input.dispatchTouchEvent", {
                    "type": "touchStart",
                    "touchPoints": [{"x": center["x"], "y": center["y"], "id": 1, "radiusX": 2, "radiusY": 2, "force": 1}],
                })
                await asyncio.sleep(0.12)
                down = await cdp.evaluate("window.__touchDrag.down")
                captured_start = await cdp.evaluate("""(() => {
                  const handle = document.querySelector('.fe-panel-handle-left');
                  const id = window.__touchDrag.down && window.__touchDrag.down.id;
                  return { id, captured: id !== undefined && handle.hasPointerCapture(id) };
                })()""")
                await cdp.call("Input.dispatchTouchEvent", {
                    "type": "touchMove",
                    "touchPoints": [{"x": center["x"] + 60, "y": center["y"], "id": 1, "radiusX": 2, "radiusY": 2, "force": 1}],
                })
                await asyncio.sleep(0.15)
                mid = await cdp.evaluate("""(() => {
                  const handle = document.querySelector('.fe-panel-handle-left');
                  const id = window.__touchDrag.down && window.__touchDrag.down.id;
                  return {
                    width: Math.round(document.querySelector('#fe-left-panel').getBoundingClientRect().width),
                    captured: id !== undefined && handle.hasPointerCapture(id),
                    description: handle.getAttribute('aria-description'),
                  };
                })()""")
                await cdp.call("Input.dispatchTouchEvent", {"type": "touchEnd", "touchPoints": []})
                await asyncio.sleep(0.25)
                after_drag = await cdp.evaluate("""(() => {
                  const handle = document.querySelector('.fe-panel-handle-left');
                  const id = window.__touchDrag.down && window.__touchDrag.down.id;
                  return {
                    width: Math.round(document.querySelector('#fe-left-panel').getBoundingClientRect().width),
                    captured: id !== undefined && handle.hasPointerCapture(id),
                    saved: localStorage.getItem('check-tooltips-wide-left-width'),
                    description: handle.getAttribute('aria-description'),
                  };
                })()""")
                check("a real touch drag on a panel handle captures the pointer and resizes the panel",
                      bool(down) and down.get("x") == round(center["x"]) and captured_start.get("captured")
                      and width_before + 55 <= mid["width"] <= width_before + 65 and mid["captured"]
                      and mid["description"] == f"{mid['width']} px wide"
                      and after_drag["width"] == mid["width"] and not after_drag["captured"]
                      and after_drag["saved"] == str(after_drag["width"]) and after_drag["description"] == mid["description"],
                      f"before {width_before}, down {down}, captured {captured_start}, mid {mid}, after {after_drag}")
                await cdp.evaluate("document.querySelector('.fe-panel-handle-left').dispatchEvent(new MouseEvent('dblclick', { bubbles: true }))")
                await asyncio.sleep(0.1)

                # Long press with real touch opens the tooltip and blocks the tap action.
                touch_selector = ".fe-map-toolbar [data-action='toggle-map-only']"
                await cdp.evaluate("""(() => {
                  const el = document.querySelector('.fe-map-toolbar [data-action="toggle-map-only"]');
                  window.__touchTipButton = el;
                  window.__touchRawClicks = 0;
                  document.addEventListener('click', (event) => {
                    if (event.target.closest && event.target.closest('[data-tooltip]') === el) window.__touchRawClicks += 1;
                  }, true);
                })()""")
                center = await center_of(cdp, touch_selector)
                await cdp.call("Input.dispatchTouchEvent", {
                    "type": "touchStart",
                    "touchPoints": [{"x": center["x"], "y": center["y"], "id": 2, "radiusX": 2, "radiusY": 2, "force": 1}],
                })
                await asyncio.sleep(0.15)
                touch_pending = await tip_state(cdp, touch_selector)
                check("a touch press shows a pending outline before the long press opens the tooltip",
                      touch_pending.get("pending") and not touch_pending.get("tipOpen")
                      and touch_pending.get("outlineStyle") == "solid" and touch_pending.get("outlineWidth") == "2px",
                      detail(touch_pending))
                await asyncio.sleep(0.7)
                touch_state = await tip_state(cdp, touch_selector)
                touch_image = await screenshot(cdp)
                touch_pixels, touch_pixels_detail = pixel_check(touch_image, touch_state)
                await cdp.call("Input.dispatchTouchEvent", {"type": "touchEnd", "touchPoints": []})
                await asyncio.sleep(0.3)
                touch_end = await cdp.evaluate("""(() => {
                  const el = window.__touchTipButton;
                  const app = document.querySelector('.fe-app');
                  return {
                    open: el.classList.contains('is-tip-open'),
                    rawClicks: window.__touchRawClicks,
                    collapsed: app.classList.contains('is-left-collapsed') || app.classList.contains('is-right-collapsed'),
                  };
                })()""")
                check("a real touch long press shows the tooltip and blocks the tap action",
                      touch_state.get("tipOpen") and not touch_state.get("pending")
                      and touch_state.get("outlineStyle") == "none"
                      and visible_style_ok(touch_state, touch_state.get("label") or "")
                      and side_ok(touch_state) and inside_viewport(touch_state) and touch_pixels
                      and touch_end.get("open") and touch_end.get("rawClicks") == 1
                      and not touch_end.get("collapsed"),
                      f"end {touch_end} | {detail(touch_state)} | {touch_pixels_detail}")
                await cdp.evaluate("document.querySelector('[data-tooltip].is-tip-open')?.classList.remove('is-tip-open')")

                # A quick touch tap toggles the panel and leaves no tooltip from sticky hover.
                drag_selector = ".fe-panel-handle-left"
                center = await center_of(cdp, drag_selector)
                await touch(cdp, "touchStart", center["x"], center["y"], 4)
                await asyncio.sleep(0.05)
                await touch(cdp, "touchEnd")
                await asyncio.sleep(0.45)
                tap_state = await tip_state(cdp, drag_selector)
                collapsed_after_tap = await cdp.evaluate("document.querySelector('.fe-app').classList.contains('is-left-collapsed')")
                check("a quick touch tap on a handle toggles the panel and leaves no tooltip open",
                      collapsed_after_tap and not tap_state.get("tipOpen") and not tap_state.get("pending")
                      and tap_state.get("visibility") == "hidden",
                      f"collapsed {collapsed_after_tap} | {detail(tap_state)}")
                center = await center_of(cdp, drag_selector)
                await touch(cdp, "touchStart", center["x"], center["y"], 5)
                await asyncio.sleep(0.05)
                await touch(cdp, "touchEnd")
                await asyncio.sleep(0.35)

                # Long press the panel handle itself: its tip shows and the panel stays open.
                handle_width = await cdp.evaluate("Math.round(document.querySelector('#fe-left-panel').getBoundingClientRect().width)")
                center = await center_of(cdp, drag_selector)
                await touch(cdp, "touchStart", center["x"], center["y"], 6)
                await asyncio.sleep(0.15)
                handle_pending = await tip_state(cdp, drag_selector)
                await asyncio.sleep(0.7)
                handle_tip = await tip_state(cdp, drag_selector)
                handle_image = await screenshot(cdp)
                handle_pixels, handle_pixels_detail = pixel_check(handle_image, handle_tip)
                await touch(cdp, "touchEnd")
                await asyncio.sleep(0.3)
                handle_after = await cdp.evaluate("""(() => {
                  const handle = document.querySelector('.fe-panel-handle-left');
                  return {
                    width: Math.round(document.querySelector('#fe-left-panel').getBoundingClientRect().width),
                    collapsed: document.querySelector('.fe-app').classList.contains('is-left-collapsed'),
                    open: handle.classList.contains('is-tip-open'),
                  };
                })()""")
                check("a real touch long press on a panel handle shows its name, width and shortcut without dragging or toggling the panel",
                      handle_pending.get("pending") and handle_tip.get("tipOpen") and not handle_tip.get("pending")
                      and visible_style_ok(handle_tip, handle_tip.get("label") or "")
                      and side_ok(handle_tip) and inside_viewport(handle_tip) and handle_pixels
                      and handle_after.get("width") == handle_width and not handle_after.get("collapsed")
                      and handle_after.get("open"),
                      f"after {handle_after} width before {handle_width} | {detail(handle_tip)} | {handle_pixels_detail}")
                await cdp.evaluate("document.querySelector('[data-tooltip].is-tip-open')?.classList.remove('is-tip-open')")
            finally:
                await cdp.call("Emulation.setTouchEmulationEnabled", {"enabled": False})

            errors = await cdp.evaluate("window.__tooltipsPage.errors || []")
            check("no page errors", not errors, " | ".join(errors[:2]))
    finally:
        server.shutdown()

    failed = sum(1 for line in LOG if line.startswith("FAIL"))
    title = f"TOOLTIPS {len(LOG) - failed}/{len(LOG)} {'PASS' if not failed else 'FAIL'}"
    print(title)
    for line in LOG:
        print(line)
    return 0 if not failed else 1


if __name__ == "__main__":
    root = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[2]
    sys.exit(asyncio.run(run(root)))
