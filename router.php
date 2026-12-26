<?php
declare(strict_types=1);

/*
 * Router for the PHP built-in server and static-file gate for the app.
 * Run: php -S 127.0.0.1:8790 router.php
 *
 * Clean URLs such as /login, /users/5 and /docs/map match the Apache
 * mod_rewrite rules in .htaccess. In login and CMS mode, an unsigned visitor
 * cannot fetch the editor scripts, styles, icons, uploads, offline worker or
 * other static files. The visitor is sent to the sign-in page instead.
 * Open mode keeps serving files as before.
 */

require_once __DIR__ . '/lib/FarmRuntime.php';

$builtIn = PHP_SAPI === 'cli-server';
if ($builtIn) {
    // Pages can tell that clean URL routes are active on the built-in server.
    $_SERVER['FARM_ROUTED'] = '1';
}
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

$root = realpath(__DIR__);
$docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
$basePath = '';
if ($docRoot !== false && $root !== false && str_starts_with($root, $docRoot)) {
    $relativeRoot = trim(str_replace('\\', '/', substr($root, strlen($docRoot))), '/');
    if ($relativeRoot !== '') {
        $basePath = '/' . $relativeRoot;
    }
}
if ($root === false) {
    http_response_code(500);
    exit;
}

$allowedPages = [
    '/index.php', '/login.php', '/logout.php', '/install.php', '/account.php',
    '/forgot-password.php', '/reset-password.php', '/admin-users.php',
    '/admin-user.php', '/admin-features.php', '/reports.php', '/rainfall.php', '/photos.php', '/api.php', '/login-background.php',
    '/docs.php',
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
    '/rainfall' => 'rainfall.php',
    '/photos' => 'photos.php',
    '/docs' => 'docs.php',
    '/api' => 'api.php',
];

/* Friendly 404 page for unknown routes, missing pages and private paths. */
$notFound = static function () use ($basePath): never {
    http_response_code(404);
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
    }
    require_once __DIR__ . '/lib/FarmPage.php';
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
    '/rainfall.php' => '/rainfall',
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

/* Clean URL routes (the Apache mod_rewrite rules do the same for Apache). */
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
    $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/' . $routePage;
    require __DIR__ . '/' . $routePage;
    exit;
}

if ($path === '/') {
    require __DIR__ . '/index.php';
    exit;
}

if (str_ends_with($path, '.php')) {
    if (!in_array($path, $allowedPages, true) || !is_file(__DIR__ . $path)) {
        $notFound();
    }
    if ($builtIn) {
        return false;
    }
    $notFound();
}

$relative = ltrim(str_replace('\\', '/', $path), '/');
// The toast files are served through the vendor/aurora-toasts link, whose
// target is outside this folder. Only these exact names may pass.
$toastFile = preg_match('#^vendor/aurora-toasts/(?:auroratoasts|aurora-toastr)\.(?:mjs|js|css)$#', $relative) === 1;
$target = realpath(__DIR__ . '/' . $relative);
if ($target === false || !is_file($target)
    || (!$toastFile && !str_starts_with($target, $root . DIRECTORY_SEPARATOR))) {
    $notFound();
}
if (str_starts_with($relative, 'uploads/login/')
    || str_starts_with($relative, 'updates/')
    || str_starts_with($relative, 'lib/')
    || str_starts_with($relative, 'bin/')
    || str_starts_with($relative, 'tests/')
    || str_starts_with($relative, '.git/')
    || preg_match('/^config(\.local|\.example)?\.php$/i', $relative)
    || preg_match('/^schema\.(sql|php)$/i', $relative)
) {
    $notFound();
}

$gated = false;
if (!in_array($relative, $publicStatic, true)) {
    $config = FarmRuntime::loadConfig();
    $mode = strtolower(trim((string) ($config['auth']['mode'] ?? 'login')));
    $gated = in_array($mode, ['login', 'cms'], true);
    if ($gated) {
        if (!FarmRuntime::isInstalled($config)) {
            header('Location: ' . $basePath . '/install', true, 302);
            exit;
        }
        try {
            require_once __DIR__ . '/lib/FarmAccounts.php';
            require_once __DIR__ . '/lib/FarmAccess.php';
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
