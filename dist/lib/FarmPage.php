<?php
declare(strict_types=1);

require_once __DIR__ . '/FarmRuntime.php';
require_once __DIR__ . '/FarmUpdater.php';

/*
 * Shared page shell for the standalone login, install, account and admin pages.
 * The page works without JavaScript, and shows a warning when JavaScript is off.
 */
final class FarmPage
{
    /** Escaped base URL kept for end(), which writes the footer links. */
    private static string $base = '';
    private static bool $loginLayout = false;

    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function csrfToken(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        $token = $_SESSION['farm_page_csrf'] ?? '';
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $_SESSION['farm_page_csrf'] = $token;
        }
        return $token;
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . self::escape(self::csrfToken()) . '">';
    }

    public static function verifyCsrf(): bool
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            return false;
        }
        $expected = self::csrfToken();
        $given = trim((string) ($_POST['csrf_token'] ?? ''));
        return $expected !== '' && $given !== '' && hash_equals($expected, $given);
    }

    public static function begin(string $title, ?array $user = null, array $options = []): void
    {
        if (!headers_sent()) {
            header('Cache-Control: no-store, max-age=0');
            header('Pragma: no-cache');
            header('X-Content-Type-Options: nosniff');
            header('Referrer-Policy: same-origin');
        }
        $rawBase = trim((string) ($options['base'] ?? ''));
        $base = $rawBase === '' ? '' : rtrim(self::escape($rawBase), '/') . '/';
        self::$base = $base;
        $theme = in_array($user['theme'] ?? '', ['light', 'dark', 'hc'], true) ? $user['theme'] : 'light';
        $loginBackground = trim((string) ($options['loginBackground'] ?? ''));
        $bgPosition = trim((string) ($options['loginBackgroundPosition'] ?? 'center'));
        if (!preg_match('/^[a-z]+(?: [a-z]+)?$/', $bgPosition)) {
            $bgPosition = 'center';
        }
        $bgOverlay = trim((string) ($options['loginBackgroundOverlay'] ?? 'normal'));
        $overlayAlpha = match ($bgOverlay) { 'light' => '.25', 'strong' => '.70', default => '.48' };
        $loginLayout = !empty($options['loginLayout']);
        self::$loginLayout = $loginLayout;
        $backgroundStyle = $loginBackground !== ''
            ? ' style="--login-bg: url(\'' . self::escape($loginBackground) . '\'); --login-bg-position: '
                . self::escape($bgPosition) . '; --login-bg-overlay: ' . $overlayAlpha . '"'
            : '';
        ?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#2f5d8a">
    <link rel="icon" type="image/svg+xml" href="<?= $base ?>assets/logo.svg">
    <link rel="apple-touch-icon" href="<?= $base ?>assets/apple-touch-icon.png">
    <?php if ($user): ?>
    <link rel="manifest" href="<?= $base ?>manifest.webmanifest">
    <?php endif; ?>
    <title><?= self::escape($title) ?> · AgronomyTas</title>
    <style><?= self::css() ?></style>
</head>
<body<?= $loginBackground !== '' ? ' class="has-login-background"' : '' ?> data-theme="<?= self::escape($theme) ?>"<?= $backgroundStyle ?>>
    <noscript>
        <div class="noscript-warning" role="alert">
            <strong>JavaScript is off.</strong>
            Turn JavaScript on in your browser to use the map editor and its forms.
        </div>
    </noscript>
<div class="page-wrap<?= $loginLayout ? ' login-page' : '' ?>">
    <?php if (!$loginLayout): ?>
    <header class="site-head">
        <a class="brand" href="<?= $base ?><?= $user ? '' : 'login' ?>">
            <img class="brand-logo" src="<?= $base ?>assets/logo.svg" alt="" width="28" height="28">AgronomyTas
        </a>
        <?php if ($user): ?>
        <nav aria-label="Main">
            <a href="<?= $base ?>">Map</a>
            <a href="<?= $base ?>photos">Photos</a>
            <a href="<?= $base ?>chemical-stock">Chemical stock</a>
            <a href="<?= $base ?>feed-stock">Feed stock</a>
            <a href="<?= $base ?>equipment">Equipment</a>
            <a href="<?= $base ?>sensors">Sensors</a>
            <a href="<?= $base ?>soil">Soil &amp; nutrition</a>
            <a href="<?= $base ?>account">Settings</a>
            <a href="<?= $base ?>reports">Reports</a>
            <a href="<?= $base ?>rainfall">Rainfall</a>
            <a href="<?= $base ?>plants">Plants</a>
            <?php if (($user['role'] ?? '') === 'manager'): ?>
                <a href="<?= $base ?>users">Users</a>
            <?php endif; ?>
            <a href="<?= $base ?>docs">Docs</a>
                                <form method="post" action="<?= $base ?>logout" class="inline-form">
                        <?= self::csrfField() ?>
                        <button type="submit" class="link-button">Sign out</button>
                    </form>
            </nav>
        <?php endif; ?>
        <?php if (!$user): ?>
        <nav aria-label="Main">
            <a href="<?= $base ?>docs">Docs</a>
        </nav>
        <?php endif; ?>
    </header>
    <?php endif; ?>
    <main class="page-main">
        <?php foreach (FarmRuntime::takeFlashes('') as $flash): ?>
            <?php $type = in_array($flash['type'] ?? '', ['ok', 'warn', 'error'], true) ? $flash['type'] : 'ok'; ?>
            <div class="alert alert-<?= self::escape($type) ?>" role="<?= $type === 'ok' ? 'status' : 'alert' ?>">
                <?= self::escape($flash['message'] ?? '') ?>
            </div>
        <?php endforeach; ?>
<?php
    }

    /** Mount the farm editor script in a single-page view (preferences, reports, rainfall or photos). */
    public static function editorMount(string $page, string $title, string $hint = ''): void
    {
        $root = dirname(__DIR__);
        $assetCss = is_file($root . '/farm-editor.css') ? 'farm-editor.css' : 'assets/style.css';
        $assetJs = is_file($root . '/farm-editor.js') ? 'farm-editor.js' : 'assets/editor.js';
        $base = self::$base;
        ?>
<section class="page-card" aria-labelledby="editor-page-title">
    <h1 id="editor-page-title"><?= self::escape($title) ?></h1>
    <?php if ($hint !== ''): ?><p class="hint"><?= self::escape($hint) ?></p><?php endif; ?>
    <link rel="stylesheet" href="<?= self::escape($base . $assetCss) ?>">
    <link rel="stylesheet" href="<?= self::escape($base) ?>vendor/aurorabox.min.css">
    <div id="farm-page-mount" class="fe-page-mount" data-farm-editor data-page="<?= self::escape($page) ?>" data-api="<?= self::escape($base) ?>api.php" data-standalone-login="1" data-storage-key="farm-editor-theme" data-icons="<?= self::escape($base) ?>icons" data-assets="<?= self::escape($base) ?>assets"<?= FarmRuntime::editorMountAttributes($base) ?>></div>
</section>
<script src="<?= self::escape($base) ?>vendor/aurorabox.min.js"></script>
<script type="module">
    import { createFarmEditor } from '<?= self::escape($base . $assetJs) ?>';
    createFarmEditor(document.getElementById('farm-page-mount'));
</script>
<?php
    }

    public static function end(): void
    {
        $base = self::$base;
        $loginLayout = self::$loginLayout;
        ?>
    </main>
    <?php
    $version = FarmRuntime::appVersion();
    $appName = 'AgronomyTas' . ($version !== '' ? ' v' . self::escape($version) : '');
    ?>
    <footer class="site-foot"><?php if ($loginLayout): ?><a href="https://github.com/<?= self::escape(FarmUpdater::REPOSITORY) ?>"><?= $appName ?></a><?php else: ?><?= $appName ?> · standalone · <a href="<?= $base ?>docs">Documentation</a> · <a href="<?= $base ?>LICENSE">MIT License</a><?php endif; ?></footer>
</div>
<script>
(function () {
    document.querySelectorAll('[data-show-password]').forEach(function (box) {
        box.addEventListener('change', function () {
            String(box.getAttribute('aria-controls') || '').split(/\s+/).forEach(function (id) {
                var field = id ? document.getElementById(id) : null;
                if (field) field.type = box.checked ? 'text' : 'password';
            });
        });
    });
})();
</script>
</body>
</html>
<?php
    }

    /** Show flashes and errors for one page section. */
    public static function sectionFlashes(string $section): void
    {
        foreach (FarmRuntime::takeFlashes($section) as $flash) {
            $type = in_array($flash['type'] ?? '', ['ok', 'warn', 'error', 'info'], true) ? $flash['type'] : 'ok';
            self::alert($type, (string) ($flash['message'] ?? ''));
        }
    }

    public static function alert(string $type, string $message, string $id = ''): void
    {
        $type = in_array($type, ['ok', 'warn', 'error', 'info'], true) ? $type : 'info';
        $role = $type === 'ok' || $type === 'info' ? 'status' : 'alert';
        echo '<div class="alert alert-' . self::escape($type) . '" role="' . $role . '"'
            . ($id !== '' ? ' id="' . self::escape($id) . '"' : '') . '>'
            . self::escape($message) . '</div>';
    }

    /** Field attributes when a form error belongs to a field. */
    public static function invalid(bool $invalid, bool $focus = false, string $errorId = 'form-error'): string
    {
        if (!$invalid) {
            return '';
        }
        return ' aria-invalid="true" aria-describedby="' . self::escape($errorId) . '"'
            . ($focus ? ' autofocus' : '');
    }

    /** Show the full server check on install, or only warnings on login when requirements are not met. */
    public static function requirementsBox(array $requirements, bool $full = false): void
    {
        $failed = FarmRuntime::failedRequired($requirements);
        $criticalOk = $failed === [];
        $optionalMissing = array_filter(
            $requirements,
            static fn (array $requirement): bool => empty($requirement['required']) && empty($requirement['ok'])
        );
        if (!$full && $criticalOk && $optionalMissing === []) {
            return;
        }
        echo '<section class="server-check ' . ($criticalOk ? 'server-ok' : 'server-fail')
            . '" aria-labelledby="server-check-title">';
        echo '<h2 id="server-check-title">Server check</h2>';
        if ($full) {
            echo '<p>This page checks for PHP 8 and the PHP functions and extensions the app needs.</p>';
            if ($criticalOk) {
                echo '<p class="check-pass"><strong>Ready.</strong> PHP 8.0 or newer and the required PHP functions are present.</p>';
            }
        }
        if (!$criticalOk) {
            $names = array_map(
                static fn (array $requirement): string => (string) $requirement['label'],
                $failed
            );
            echo '<p class="check-fail"><strong>Warning:</strong> this server is missing '
                . self::escape(implode(', ', $names))
                . '. PHP 8 and these functions are required. Ask your host to enable them.</p>';
        }
        if ($optionalMissing !== []) {
            foreach ($optionalMissing as $requirement) {
                echo '<p class="check-warn"><strong>Note:</strong> '
                    . self::escape((string) $requirement['label']) . ' is not available. '
                    . self::escape((string) $requirement['detail']) . '.</p>';
            }
        }
        if ($full) {
            echo '<ul class="check-list">';
            foreach ($requirements as $requirement) {
                $ok = !empty($requirement['ok']);
                $required = !empty($requirement['required']);
                $state = $ok ? 'OK' : ($required ? 'Missing' : 'Warning');
                echo '<li class="' . ($ok ? 'is-ok' : ($required ? 'is-fail' : 'is-warn')) . '">'
                    . '<span class="check-state">' . self::escape($state) . '</span>'
                    . '<span class="check-label">' . self::escape((string) $requirement['label']) . '</span>'
                    . '<small>' . self::escape((string) ($requirement['detail'] ?? '')) . '</small>'
                    . '</li>';
            }
            echo '</ul>';
        }
        echo '</section>';
    }

    private static function css(): string
    {
        return <<<'CSS'
:root {
  --bg: #edf1f5;
  --card: #ffffff;
  --ink: #1f2937;
  --muted: #526071;
  --line: #cbd5e1;
  --brand: #2f5d8a;
  --brand-dark: #234a70;
  --ok: #166534;
  --ok-bg: #ecfdf3;
  --warn: #92400e;
  --warn-bg: #fffbeb;
  --error: #991b1b;
  --error-bg: #fef2f2;
  --focus: #1d4ed8;
}
* { box-sizing: border-box; }
html { font-size: 100%; }
body {
  margin: 0;
  background: var(--bg);
  color: var(--ink);
  font: 16px/1.55 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
  overflow-wrap: anywhere;
}
body.has-login-background {
  min-height: 100vh;
  background-color: #1f2937;
  background-image: var(--login-bg);
  background-position: var(--login-bg-position, center);
  background-size: cover;
  background-repeat: no-repeat;
  background-attachment: fixed;
}
body.has-login-background::before {
  content: "";
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, var(--login-bg-overlay, .48));
  z-index: 0;
  pointer-events: none;
}
.login-bg-stage {
  position: relative; overflow: hidden; height: 180px; border-radius: 10px;
  border: 1px solid var(--line); margin: 0 0 12px; background: #1f2937;
}
.login-bg-stage::before {
  content: ""; position: absolute; inset: 0; z-index: 1;
  background: rgba(15, 23, 42, var(--preview-overlay, .48));
}
.login-bg-stage img {
  display: block; width: 100%; height: 100%; object-fit: cover; object-position: center;
}
.login-bg-stage .login-bg-sample {
  position: relative; z-index: 2; display: grid; place-items: center; height: 100%;
  color: #fff; font-weight: 700; text-shadow: 0 1px 3px rgba(0, 0, 0, .6);
}
body.has-login-background .noscript-warning,
body.has-login-background .page-wrap { position: relative; z-index: 1; }
body.has-login-background .site-foot { color: #f1f5f9; }
body.has-login-background .site-foot a { color: #bfdbfe; }
body.has-login-background .site-foot a:hover { color: #ffffff; }
.login-bg-preview {
  display: block; max-width: 100%; height: auto; max-height: 260px;
  border-radius: 10px; border: 1px solid var(--line); margin: 0 0 12px;
}
a { color: var(--brand); }
a:hover { color: var(--brand-dark); }
:focus-visible { outline: 3px solid var(--focus); outline-offset: 2px; }
.page-wrap { width: min(100% - 2 * max(12px, env(safe-area-inset-left)), 1180px); margin: 0 auto; padding: 18px 0 40px; }
.page-wrap.login-page {
  position: relative; min-height: 100vh; min-height: 100dvh;
  display: flex; flex-direction: column; justify-content: center; padding: 64px 0;
}
.login-page .page-main { width: 100%; margin-top: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 16px; }
.login-page .site-foot { position: absolute; left: 0; right: 0; bottom: max(18px, env(safe-area-inset-bottom)); margin-top: 0; }
.site-head {
  display: flex; flex-wrap: wrap; gap: 10px 18px; align-items: center; justify-content: space-between;
  padding: 10px 16px; background: var(--card); border: 1px solid var(--line); border-radius: 12px;
}
.brand { display: inline-flex; align-items: center; gap: 8px; font-size: 1.12rem; font-weight: 700; text-decoration: none; color: var(--ink); }
.brand-logo { display: block; width: 28px; height: 28px; flex: none; }
.login-logo { display: block; width: 64px; height: 64px; margin: 0 0 14px; }
.login-brand { display: flex; align-items: center; gap: 12px; margin: 0 0 16px; }
.login-brand .login-logo { width: 48px; height: 48px; margin: 0; flex: none; }
.login-title { font-size: 1.3rem; font-weight: 700; line-height: 1.2; }
.site-head nav { display: flex; flex-wrap: wrap; gap: 6px 14px; align-items: center; }
.site-head nav a { font-weight: 600; text-decoration: none; padding: 6px 4px; }
.site-head nav a:hover { text-decoration: underline; }
.inline-form { display: inline; margin: 0; }
.link-button {
  background: none; border: 0; padding: 6px 4px; color: var(--brand); font: inherit; font-weight: 600;
  cursor: pointer; text-decoration: underline;
}
.link-button:hover { color: var(--brand-dark); }
.page-main { margin-top: 18px; display: grid; gap: 16px; min-width: 0; }
.settings-group { display: grid; gap: 16px; min-width: 0; }
.settings-group > h2 { margin: 6px 0 0; }
.settings-group > .hint { margin: -10px 0 0; }
.page-card, .server-check {
  background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: clamp(16px, 3vw, 28px);
}
.page-card { width: 100%; min-width: 0; }
.login-card { width: 100%; max-width: 620px; margin-inline: auto; }
.login-card + .server-check { max-width: 620px; margin-inline: auto; }
h1 { margin: 0 0 8px; font-size: clamp(1.45rem, 3vw, 1.9rem); line-height: 1.2; }
h2 { margin: 0 0 10px; font-size: 1.2rem; }
h3 { margin: 20px 0 8px; font-size: 1.05rem; }
p { margin: 0 0 12px; }
.hint, .muted { color: var(--muted); }
.hint { font-size: .92rem; }
.alert, .noscript-warning {
  border: 1px solid; border-radius: 10px; padding: 12px 14px; margin: 0 0 4px;
}
.alert-ok { color: var(--ok); background: var(--ok-bg); border-color: #86efac; }
.alert-warn, .noscript-warning { color: var(--warn); background: var(--warn-bg); border-color: #fcd34d; }
.alert-error { color: var(--error); background: var(--error-bg); border-color: #fca5a5; }
.alert-info { color: var(--ink); background: #eef4fb; border-color: #bfdbfe; }
.noscript-warning { margin: 10px auto 0; width: min(100% - 24px, 1180px); }
form.stack { display: grid; gap: 12px; margin: 0; }
.page-card form + form { margin-top: 12px; }
.field { display: grid; gap: 4px; font-weight: 600; }
.field input, .field select, .field textarea {
  font: inherit; font-weight: 400; padding: 10px 12px; border: 1px solid #94a3b8; border-radius: 8px;
  background: #fff; color: var(--ink); min-height: 44px; width: 100%;
}
.field input[readonly] { background: #f1f5f9; }
.field small { font-weight: 400; color: var(--muted); }
.tag-input { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 5px 8px; border: 1px solid #94a3b8; border-radius: 8px; background: #fff; min-height: 44px; font-weight: 400; }
.tag-list { display: flex; flex-wrap: wrap; gap: 6px; min-width: 0; }
.tag { display: inline-flex; align-items: center; gap: 4px; padding: 3px 4px 3px 9px; border-radius: 999px; background: #e2e8f0; color: var(--ink); font-size: .9rem; font-weight: 600; }
.tag-remove { display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px; min-height: 0; padding: 0; border: 0; border-radius: 50%; background: transparent; color: var(--ink); font: inherit; font-weight: 700; line-height: 1; cursor: pointer; }
.tag-remove:hover { background: #cbd5e1; }
.tag-input .tag-select { flex: 1 1 160px; width: auto; min-width: 140px; min-height: 32px; padding: 4px 8px; border: 1px solid #94a3b8; border-radius: 6px; background: #fff; color: var(--ink); font: inherit; font-weight: 400; }
.form-row { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); }
.actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-top: 4px; }
.actions > a { display: inline-flex; align-items: center; min-height: 44px; }
.form-row { align-items: start; }
.btn {
  display: inline-flex; align-items: center; justify-content: center; min-height: 44px; padding: 10px 18px;
  border: 1px solid transparent; border-radius: 8px; font: inherit; font-weight: 600; cursor: pointer;
  text-decoration: none; background: var(--brand); color: #fff;
}
.btn:hover { background: var(--brand-dark); color: #fff; }
.btn.secondary { background: #fff; color: var(--brand); border-color: #94a3b8; }
.btn.secondary:hover { background: #f1f5f9; color: var(--brand-dark); }
.btn.danger { background: #b42318; }
.btn.danger:hover { background: #8f1c13; }
.btn[disabled] { opacity: .55; cursor: not-allowed; }
.server-check h2 { margin-bottom: 6px; }
.check-pass { color: var(--ok); }
.check-fail { color: var(--error); }
.check-warn { color: var(--warn); }
.check-list { list-style: none; margin: 12px 0 0; padding: 0; display: grid; gap: 6px; }
.check-list li {
  display: grid; grid-template-columns: 5.5rem 1fr; gap: 2px 10px; padding: 8px 10px; border-radius: 8px;
  background: #f8fafc; border: 1px solid #e2e8f0;
}
.check-list small { grid-column: 2; color: var(--muted); }
.check-state { font-weight: 700; }
.is-ok .check-state { color: var(--ok); }
.is-fail .check-state { color: var(--error); }
.is-warn .check-state { color: var(--warn); }
.table-wrap { overflow-x: auto; border: 1px solid var(--line); border-radius: 10px; }
.table-wrap:focus-visible { outline-offset: -3px; }
.docs-anchor { margin-left: 4px; font-size: .8em; font-weight: 400; text-decoration: none; opacity: .55; }
.docs-anchor:hover, .docs-anchor:focus-visible { opacity: 1; text-decoration: underline; }
.docs-body h2, .docs-body h3 { scroll-margin-top: 12px; }
table.data { border-collapse: collapse; width: 100%; min-width: 760px; background: #fff; }
table.data th, table.data td { text-align: left; padding: 10px 12px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
table.data th { background: #f1f5f9; font-size: .9rem; }
table.data tr:last-child td { border-bottom: 0; }
table.data.users-table th, table.data.users-table td { white-space: nowrap; vertical-align: middle; padding: 8px 10px; }
table.data.notify-table { min-width: 0; }
table.data.notify-table th, table.data.notify-table td { vertical-align: middle; }
table.data.notify-table th:not(:first-child), table.data.notify-table td:not(:first-child) { width: 96px; text-align: center; }
.field .notify-table input[type="checkbox"] { width: 20px; height: 20px; min-height: 0; margin: 0; padding: 0; border: 0; border-radius: 0; background: transparent; accent-color: var(--brand, #2f5d8a); vertical-align: middle; }
.badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: .82rem; font-weight: 700; border: 1px solid; }
.badge.on { color: var(--ok); background: var(--ok-bg); border-color: #86efac; }
.badge.off { color: var(--error); background: var(--error-bg); border-color: #fca5a5; }
.checkbox-field { display: flex; flex-wrap: wrap; gap: 8px 10px; align-items: flex-start; font-weight: 600; }
.checkbox-field input { width: 20px; height: 20px; margin: 2px 0 0; min-height: 0; flex: none; }
.checkbox-field > span { flex: 1 1 0; min-width: 0; }
.checkbox-field small { flex-basis: 100%; font-weight: 400; color: var(--muted); }
.feature-row { padding: 14px 0; border-top: 1px solid #e2e8f0; }
.feature-row:first-of-type { border-top: 0; padding-top: 0; }
.code-box { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; background: #f1f5f9; padding: 10px 12px; border-radius: 8px; overflow-x: auto; }
.site-foot { color: var(--muted); font-size: .86rem; text-align: center; margin-top: 22px; }
@media (max-width: 560px) {
  .page-wrap { width: min(100% - 2 * max(10px, env(safe-area-inset-left)), 1180px); padding: 12px 0 28px; }
  .site-head { align-items: flex-start; padding: 10px 12px; }
  .site-head nav { gap: 4px 10px; }
  .page-card, .server-check { padding: 14px; }
  .btn { width: 100%; }
  .actions .btn { width: 100%; }
}
@media (max-width: 700px) {
  body.has-login-background { background-attachment: scroll; }
  .page-wrap.login-page { padding: 58px 0; }
}
@media (prefers-reduced-motion: reduce) { * { scroll-behavior: auto !important; } }
CSS;
    }
}
