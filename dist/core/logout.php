<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/FarmRuntime.php';
require_once dirname(__DIR__) . '/lib/FarmPage.php';

$config = FarmRuntime::loadConfig();
if (!FarmRuntime::isInstalled($config)) {
    header('Location: ' . FarmRuntime::baseUrl($config) . 'install', true, 302);
    exit;
}
[$store, $accounts, $access, $pdo] = FarmRuntime::openApp($config);
$ip = FarmRuntime::clientIp();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $user = $access->user();
    if ($user === null) {
        header('Location: ' . FarmRuntime::baseUrl($config) . 'login', true, 302);
        exit;
    }
    FarmPage::begin('Sign out', $user, ['base' => FarmRuntime::baseUrl($config)]);
    ?>
    <section class="page-card">
        <h1>Sign out</h1>
        <p>Sign out of this browser?</p>
        <form method="post" action="<?= FarmRuntime::baseUrl($config) ?>logout" class="actions">
            <?= FarmPage::csrfField() ?>
            <button type="submit" class="btn">Sign out</button>
            <a href="<?= FarmRuntime::baseUrl($config) ?>">Stay signed in</a>
        </form>
    </section>
    <?php
    FarmPage::end();
    exit;
}

if (!FarmPage::verifyCsrf()) {
    http_response_code(400);
    FarmPage::begin('Sign out', $access->user(), ['base' => FarmRuntime::baseUrl($config)]);
    FarmPage::alert('error', 'The form expired. Reload the page and try again.');
    FarmPage::end();
    exit;
}

$current = $access->user();
$key = $access->sessionKey();
if ($key !== '') {
    $store->revokeSessionByKey($key);
}
$access->logout();
$store->audit((string) ($current['username'] ?? ''), 'logout', 'Signed out', 0, $ip);
header('Location: ' . FarmRuntime::baseUrl($config) . 'login?logged_out=1', true, 303);
exit;
