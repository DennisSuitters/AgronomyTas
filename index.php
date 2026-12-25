<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/FarmRuntime.php';

$config = FarmRuntime::loadConfig();
$mode = strtolower(trim((string) ($config['auth']['mode'] ?? 'open')));
$standaloneLogin = false;
$theme = 'light';

/**
 * The built-in server needs router.php for clean routes. Without it, PHP sends
 * missing clean paths to index.php, so use the .php files to avoid a loop.
 */
$cleanRoutes = PHP_SAPI !== 'cli-server' || !empty($_SERVER['FARM_ROUTED']);
$installed = FarmRuntime::isInstalled($config);
// A fresh folder falls back to the installation page. An open-mode folder with
// a local config stays usable for local development without SQL accounts.
if (!$installed && !($mode === 'open' && FarmRuntime::hasLocalConfig())) {
    header('Location: ' . ($cleanRoutes ? 'install' : 'install.php'), true, 302);
    exit;
}

if ($mode === 'login' || $mode === 'cms') {
    [$store, $accounts, $access, $pdo] = FarmRuntime::openApp($config);
    $user = $access->user();
    if ($user === null) {
        $query = $access->expiredReason() !== '' ? '?expired=1' : '';
        header('Location: ' . ($cleanRoutes ? 'login' : 'login.php') . $query, true, 302);
        exit;
    }
    $standaloneLogin = $mode === 'login';
    $theme = in_array($user['theme'] ?? '', ['light', 'dark', 'hc'], true) ? $user['theme'] : 'light';
}

$assetCss = is_file(__DIR__ . '/farm-editor.css') ? 'farm-editor.css' : 'assets/style.css';
$assetJs = is_file(__DIR__ . '/farm-editor.js') ? 'farm-editor.js' : 'assets/editor.js';
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#2f5d8a">
    <link rel="manifest" href="manifest.webmanifest">
    <meta name="description" content="AgronomyTas: farm map editor for areas, crops, gardens, buildings, roads, fences and eID livestock records.">
    <title>AgronomyTas</title>
    <link rel="icon" type="image/svg+xml" href="assets/logo.svg">
    <link rel="stylesheet" href="<?= htmlspecialchars($assetCss, ENT_QUOTES) ?>">
    <link rel="stylesheet" href="vendor/aurorabox.min.css">
    <style>
        html, body { height: 100%; }
        body {
            margin: 0;
            background: var(--fe-page, #edf1f5);
            transition: background-color 0.2s ease;
        }
        .demo-page { display: flex; height: 100%; }
        .demo-mount {
            width: 100%;
            height: 100%;
            overflow: hidden;
        }
        /* Under 700px the editor stacks, so the page must scroll to show it all. */
        @media (max-width: 700px) {
            html, body { height: auto; }
            .demo-page { height: auto; min-height: 100vh; }
            .demo-mount { height: auto; overflow: visible; }
        }
        @media print {
            html, body { height: auto; }
            .demo-page { display: block; height: auto; }
            .demo-mount { height: auto; overflow: visible; }
        }
    </style>
</head>
<body data-theme="<?= htmlspecialchars($theme, ENT_QUOTES) ?>">
<div class="demo-page">
    <div
        id="farm-editor"
        class="demo-mount"
        data-farm-editor
        data-api="api.php"
        data-icons="icons"
        data-farm-name="Briar Ridge Farm"
        data-map-style="satellite"
        data-storage-key="farm-editor-theme"
        <?= FarmRuntime::editorMountAttributes() ?>
        <?= $standaloneLogin ? 'data-standalone-login="1"' : '' ?>
    ></div>
</div>
<script src="vendor/aurorabox.min.js"></script>
<script type="module">
    import { createFarmEditor } from './<?= htmlspecialchars($assetJs, ENT_QUOTES) ?>';

    createFarmEditor(document.getElementById('farm-editor'));
</script>
</body>
</html>
