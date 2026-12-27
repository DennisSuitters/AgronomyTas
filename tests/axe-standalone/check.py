#!/usr/bin/env python3
"""Run axe-core on the standalone pages in a temporary copy and database."""
import asyncio
import base64
import http.cookiejar
import json
import os
import re
import secrets
import shutil
import subprocess
import sys
import tempfile
import urllib.parse
import urllib.request
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from axe_common import free_port, open_chrome


LOG = []


def check(name, ok, detail=""):
    LOG.append(("PASS " if ok else "FAIL ") + name + ("" if ok or not detail else " :: " + detail))


def format_violations(violations):
    parts = []
    for item in violations:
        node_text = ""
        if item.get("nodes"):
            node = item["nodes"][0]
            node_text = f" [{node.get('target')}: {node.get('summary')}]"
        parts.append(f"{item.get('id')} ({item.get('impact')}) x{len(item.get('nodes') or [])}{node_text}")
    return " | ".join(parts[:8])


def php_config(root):
    probe = (
        "$c = require $argv[1];"
        "$dsn = (string) ($c['dsn'] ?? '');"
        "preg_match('/dbname=([^;]+)/', $dsn, $m);"
        "echo json_encode(["
        "'dsn' => $dsn, 'db' => $m[1] ?? '', 'user' => (string) ($c['user'] ?? ''),"
        "'password' => (string) ($c['password'] ?? ''), 'prefix' => (string) ($c['prefix'] ?? 'farm_')"
        "]);"
    )
    out = subprocess.check_output(["php", "-r", probe, str(root / "core" / "config.php")], text=True)
    return json.loads(out)


def php_pdo(dsn, user, password, sql):
    script = (
        "$dsn = $argv[1]; $user = $argv[2]; $pass = $argv[3]; $sql = $argv[4];"
        "$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);"
        "$pdo->exec($sql);"
    )
    subprocess.run(["php", "-r", script, dsn, user, password, sql], check=True)


def copy_app(root, app):
    app.mkdir(parents=True, exist_ok=True)
    (app / "core").mkdir()
    pages = [
        "api.php", "config.php", "login.php", "logout.php", "install.php",
        "account.php", "forgot-password.php", "reset-password.php", "login-background.php",
        "admin-users.php", "admin-user.php", "admin-features.php", "router.php",
        "docs.php", "reports.php", "rainfall.php", "photos.php",
        "chemical-stock.php", "feed-stock.php",
    ]
    for name in pages:
        shutil.copy2(root / "core" / name, app / "core" / name)
    for name in ["index.php", "VERSION", "LICENSE"]:
        shutil.copy2(root / name, app / name)
    (app / "assets").mkdir()
    for source in (root / "assets").glob("*"):
        if source.is_file():
            shutil.copy2(source, app / "assets" / source.name)
    (app / "lib").mkdir()
    for source in (root / "lib").glob("*.php"):
        shutil.copy2(source, app / "lib" / source.name)
    if (root / "icons").is_dir():
        shutil.copytree(root / "icons", app / "icons")
    vendor_dir = app / "vendor"
    vendor_dir.mkdir()
    for name in ["aurorabox.min.js", "aurorabox.min.css"]:
        if (root / "vendor" / name).exists():
            shutil.copy2(root / "vendor" / name, vendor_dir / name)
    if (root / "vendor" / "aurora-toasts").is_dir():
        shutil.copytree(root / "vendor" / "aurora-toasts", vendor_dir / "aurora-toasts")
    if (root / "manifest.webmanifest").exists():
        shutil.copy2(root / "manifest.webmanifest", app / "manifest.webmanifest")
    if (root / "docs").is_dir():
        shutil.copytree(root / "docs", app / "docs")
    (app / "uploads" / "login").mkdir(parents=True)
    guard = root / "uploads" / "login" / ".htaccess"
    if guard.exists():
        shutil.copy2(guard, app / "uploads" / "login" / ".htaccess")


def build_http(base):
    jar = http.cookiejar.CookieJar()
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))

    def get(path):
        request = urllib.request.Request(base + path)
        try:
            with opener.open(request, timeout=15) as response:
                return response.status, response.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode("utf-8", "replace")

    def post(path, form):
        data = urllib.parse.urlencode(form).encode()
        request = urllib.request.Request(base + path, data=data)
        try:
            with opener.open(request, timeout=15) as response:
                return response.status, response.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode("utf-8", "replace")

    return get, post, jar


def csrf_from(html):
    match = re.search(r'name="csrf_token" value="([a-f0-9]{64})"', html)
    return match.group(1) if match else ""


async def run(root):
    config = php_config(root)
    suffix = secrets.token_hex(4)
    temp_db = "farm_axe_standalone_" + suffix
    temp = Path(tempfile.mkdtemp(prefix="farm-axe-standalone-"))
    app = temp / "app"
    proc = None
    drop_db = False
    session_name = "farm_axe_standalone_" + suffix
    try:
        if not re.match(r"^[A-Za-z0-9_]+$", temp_db) or temp_db == config["db"]:
            raise RuntimeError("refuse to use the farm database")
        server_dsn = re.sub(r"dbname=[^;]*;?", "", config["dsn"]).strip(";")
        php_pdo(server_dsn, config["user"], config["password"],
                f"CREATE DATABASE `{temp_db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
        drop_db = True
        temp_dsn = re.sub(r"dbname=[^;]*", "dbname=" + temp_db, config["dsn"])
        if "dbname=" not in temp_dsn:
            temp_dsn = config["dsn"].rstrip(";") + ";dbname=" + temp_db

        copy_app(root, app)
        port = free_port()
        env = os.environ.copy()
        env["FARM_DSN"] = temp_dsn
        env["FARM_DB_USER"] = config["user"]
        env["FARM_DB_PASSWORD"] = config["password"]
        env["FARM_TABLE_PREFIX"] = config["prefix"]
        env["FARM_MAIL_LOG"] = str(temp / "mail.log")
        env["FARM_LOGIN_BG_DIR"] = str(temp / "uploads" / "login")
        env["FARM_SESSION_NAME"] = session_name
        for key in ["FARM_AUTH_MODE", "FARM_SITE_URL", "FARM_AUTH_USERS"]:
            env.pop(key, None)
        server_log = open(temp / "server.log", "a")
        proc = subprocess.Popen(
            ["php", "-S", f"127.0.0.1:{port}", "-t", str(app), str(app / "core" / "router.php")],
            cwd=str(app), env=env, stdout=server_log, stderr=subprocess.STDOUT,
        )
        base = f"http://127.0.0.1:{port}"
        ready = False
        for _ in range(100):
            try:
                with urllib.request.urlopen(base + "/install", timeout=1) as response:
                    if response.status > 0:
                        ready = True
                        break
            except Exception:
                pass
            if proc.poll() is not None:
                break
            await asyncio.sleep(0.1)
        if not ready:
            raise RuntimeError("temporary PHP server did not start: " + (temp / "server.log").read_text())

        get, post, jar = build_http(base)
        status, install_html = get("/install")
        install_csrf = csrf_from(install_html)
        install_status, _ = post("/install", {
            "csrf_token": install_csrf,
            "db_host": "127.0.0.1",
            "db_port": "3306",
            "db_name": temp_db,
            "db_user": config["user"],
            "db_password": config["password"],
            "db_prefix": config["prefix"],
            "admin_username": "admin",
            "admin_name": "Farm Admin",
            "admin_email": "admin@example.test",
            "admin_password": "AdminPass123",
            "admin_password_confirm": "AdminPass123",
        })
        check("temporary app installs", status == 200 and install_status in (200, 303),
              f"install {status} post {install_status}")

        axe_source = (root / "vendor" / "axe-core" / "axe.min.js").read_text()

        async with open_chrome("farm-axe-standalone-chrome-") as cdp:
            await cdp.call("Page.enable")
            await cdp.call("Runtime.enable")
            await cdp.call("Network.enable")
            await cdp.call("Emulation.setDeviceMetricsOverride", {
                "width": 1280, "height": 900, "deviceScaleFactor": 1, "mobile": False,
            })

            async def audit(label):
                await asyncio.sleep(0.3)
                status = await cdp.evaluate("document.title + '\\n' + document.body.innerText.slice(0, 2000)")
                await cdp.evaluate(axe_source)
                result = await cdp.evaluate(
                    "axe.run(document, { resultTypes: ['violations'] }).then(r => "
                    "r.violations.map(v => ({id: v.id, impact: v.impact, "
                    "nodes: v.nodes.map(n => ({target: n.target, summary: n.failureSummary}))})))"
                )
                violations = result or []
                check(f"{label} page has no axe violations", len(violations) == 0, format_violations(violations))
                check(f"{label} page renders content", bool(status and status.strip()), str(status or "")[:80])

            async def scan(label, path, expect_status=200):
                await cdp.call("Page.navigate", {"url": base + path})
                await cdp.wait_for("document.readyState === 'complete'", f"{label} load")
                await audit(label)

            def set_jar_cookies(cookie_jar):
                values = [
                    {"name": cookie.name, "value": cookie.value, "url": base + "/"}
                    for cookie in cookie_jar if cookie.name == session_name
                ]
                if not values:
                    raise RuntimeError("session cookie was not set")
                return values

            await scan("login", "/login")
            await scan("install", "/install")
            await scan("forgot-password", "/forgot-password")
            await scan("reset-password error", "/reset-password?token=bad")
            if (root / "core" / "docs.php").exists():
                await scan("docs", "/docs")
                await scan("docs example farm", "/docs/example-farm")
            else:
                check("docs page not present yet (skipped)", True)

            # Mobile layout and centered panels for login and forgot password.
            async def panel_metrics():
                return await cdp.evaluate(
                    "(() => {"
                    "const card = document.querySelector('.login-card');"
                    "if (!card) return null;"
                    "const r = card.getBoundingClientRect();"
                    "const d = document.documentElement;"
                    "return {width: r.width, left: r.left, right: r.right, top: r.top, bottom: r.bottom,"
                    "cx: r.left + r.width / 2, cy: r.top + r.height / 2, vw: innerWidth, vh: innerHeight,"
                    "scrollW: d.scrollWidth, scrollH: d.scrollHeight};"
                    "})()"
                )

            panel_widths = {}
            for label, path in [("login", "/login"), ("forgot-password", "/forgot-password")]:
                await cdp.call("Page.navigate", {"url": base + path})
                await cdp.wait_for("document.readyState === 'complete'", f"{label} desktop layout load")
                metrics = await panel_metrics()
                panel_widths[label] = metrics["width"] if metrics else 0
                check(f"{label} desktop panel is centered and fits the page",
                      bool(metrics)
                      and abs(metrics["cx"] - metrics["vw"] / 2) <= 1
                      and abs(metrics["cy"] - metrics["vh"] / 2) <= 1
                      and metrics["left"] >= 0 and metrics["right"] <= metrics["vw"]
                      and metrics["scrollW"] <= metrics["vw"],
                      json.dumps(metrics))
            check("login and forgot-password panels have the same desktop width",
                  abs(panel_widths["login"] - panel_widths["forgot-password"]) <= 1,
                  json.dumps(panel_widths))
            for width, height in [(390, 844), (320, 568)]:
                await cdp.call("Emulation.setDeviceMetricsOverride", {
                    "width": width, "height": height, "deviceScaleFactor": 1, "mobile": True,
                })
                mobile_widths = {}
                for label, path in [("login", "/login"), ("forgot-password", "/forgot-password")]:
                    await scan(f"{label} mobile {width}", path)
                    metrics = await panel_metrics()
                    mobile_widths[label] = metrics["width"] if metrics else 0
                    vertical_ok = bool(metrics) and (
                        abs(metrics["cy"] - metrics["vh"] / 2) <= 1
                        if metrics["scrollH"] <= metrics["vh"]
                        else metrics["top"] >= 0 and metrics["bottom"] <= metrics["scrollH"]
                    )
                    check(f"{label} mobile {width} panel is centered and has no horizontal overflow",
                          bool(metrics)
                          and abs(metrics["cx"] - metrics["vw"] / 2) <= 1
                          and vertical_ok
                          and metrics["left"] >= 0 and metrics["right"] <= metrics["vw"]
                          and metrics["scrollW"] <= metrics["vw"],
                          json.dumps(metrics))
                check(f"login and forgot-password panels have the same width at {width}px",
                      abs(mobile_widths["login"] - mobile_widths["forgot-password"]) <= 1,
                      json.dumps(mobile_widths))
            await cdp.call("Emulation.setDeviceMetricsOverride", {
                "width": 1280, "height": 900, "deviceScaleFactor": 1, "mobile": False,
            })

            # Login error state: fill and submit a wrong password in the browser.
            await cdp.call("Page.navigate", {"url": base + "/login"})
            await cdp.wait_for("document.readyState === 'complete'", "login error form load")
            await cdp.evaluate(
                "(() => {"
                "const u = document.querySelector('input[name=username]');"
                "const p = document.querySelector('input[name=password]');"
                "if (!u || !p) return false;"
                "u.value = 'admin'; p.value = 'wrong-password';"
                "const f = u.form;"
                "if (f.requestSubmit) f.requestSubmit(); else f.submit();"
                "return true;"
                "})()"
            )
            await cdp.wait_for("document.body.innerText.includes('not right')", "login error result")
            await audit("login error")

            # Two-factor code form state: start a login with 2FA turned on.
            prefix = config["prefix"]
            php_pdo(temp_dsn, config["user"], config["password"],
                    f"UPDATE `{prefix}users` SET two_factor = 1, email = 'admin@example.test' WHERE username = 'admin'")
            get_2fa, post_2fa, jar_2fa = build_http(base)
            _, login_2fa_html = get_2fa("/login")
            post_2fa("/login", {
                "csrf_token": csrf_from(login_2fa_html),
                "username": "admin",
                "password": "AdminPass123",
            })
            await cdp.call("Network.clearBrowserCookies")
            await cdp.call("Network.setCookies", {"cookies": set_jar_cookies(jar_2fa)})
            await scan("two-factor code", "/login")
            php_pdo(temp_dsn, config["user"], config["password"],
                    f"UPDATE `{prefix}users` SET two_factor = 0 WHERE username = 'admin'")

            status, login_html = get("/login")
            login_status, _ = post("/login", {
                "csrf_token": csrf_from(login_html),
                "username": "admin",
                "password": "AdminPass123",
            })
            check("temporary admin signs in", status == 200 and login_status in (200, 303),
                  f"login {status} post {login_status}")

            _, add_user_html = get("/users/add")
            create_demo_status, _ = post("/users/add", {
                "csrf_token": csrf_from(add_user_html),
                "username": "demo",
                "name": "Demo account",
                "email": "demo@example.test",
                "role": "demo",
                "farms": "1",
                "active": "1",
                "two_factor": "0",
                "password": "DemoPass123",
                "password_confirm": "DemoPass123",
            })
            check("temporary demo user is created", create_demo_status in (200, 303),
                  f"create user {create_demo_status}")

            await cdp.call("Network.clearBrowserCookies")
            await cdp.call("Network.setCookies", {"cookies": set_jar_cookies(jar)})

            await scan("settings", "/account")
            await scan("users list", "/users")
            await scan("add user", "/users/add")
            if (root / "reports.php").exists():
                await scan("reports", "/reports")
                await scan("rainfall", "/rainfall")
            await scan("sign out confirmation", "/logout")

            # Demo account settings and sign-out confirmation.
            get_demo, post_demo, jar_demo = build_http(base)
            _, demo_login_html = get_demo("/login")
            demo_status, _ = post_demo("/login", {
                "csrf_token": csrf_from(demo_login_html),
                "username": "demo",
                "password": "DemoPass123",
            })
            check("temporary demo signs in", demo_status in (200, 303), f"demo login {demo_status}")
            await cdp.call("Network.clearBrowserCookies")
            await cdp.call("Network.setCookies", {"cookies": set_jar_cookies(jar_demo)})
            await scan("demo settings", "/account")
            await scan("demo sign out confirmation", "/logout")

            # Demo editor keeps Sign out visible and enabled, and it signs out.
            await cdp.call("Page.navigate", {"url": base + "/"})
            await cdp.wait_for("document.readyState === 'complete'", "demo editor load")
            await cdp.wait_for(
                "!!document.querySelector('.fe-theme-row [data-action=\"sign-out\"]')",
                "demo editor sign out button",
            )
            await asyncio.sleep(0.5)
            demo_signout_state = await cdp.evaluate(
                "(() => {"
                "const btn = document.querySelector('.fe-theme-row [data-action=\"sign-out\"]');"
                "if (!btn) return { ok: false, reason: 'missing' };"
                "const style = getComputedStyle(btn);"
                "const rect = btn.getBoundingClientRect();"
                "return { ok: !btn.disabled && !btn.hidden && style.display !== 'none' && style.visibility !== 'hidden' && rect.width > 0 && rect.height > 0, disabled: btn.disabled, display: style.display, width: rect.width, readonly: !!document.querySelector('.fe-app.is-readonly') };"
                "})()"
            )
            check("demo editor keeps Sign out visible and enabled",
                  bool(demo_signout_state and demo_signout_state.get("ok") and demo_signout_state.get("readonly")),
                  json.dumps(demo_signout_state))
            await cdp.evaluate("document.querySelector('.fe-theme-row [data-action=\"sign-out\"]').click()")
            await cdp.wait_for("location.pathname === '/login'", "demo editor sign out redirect")
            demo_signout_url = await cdp.evaluate("location.href")
            check("demo editor Sign out returns to the login page", "logged_out=1" in demo_signout_url, demo_signout_url)

            # Login page with an uploaded background image and dark overlay.
            await cdp.call("Network.clearBrowserCookies")
            bg_name = "background-" + secrets.token_hex(16) + ".jpg"
            upload_dir = temp / "uploads" / "login"
            upload_dir.mkdir(parents=True, exist_ok=True)
            (upload_dir / bg_name).write_bytes(base64.b64decode(
                "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII="
            ))
            php_pdo(temp_dsn, config["user"], config["password"],
                    f"DELETE FROM `{prefix}meta` WHERE name IN ('login_background_file', 'login_background_position', 'login_background_overlay', 'login_background_name');"
                    f"INSERT INTO `{prefix}meta` (name, value) VALUES "
                    f"('login_background_file', '{bg_name}'), "
                    "('login_background_position', 'center'), "
                    "('login_background_overlay', 'strong'), "
                    "('login_background_name', 'login-bg.jpg');")
            await scan("login with background", "/login")
    finally:
        if proc:
            proc.terminate()
            try:
                proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                proc.kill()
        if drop_db:
            try:
                server_dsn = re.sub(r"dbname=[^;]*;?", "", config["dsn"]).strip(";")
                if re.match(r"^farm_axe_standalone_[a-f0-9]+$", temp_db):
                    php_pdo(server_dsn, config["user"], config["password"],
                            f"DROP DATABASE IF EXISTS `{temp_db}`")
            except Exception as error:
                print(f"Could not drop the temporary database: {error}", file=sys.stderr)
        shutil.rmtree(temp, ignore_errors=True)

    failed = sum(1 for line in LOG if line.startswith("FAIL"))
    print(f"AXE STANDALONE {len(LOG) - failed}/{len(LOG)} {'PASS' if not failed else 'FAIL'}")
    for line in LOG:
        print(line)
    return 0 if not failed else 1


if __name__ == "__main__":
    root_path = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[2]
    sys.exit(asyncio.run(run(root_path)))
