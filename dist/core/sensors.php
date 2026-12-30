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

FarmPage::begin('Sensors', $user, ['base' => $base]);
FarmPage::editorMount(
    'sensors',
    'Sensors',
    'See the latest sensor readings and open alerts for registered devices. Send readings through the API with a write token.'
);
FarmPage::end();
