<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/FarmRuntime.php';
require_once dirname(__DIR__) . '/lib/FarmPage.php';

$config = FarmRuntime::loadConfig();
FarmRuntime::requireInstalled('install');
$mode = strtolower(trim((string) ($config['auth']['mode'] ?? 'login')));
$user = null;
if ($mode === 'login' || $mode === 'cms') {
    [$store, $accounts, $access, $pdo] = FarmRuntime::openApp($config);
    $user = FarmRuntime::requireLogin($access);
}
$base = FarmRuntime::baseUrl($config);

FarmPage::begin('Photos', $user, ['base' => $base]);
FarmPage::editorMount(
    'photos',
    'Photos',
    'Browse all farm photos, filter by type, item or caption, and remove selected photos across items.'
);
FarmPage::end();
