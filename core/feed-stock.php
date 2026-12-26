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

FarmPage::begin('Feed stock', $user, ['base' => $base]);
FarmPage::editorMount(
    'feed-stock',
    'Feed stock',
    'Track feed with type, batch, quantity, low stock level and best before date.'
);
FarmPage::end();
