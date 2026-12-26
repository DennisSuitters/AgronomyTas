<?php
declare(strict_types=1);

/*
 * Public endpoint for the login page background image.
 * The image is stored outside the direct static paths. Login and install stay
 * public, so this small endpoint serves only the one image set by a manager.
 */

require_once dirname(__DIR__) . '/lib/FarmRuntime.php';
require_once dirname(__DIR__) . '/lib/FarmStore.php';

$config = FarmRuntime::loadConfig();
try {
    $pdo = FarmRuntime::connect($config);
    $prefix = (string) ($config['prefix'] ?? 'farm_');
    $store = new FarmStore($pdo, $prefix, $config);
    $background = $store->loginBackground();
} catch (Throwable) {
    $background = null;
}

if ($background === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo 'No login page background is set.';
    exit;
}
$path = (string) $background['path'];
$mime = (string) $background['mime'];
$size = @filesize($path);
$mtime = @filemtime($path);
if ($size === false || $mtime === false) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit;
}
$etag = '"' . sha1((string) $background['file'] . '|' . $size . '|' . $mtime) . '"';
$lastModified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';
$ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
$ifModifiedSince = strtotime((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
$notModified = ($ifNoneMatch !== '' && in_array($etag, array_map('trim', explode(',', $ifNoneMatch)), true))
    || ($ifNoneMatch === '' && $ifModifiedSince !== false && $ifModifiedSince >= $mtime);
header('ETag: ' . $etag);
header('Last-Modified: ' . $lastModified);
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
if ($notModified) {
    http_response_code(304);
    exit;
}
header('Content-Type: ' . $mime);
header('Content-Length: ' . $size);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
    readfile($path);
}
