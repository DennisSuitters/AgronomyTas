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

FarmPage::begin('Reports', $user, ['base' => $base]);
FarmPage::editorMount(
    'reports',
    'Reports',
    'Treatment register, herd report, medicine use, harvest yield, rainfall chart, grazing plan, weights, sale-ready list, eID movement and clearance report, QR labels, farm map pack, scouting issues, data checks and audit report.'
);
FarmPage::end();
