<?php
declare(strict_types=1);

/*
 * Router and static-file gate for the app.
 * Run: php -S 127.0.0.1:8790 index.php   (or core/router.php)
 *
 * The app keeps its pages, API and config in core/. Root index.php is the
 * only PHP file in the app root. Clean URLs such as /login, /users/5 and
 * /docs/map match the Apache mod_rewrite rules in .htaccess. In login and CMS
 * mode, an unsigned visitor cannot fetch the editor scripts, styles, icons,
 * uploads, offline worker or other static files. The visitor is sent to the
 * sign-in page instead. Open mode keeps serving files as before.
 */

require_once dirname(__DIR__) . '/lib/FarmRuntime.php';

$root = realpath(dirname(__DIR__));
if ($root === false) {
    http_response_code(500);
    exit;
}
$coreDir = __DIR__;
$builtIn = PHP_SAPI === 'cli-server';
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$parsed = parse_url($uri, PHP_URL_PATH);
$path = is_string($parsed) ? rawurldecode($parsed) : '/';
if ($path === '' || $path[0] !== '/') {
    $path = '/' . $path;
}
if (!$builtIn && isset($_GET['file']) && is_string($_GET['file']) && $_GET['file'] !== '') {
    $path = '/' . ltrim(rawurldecode((string) $_GET['file']), '/');
}
if (str_contains($path, "\0") || str_contains($path, '..')) {
    http_response_code(400);
    exit;
}

$docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
$basePath = '';
if ($docRoot !== false && str_starts_with($root, $docRoot)) {
    $relativeRoot = trim(str_replace('\\', '/', substr($root, strlen($docRoot))), '/');
    if ($relativeRoot !== '') {
        $basePath = '/' . $relativeRoot;
    }
}

$allowedPages = [
    '/api.php',
];

$publicStatic = [
    'LICENSE',
    'assets/logo.svg',
    'assets/apple-touch-icon.png',
    'assets/icon-192.png',
    'assets/icon-512.png',
    'assets/icon-maskable-512.png',
];

$cleanRoutes = [
    '/login' => 'login.php',
    '/logout' => 'logout.php',
    '/install' => 'install.php',
    '/account' => 'account.php',
    '/forgot-password' => 'forgot-password.php',
    '/reset-password' => 'reset-password.php',
    '/login-background' => 'login-background.php',
    '/users' => 'admin-users.php',
    '/users/add' => 'admin-user.php',
    '/features' => 'admin-features.php',
    '/preferences' => 'admin-features.php',
    '/reports' => 'reports.php',
    '/chemical-stock' => 'chemical-stock.php',
    '/feed-stock' => 'feed-stock.php',
    '/equipment' => 'equipment.php',
    '/sensors' => 'sensors.php',
    '/soil' => 'soil.php',
    '/rainfall' => 'rainfall.php',
    '/plants' => 'plant-settings.php',
    '/plant-settings' => 'plant-settings.php',
    '/photos' => 'photos.php',
    '/docs' => 'docs.php',
    '/api' => 'api.php',
];

/* Friendly 404 page for unknown routes, missing pages and private paths. */
$notFound = static function () use ($basePath, $root): never {
    http_response_code(404);
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
    }
    require_once $root . '/lib/FarmPage.php';
    $base = rtrim($basePath, '/') . '/';
    FarmPage::begin('Page not found', null, ['base' => $base]);
    echo '<section class="page-card" aria-labelledby="not-found-title">'
        . '<h1 id="not-found-title">Page not found</h1>'
        . '<p>That address does not match a page in this app.</p>'
        . '<ul>'
        . '<li><a href="' . FarmPage::escape($base) . '">Open the map</a></li>'
        . '<li><a href="' . FarmPage::escape($base . 'login') . '">Sign in</a></li>'
        . '<li><a href="' . FarmPage::escape($base . 'docs') . '">Read the documentation</a></li>'
        . '</ul></section>';
    FarmPage::end();
    exit;
};

/* Serve the root index.php page without sending cli-server back to the router. */
$runIndex = static function () use ($root, $basePath): never {
    if (!defined('FARM_ROUTER_ACTIVE')) {
        define('FARM_ROUTER_ACTIVE', true);
    }
    $_SERVER['SCRIPT_NAME'] = $basePath . '/index.php';
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    $_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
    require $root . '/index.php';
    exit;
};

/* Old .php addresses redirect to the clean URL for GET and HEAD requests. */
$legacyRedirects = [
    '/login.php' => '/login',
    '/logout.php' => '/logout',
    '/install.php' => '/install',
    '/account.php' => '/account',
    '/forgot-password.php' => '/forgot-password',
    '/reset-password.php' => '/reset-password',
    '/login-background.php' => '/login-background',
    '/admin-users.php' => '/users',
    '/admin-user.php' => '/users/add',
    '/admin-features.php' => '/features',
    '/reports.php' => '/reports',
    '/chemical-stock.php' => '/chemical-stock',
    '/feed-stock.php' => '/feed-stock',
    '/soil.php' => '/soil',
    '/equipment.php' => '/equipment',
    '/sensors.php' => '/sensors',
    '/rainfall.php' => '/rainfall',
    '/plant-settings.php' => '/plants',
    '/photos.php' => '/photos',
    '/docs.php' => '/docs',
];
$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (in_array($requestMethod, ['GET', 'HEAD'], true) && isset($legacyRedirects[$path])) {
    $query = [];
    parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $query);
    // Apache sends old .php paths here with ?file=; it is not part of the URL.
    unset($query['file']);
    $target = $legacyRedirects[$path];
    if ($path === '/docs.php' && isset($query['page']) && is_string($query['page'])
        && preg_match('/^[A-Za-z0-9-]+$/', $query['page']) && $query['page'] !== '' && $query['page'] !== 'index') {
        $target .= '/' . $query['page'];
        unset($query['page']);
    } elseif ($path === '/admin-user.php' && isset($query['id']) && ctype_digit((string) $query['id'])
        && (int) $query['id'] > 0) {
        $target = '/users/' . (int) $query['id'];
        unset($query['id']);
    }
    $queryString = http_build_query($query);
    header('Location: ' . rtrim($basePath, '/') . $target . ($queryString !== '' ? '?' . $queryString : ''), true, 301);
    exit;
}

/* Clean URL routes (the Apache mod_rewrite rules send all paths here too). */
$routePage = '';
$routePage = $cleanRoutes[rtrim($path, '/')] ?? '';
if ($routePage === '' && preg_match('#^/users/(\d+)/?$#', $path, $match)) {
    $_GET['id'] = $match[1];
    $routePage = 'admin-user.php';
}
if ($routePage === '' && preg_match('#^/docs/([A-Za-z0-9-]+)/?$#', $path, $match)) {
    $_GET['page'] = $match[1];
    $routePage = 'docs.php';
}
if ($routePage !== '') {
    $_SERVER['SCRIPT_NAME'] = $basePath . '/' . $routePage;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    $_SERVER['SCRIPT_FILENAME'] = $coreDir . '/' . $routePage;
    require $coreDir . '/' . $routePage;
    exit;
}

if ($path === '/' || $path === '/index.php') {
    $runIndex();
}

if (str_ends_with($path, '.php')) {
    if (!in_array($path, $allowedPages, true) || !is_file($coreDir . '/' . substr($path, 1))) {
        $notFound();
    }
    $_SERVER['SCRIPT_NAME'] = $basePath . $path;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    $_SERVER['SCRIPT_FILENAME'] = $coreDir . '/' . substr($path, 1);
    require $coreDir . '/' . substr($path, 1);
    exit;
}

$relative = ltrim(str_replace('\\', '/', $path), '/');
// The toast files are served through the vendor/aurora-toasts link, whose
// target is outside this folder. Only these exact names may pass.
$toastFile = preg_match('#^vendor/aurora-toasts/(?:auroratoasts|aurora-toastr)\.(?:mjs|js|css)$#', $relative) === 1;
$target = realpath($root . '/' . $relative);
if ($target === false || !is_file($target)
    || (!$toastFile && !str_starts_with($target, $root . DIRECTORY_SEPARATOR))) {
    $notFound();
}
if (str_starts_with($relative, 'uploads/login/')
    || str_starts_with($relative, 'backups/')
    || preg_match('#(^|/)\.#', $relative)
    || str_starts_with($relative, 'updates/')
    || str_starts_with($relative, 'core/')
    || str_starts_with($relative, 'lib/')
    || str_starts_with($relative, 'bin/')
    || (str_starts_with($relative, 'tests/') && getenv('FARM_ALLOW_TESTS') !== '1')
    || str_starts_with($relative, '.git/')
    || preg_match('/^config(\.local|\.example)?\.php$/i', $relative)
    || preg_match('/^schema\.(sql|php)$/i', $relative)
) {
    $notFound();
}

$gated = false;
if (getenv('FARM_ALLOW_TESTS') !== '1' && !in_array($relative, $publicStatic, true)) {
    $config = FarmRuntime::loadConfig();
    $mode = strtolower(trim((string) ($config['auth']['mode'] ?? 'login')));
    $gated = in_array($mode, ['login', 'cms'], true);
    if ($gated) {
        if (!FarmRuntime::isInstalled($config)) {
            header('Location: ' . $basePath . '/install', true, 302);
            exit;
        }
        try {
            require_once $root . '/lib/FarmAccounts.php';
            require_once $root . '/lib/FarmAccess.php';
            $pdo = FarmRuntime::connect($config);
            $prefix = (string) ($config['prefix'] ?? 'farm_');
            $accounts = new FarmAccounts($pdo, $prefix, $config);
            $access = new FarmAccess($config, $accounts);
            $access->start();
            if ($access->user() === null) {
                $query = $access->expiredReason() !== '' ? '?expired=1' : '';
                header('Location: ' . $basePath . '/login' . $query, true, 302);
                exit;
            }
        } catch (Throwable) {
            header('Location: ' . $basePath . '/login', true, 302);
            exit;
        }
    } elseif (!FarmRuntime::hasLocalConfig() && !FarmRuntime::isInstalled($config)) {
        header('Location: ' . $basePath . '/install', true, 302);
        exit;
    }
}

$types = [
    'js' => 'text/javascript; charset=utf-8',
    'mjs' => 'text/javascript; charset=utf-8',
    'css' => 'text/css; charset=utf-8',
    'svg' => 'image/svg+xml',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'webp' => 'image/webp',
    'gif' => 'image/gif',
    'ico' => 'image/x-icon',
    'json' => 'application/json; charset=utf-8',
    'webmanifest' => 'application/manifest+json; charset=utf-8',
    'txt' => 'text/plain; charset=utf-8',
    'html' => 'text/html; charset=utf-8',
    'map' => 'application/json; charset=utf-8',
    'woff2' => 'font/woff2',
    'woff' => 'font/woff',
    'ttf' => 'font/ttf',
    'wasm' => 'application/wasm',
    'pdf' => 'application/pdf',
];
$extension = strtolower(pathinfo($target, PATHINFO_EXTENSION));
$contentType = $relative === 'LICENSE' ? 'text/plain; charset=utf-8' : ($types[$extension] ?? 'application/octet-stream');
header('Content-Type: ' . $contentType);
header('Content-Length: ' . filesize($target));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: ' . ($gated ? 'private, max-age=300' : 'public, max-age=300'));
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    exit;
}
readfile($target);
exit;
