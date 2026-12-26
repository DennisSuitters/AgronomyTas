<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/FarmRuntime.php';
require_once dirname(__DIR__) . '/lib/FarmPage.php';

$config = FarmRuntime::loadConfig();
FarmRuntime::requireInstalled('install');
[, , $access] = FarmRuntime::openApp($config);
$user = FarmRuntime::requireLogin($access);
$base = FarmRuntime::baseUrl($config);
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if (($user['role'] ?? '') !== 'manager' && $isPost) {
    http_response_code(403);
    FarmPage::begin('Settings', $user, ['base' => $base]);
    FarmPage::alert('error', 'Only a manager can change site settings.');
    echo '<section class="page-card"><p><a href="' . FarmPage::escape($base) . 'account">Back to settings</a></p></section>';
    FarmPage::end();
    exit;
}

header('Location: ' . $base . 'account#site-settings', true, $isPost ? 303 : 302);
exit;
