<?php
declare(strict_types=1);

/*
 * Real-server check for the standalone app.
 * Run: php tests/standalone-check.php
 *
 * It makes a temporary database, web folder and PHP server, then checks:
 * - install fallback, server checks and the JavaScript warning
 * - first administrator install and SQL password hash
 * - login page, logout and protected editor page and files
 * - settings page (theme, login background image)
 * - manager users pages (list, create, disable, enable)
 * - manager feature switches and API/editor blocking
 * - email two-factor sign-in
 * - password reset link, one-time token and session revoke
 *
 * It never opens the farm database and removes everything it made.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

require_once dirname(__DIR__) . '/lib/password_compat.php';
require_once dirname(__DIR__) . '/lib/FarmAccounts.php';
require_once dirname(__DIR__) . '/lib/FarmPage.php';
require_once dirname(__DIR__) . '/lib/FarmUpdater.php';

$config = require dirname(__DIR__) . '/core/config.php';
$dsn = (string) ($config['dsn'] ?? '');
$prefix = (string) ($config['prefix'] ?? 'farm_');
preg_match('/dbname=([^;]+)/', $dsn, $match);
$farmDb = $match[1] ?? '';
$serverDsn = trim((string) preg_replace('/dbname=[^;]*;?/', '', $dsn), ';');
$root = dirname(__DIR__);
$suffix = bin2hex(random_bytes(4));
$tempDb = 'farm_standalone_check_' . $suffix;
$tempRoot = sys_get_temp_dir() . '/farm-standalone-check-' . $suffix;
$mailLog = $tempRoot . '/mail.log';
$serverLog = $tempRoot . '/server.log';
$tempDsn = preg_match('/dbname=/', $dsn)
    ? (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $tempDb, $dsn)
    : rtrim($dsn, ';') . ';dbname=' . $tempDb;
$pdo = null;
$proc = null;

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' :: ' . $detail);
};
$headerValue = static function (string $headers, string $name): string {
    return preg_match('/^' . preg_quote($name, '/') . ':\s*(.*)$/mi', $headers, $m) ? trim($m[1]) : '';
};
$csrfFrom = static function (string $html): string {
    return preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $html, $m) ? $m[1] : '';
};
    $readyRequirements = [
        ['key' => 'php', 'label' => 'PHP 8.0 or newer', 'ok' => true, 'required' => true, 'detail' => 'PHP 8.3.6'],
        ['key' => 'mail', 'label' => 'Email sending (mail) for password resets and sign-in codes', 'ok' => true, 'required' => false, 'detail' => 'Ready'],
    ];
    $missingRequirements = [
        $readyRequirements[0],
        ['key' => 'pdo_mysql', 'label' => 'PDO MySQL driver (pdo_mysql)', 'ok' => false, 'required' => true, 'detail' => 'Missing'],
    ];
    $optionalRequirements = [
        $readyRequirements[0],
        ['key' => 'mail', 'label' => 'Email sending (mail) for password resets and sign-in codes', 'ok' => false, 'required' => false, 'detail' => 'Missing: password resets and email codes cannot send mail'],
    ];
    ob_start();
    FarmPage::requirementsBox($readyRequirements);
    $readyBox = (string) ob_get_clean();
    ob_start();
    FarmPage::requirementsBox($missingRequirements);
    $missingBox = (string) ob_get_clean();
    ob_start();
    FarmPage::requirementsBox($optionalRequirements);
    $optionalBox = (string) ob_get_clean();
    $check(
        'login server check appears only when a requirement is not met',
        $readyBox === ''
            && str_contains($missingBox, 'Server check')
            && str_contains($missingBox, 'PDO MySQL driver (pdo_mysql)')
            && !str_contains($missingBox, 'check-pass')
            && str_contains($optionalBox, 'Server check')
            && str_contains($optionalBox, 'Email sending (mail)')
            && !str_contains($optionalBox, 'check-pass'),
        'ready ' . strlen($readyBox) . ' fail ' . strlen($missingBox) . ' note ' . strlen($optionalBox),
    );
    $removeDir = static function (string $dir) use (&$removeDir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            $removeDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
};

try {
    if (!mkdir($tempRoot . '/lib', 0777, true) && !is_dir($tempRoot . '/lib')) {
        throw new RuntimeException('Could not make the temporary app folder.');
    }
    if (!mkdir($tempRoot . '/core', 0777, true) && !is_dir($tempRoot . '/core')) {
        throw new RuntimeException('Could not make the temporary core folder.');
    }
    foreach (['index.php', 'VERSION', 'LICENSE'] as $file) {
        if (!copy($root . '/' . $file, $tempRoot . '/' . $file)) {
            throw new RuntimeException('Could not copy ' . $file);
        }
    }
    $pageFiles = [
        'api.php', 'config.php', 'login.php', 'logout.php', 'install.php',
        'account.php', 'forgot-password.php', 'reset-password.php', 'login-background.php',
        'admin-users.php', 'admin-user.php', 'admin-features.php', 'reports.php', 'chemical-stock.php', 'feed-stock.php', 'soil.php', 'rainfall.php', 'plant-settings.php', 'photos.php', 'docs.php', 'router.php',
    ];
    foreach ($pageFiles as $file) {
        if (!copy($root . '/core/' . $file, $tempRoot . '/core/' . $file)) {
            throw new RuntimeException('Could not copy core/' . $file);
        }
    }
    $rootPhp = array_values(preg_grep('/\.php$/', scandir($tempRoot) ?: []));
    if ($rootPhp !== ['index.php']) {
        throw new RuntimeException('Only index.php may be a PHP file in the app root.');
    }
    if (!copy($root . '/manifest.webmanifest', $tempRoot . '/manifest.webmanifest')) {
        throw new RuntimeException('Could not copy manifest.webmanifest');
    }
    foreach (['assets/editor.js', 'assets/style.css', 'assets/logo.svg', 'assets/icon-192.png', 'assets/icon-512.png', 'assets/icon-maskable-512.png', 'assets/apple-touch-icon.png', 'vendor/aurorabox.min.js', 'vendor/aurorabox.min.css'] as $asset) {
        $assetDir = dirname($tempRoot . '/' . $asset);
        if (!is_dir($assetDir) && !mkdir($assetDir, 0777, true) && !is_dir($assetDir)) {
            throw new RuntimeException('Could not make the temporary asset folder.');
        }
        if (!copy($root . '/' . $asset, $tempRoot . '/' . $asset)) {
            throw new RuntimeException('Could not copy ' . $asset);
        }
    }
    if (!is_dir($tempRoot . '/uploads/login') && !mkdir($tempRoot . '/uploads/login', 0777, true)) {
        throw new RuntimeException('Could not make the upload folder.');
    }
    if (!copy($root . '/uploads/login/.htaccess', $tempRoot . '/uploads/login/.htaccess')) {
        throw new RuntimeException('Could not copy the login upload guard.');
    }
    foreach ([
        'FarmStore.php', 'FarmApi.php', 'FarmAccess.php', 'FarmAccounts.php',
        'FarmMail.php', 'FarmRuntime.php', 'FarmPage.php', 'FarmUpdater.php', 'geometry.php', 'password_compat.php',
    ] as $file) {
        if (!copy($root . '/lib/' . $file, $tempRoot . '/lib/' . $file)) {
            throw new RuntimeException('Could not copy lib/' . $file);
        }
    }

    /* GitHub release check and dist/ archive apply. */
    $updateApp = $tempRoot . '/updater-app';
    foreach (['core', 'lib', 'uploads', 'backups'] as $dir) {
        if (!mkdir($updateApp . '/' . $dir, 0777, true) && !is_dir($updateApp . '/' . $dir)) {
            throw new RuntimeException('Could not make the updater test folder.');
        }
    }
    file_put_contents($updateApp . '/VERSION', "1.0.0\n");
    file_put_contents($updateApp . '/index.php', "old index\n");
    file_put_contents($updateApp . '/lib/FarmStore.php', "old store\n");
    file_put_contents($updateApp . '/core/config.local.php', "local config\n");
    file_put_contents($updateApp . '/uploads/keep.txt', "keep upload\n");
    file_put_contents($updateApp . '/backups/keep.txt', "keep backup\n");
    $signKeyPair = sodium_crypto_sign_keypair();
    $signPublic = base64_encode(sodium_crypto_sign_publickey($signKeyPair));
    $signSecret = sodium_crypto_sign_secretkey($signKeyPair);
    $signedDist = static function (array $files, string $top = 'dist') use ($signSecret): array {
        ksort($files, SORT_STRING);
        $manifest = '';
        foreach ($files as $path => $content) {
            $manifest .= hash('sha256', $content) . '  ' . $path . "\n";
        }
        $result = [];
        foreach ($files as $path => $content) {
            $result[$top . '/' . $path] = $content;
        }
        $result[$top . '/SHA256SUMS'] = $manifest;
        $result[$top . '/SHA256SUMS.sig'] = base64_encode(sodium_crypto_sign_detached($manifest, $signSecret)) . "\n";
        return $result;
    };
    $updatesLeftover = static function (string $app): array {
        return array_values(array_filter(scandir($app . '/updates') ?: [], static fn (string $name): bool =>
            !in_array($name, ['.', '..', '.htaccess', 'installed-files.json'], true)
            && !str_starts_with($name, 'backup-')));
    };
    $updater = new FarmUpdater($updateApp, FarmUpdater::REPOSITORY, $signPublic);
    $newerRelease = $updater->releaseStatus([
        'tag_name' => 'v1.2.0',
        'html_url' => 'https://github.com/DennisSuitters/AgronomyTas/releases/tag/v1.2.0',
    ]);
    $sameRelease = $updater->releaseStatus(['tag_name' => 'v1.0.0']);
    $check(
        'the update check compares the latest GitHub release with the installed version',
        $newerRelease['current'] === '1.0.0' && $newerRelease['latest'] === '1.2.0'
            && $newerRelease['update_available'] === true
            && str_contains($newerRelease['url'], '/releases/tag/v1.2.0')
            && $sameRelease['update_available'] === false
            && $sameRelease['url'] === $updater->releasesUrl(),
        json_encode([$newerRelease, $sameRelease]),
    );
    mkdir($updateApp . '/updates', 0777, true);
    $package = $updateApp . '/updates/release.zip';
    $zip = new ZipArchive();
    $zip->open($package, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $releaseFiles = [
        'VERSION' => "1.2.0\n",
        'index.php' => "new index\n",
        'core/api.php' => "new api\n",
        'core/config.php' => "new config\n",
        'core/router.php' => "new router\n",
        'farm-editor.js' => "new js\n",
        'farm-editor.css' => "new css\n",
        'lib/FarmStore.php' => "new store\n",
        'core/config.local.php' => "bad local\n",
    ];
    foreach ($signedDist($releaseFiles, 'AgronomyTas-1.2.0/dist') as $path => $content) {
        $zip->addFromString($path, $content);
    }
    $zip->close();
    $upgrade = $updater->installArchive($package);
    $leftover = $updatesLeftover($updateApp);
    $firstBackup = glob($updateApp . '/updates/backup-*' . '/files/index.php') ?: [];
    $check(
        'an update archive copies dist files over the app, keeps local data and removes the package',
        $upgrade === ['from' => '1.0.0', 'to' => '1.2.0']
            && file_get_contents($updateApp . '/VERSION') === "1.2.0\n"
            && file_get_contents($updateApp . '/index.php') === "new index\n"
            && file_get_contents($updateApp . '/lib/FarmStore.php') === "new store\n"
            && file_get_contents($updateApp . '/core/api.php') === "new api\n"
            && file_get_contents($updateApp . '/core/config.local.php') === "local config\n"
            && file_get_contents($updateApp . '/uploads/keep.txt') === "keep upload\n"
            && file_get_contents($updateApp . '/backups/keep.txt') === "keep backup\n"
            && !file_exists($package) && $leftover === []
            && count($firstBackup) === 1
            && file_get_contents($firstBackup[0]) === "old index\n"
            && is_file($updateApp . '/updates/installed-files.json')
            && str_contains((string) file_get_contents($updateApp . '/updates/.htaccess'), 'Require all denied'),
        json_encode([$upgrade, $leftover, $firstBackup]),
    );
    $badPackage = $updateApp . '/updates/bad.zip';
    $zip->open($badPackage, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('notes.txt', 'no dist folder');
    $zip->close();
    $badUpdateRefused = false;
    try {
        $updater->installArchive($badPackage);
    } catch (RuntimeException $error) {
        $badUpdateRefused = str_contains($error->getMessage(), 'dist folder');
    }
    $check(
        'an update archive without dist/ is refused and removed',
        $badUpdateRefused && !file_exists($badPackage)
            && file_get_contents($updateApp . '/index.php') === "new index\n"
            && file_get_contents($updateApp . '/VERSION') === "1.2.0\n",
        'refused ' . (string) $badUpdateRefused,
    );
    $unsignedPackage = $updateApp . '/updates/unsigned.zip';
    $zip->open($unsignedPackage, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($releaseFiles as $path => $content) {
        $zip->addFromString('AgronomyTas-1.2.0/dist/' . $path, $content);
    }
    $zip->close();
    $unsignedRefused = false;
    try {
        $updater->installArchive($unsignedPackage);
    } catch (RuntimeException $error) {
        $unsignedRefused = str_contains($error->getMessage(), 'not signed');
    }
    // A valid signature for the original files must not accept a changed file.
    $tamperedPackage = $updateApp . '/updates/tampered.zip';
    $zip->open($tamperedPackage, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $signedOriginal = $signedDist($releaseFiles, 'AgronomyTas-1.2.0/dist');
    foreach ($signedOriginal as $path => $content) {
        if ($path === 'AgronomyTas-1.2.0/dist/index.php') {
            $content = "evil index\n";
        }
        if ($path === 'AgronomyTas-1.2.0/dist/SHA256SUMS') {
            $content = str_replace(hash('sha256', "new index\n"), hash('sha256', "evil index\n"), $content);
        }
        $zip->addFromString($path, $content);
    }
    $zip->close();
    $tamperedRefused = false;
    try {
        $updater->installArchive($tamperedPackage);
    } catch (RuntimeException $error) {
        $tamperedRefused = str_contains($error->getMessage(), 'signature');
    }
    $check(
        'unsigned and tampered update archives are refused when an update public key is set',
        $unsignedRefused && $tamperedRefused
            && file_get_contents($updateApp . '/index.php') === "new index\n"
            && !file_exists($unsignedPackage) && !file_exists($tamperedPackage),
        'unsigned ' . (string) $unsignedRefused . ' tampered ' . (string) $tamperedRefused,
    );
    // Without an update public key, a plain GitHub release ZIP updates the app.
    $plainPackage = $updateApp . '/updates/plain.zip';
    $zip->open($plainPackage, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach (array_merge($releaseFiles, ['VERSION' => "1.3.0\n"]) as $path => $content) {
        $zip->addFromString('AgronomyTas-1.3.0/dist/' . $path, $content);
    }
    $zip->close();
    $plainUpgrade = (new FarmUpdater($updateApp))->installArchive($plainPackage);
    $check(
        'an unsigned update archive installs when no update public key is set',
        $plainUpgrade === ['from' => '1.2.0', 'to' => '1.3.0']
            && file_get_contents($updateApp . '/VERSION') === "1.3.0\n"
            && file_get_contents($updateApp . '/index.php') === "new index\n"
            && file_get_contents($updateApp . '/core/config.local.php') === "local config\n"
            && !file_exists($plainPackage),
        json_encode($plainUpgrade),
    );
    // The updater downloads the latest GitHub release ZIP and applies it.
    $fakeGithub = $tempRoot . '/fake-github';
    if (!mkdir($fakeGithub . '/downloads', 0777, true) && !is_dir($fakeGithub . '/downloads')) {
        throw new RuntimeException('Could not make the fake GitHub folder.');
    }
    $makeZip = static function (string $file, array $files) use ($zip): void {
        $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $path => $content) {
            $zip->addFromString('dist/' . $path, $content);
        }
        $zip->close();
    };
    $makeZip($fakeGithub . '/downloads/AgronomyTas-v1.4.0.zip',
        array_merge($releaseFiles, ['VERSION' => "1.4.0\n", 'index.php' => "downloaded index\n", 'extra/old.txt' => "old only\n"]));
    $makeZip($fakeGithub . '/downloads/AgronomyTas-v1.6.0.zip',
        array_merge($releaseFiles, ['VERSION' => "1.6.0\n", 'index.php' => "fallback index\n"]));
    $fakeSocket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$fakeSocket) {
        throw new RuntimeException('Could not find a free port for the fake GitHub server: ' . $errstr);
    }
    $fakeAddress = (string) stream_socket_get_name($fakeSocket, false);
    fclose($fakeSocket);
    $fakePort = (int) substr($fakeAddress, strrpos($fakeAddress, ':') + 1);
    $fakeRouter = $fakeGithub . '/router.php';
    file_put_contents($fakeRouter, <<<'PHP'
<?php
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/repos/DennisSuitters/AgronomyTas/releases/latest') {
    header('Content-Type: application/json');
    readfile(__DIR__ . '/latest.json');
    exit;
}
if (str_starts_with($path, '/download/')) {
    $file = __DIR__ . '/downloads/' . basename($path);
    if (is_file($file)) {
        header('Content-Type: application/zip');
        readfile($file);
        exit;
    }
}
http_response_code(404);
PHP);
    $fakeLog = $fakeGithub . '/server.log';
    $fakeProc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $fakePort, $fakeRouter],
        [0 => ['pipe', 'r'], 1 => ['file', $fakeLog, 'a'], 2 => ['file', $fakeLog, 'a']],
        $fakePipes,
        $fakeGithub
    );
    if (!is_resource($fakeProc)) {
        throw new RuntimeException('Could not start the fake GitHub server.');
    }
    if (isset($fakePipes[0]) && is_resource($fakePipes[0])) {
        fclose($fakePipes[0]);
    }
    $fakeReady = false;
    for ($attempt = 0; $attempt < 100; $attempt += 1) {
        $probe = @fsockopen('127.0.0.1', $fakePort, $errno, $errstr, 1);
        if (is_resource($probe)) {
            fclose($probe);
            $fakeReady = true;
            break;
        }
        usleep(100000);
    }
    if (!$fakeReady) {
        @proc_terminate($fakeProc, 15);
        @proc_close($fakeProc);
        throw new RuntimeException('The fake GitHub server did not start. ' . @file_get_contents($fakeLog));
    }
    $setLatest = static function (string $tag, ?string $assetName, ?string $downloadUrl) use ($fakeGithub): void {
        $assets = [];
        if ($assetName !== null && $downloadUrl !== null) {
            $assets[] = ['name' => $assetName, 'browser_download_url' => $downloadUrl];
        }
        file_put_contents($fakeGithub . '/latest.json', json_encode([
            'tag_name' => $tag,
            'html_url' => 'https://github.com/DennisSuitters/AgronomyTas/releases/tag/' . $tag,
            'assets' => $assets,
        ]));
    };
    $fakeBase = 'http://127.0.0.1:' . $fakePort;
    $setLatest('v1.4.0', 'AgronomyTas-v1.4.0.zip', $fakeBase . '/download/AgronomyTas-v1.4.0.zip');
    $autoUpdater = new FarmUpdater($updateApp, FarmUpdater::REPOSITORY, null, $fakeBase);
    $autoUpgrade = $autoUpdater->installLatest();
    $autoLeftover = $updatesLeftover($updateApp);
    $autoOk = $autoUpgrade === ['from' => '1.3.0', 'to' => '1.4.0']
        && file_get_contents($updateApp . '/VERSION') === "1.4.0\n"
        && file_get_contents($updateApp . '/index.php') === "downloaded index\n"
        && file_get_contents($updateApp . '/core/config.local.php') === "local config\n"
        && file_get_contents($updateApp . '/extra/old.txt') === "old only\n"
        && $autoLeftover === [];
    $upToDateMessage = '';
    try {
        $autoUpdater->installLatest();
    } catch (RuntimeException $error) {
        $upToDateMessage = $error->getMessage();
    }
    $failure = static function (FarmUpdater $target): string {
        try {
            $target->installLatest();
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
        return '';
    };
    $setLatest('v1.7.0', null, null);
    $noAssetMessage = $failure($autoUpdater);
    $setLatest('v1.7.0', 'AgronomyTas-v1.7.0.zip', 'https://example.com/AgronomyTas-v1.7.0.zip');
    $badLinkMessage = $failure($autoUpdater);
    $setLatest('v1.7.0', 'AgronomyTas-v1.7.0.zip', $fakeBase . '/missing.zip');
    $badStatusMessage = $failure($autoUpdater);
    $setLatest('v1.7.0', 'AgronomyTas-v1.7.0.zip', $fakeBase . '/download/AgronomyTas-v1.6.0.zip');
    $mismatchMessage = $failure($autoUpdater);
    $smallLimit = new FarmUpdater($updateApp, FarmUpdater::REPOSITORY, null, $fakeBase, 10);
    $tooLargeMessage = $failure($smallLimit);
    $check(
        'the updater downloads the latest release and reports up-to-date, missing asset, bad link, bad status, version mismatch and large files',
        $autoOk
            && str_contains($upToDateMessage, 'up to date')
            && str_contains($noAssetMessage, 'no ZIP archive')
            && str_contains($badLinkMessage, 'not a GitHub address')
            && str_contains($badStatusMessage, 'HTTP 404')
            && str_contains($mismatchMessage, 'does not match the GitHub release')
            && str_contains($tooLargeMessage, 'too large')
            && file_get_contents($updateApp . '/VERSION') === "1.4.0\n",
        json_encode([$autoUpgrade, $autoLeftover, $upToDateMessage, $noAssetMessage, $badLinkMessage, $badStatusMessage, $mismatchMessage, $tooLargeMessage]),
    );
    // A later release removes a file that the previous release shipped.
    $setLatest('v1.6.0', 'AgronomyTas-v1.6.0.zip', $fakeBase . '/download/AgronomyTas-v1.6.0.zip');
    $upgradeNext = $autoUpdater->installLatest();
    $check(
        'an update removes files from the previous release that are no longer shipped',
        $upgradeNext === ['from' => '1.4.0', 'to' => '1.6.0']
            && file_get_contents($updateApp . '/VERSION') === "1.6.0\n"
            && !file_exists($updateApp . '/extra/old.txt')
            && !is_dir($updateApp . '/extra')
            && file_get_contents($updateApp . '/core/config.local.php') === "local config\n",
        json_encode($upgradeNext),
    );
    // The download falls back to streams when PHP curl is not available.
    $fallbackApp = $tempRoot . '/fallback-app';
    foreach (['core', 'lib', 'uploads', 'backups', 'updates'] as $dir) {
        if (!mkdir($fallbackApp . '/' . $dir, 0777, true) && !is_dir($fallbackApp . '/' . $dir)) {
            throw new RuntimeException('Could not make the fallback test folder.');
        }
    }
    file_put_contents($fallbackApp . '/VERSION', "1.2.0\n");
    file_put_contents($fallbackApp . '/index.php', "old index\n");
    file_put_contents($fallbackApp . '/lib/FarmStore.php', "old store\n");
    file_put_contents($fallbackApp . '/core/config.local.php', "local config\n");
    $fallbackCode = 'require ' . var_export(dirname(__DIR__) . '/lib/FarmUpdater.php', true) . ';'
        . ' $u = new FarmUpdater(' . var_export($fallbackApp, true) . ', FarmUpdater::REPOSITORY, null, '
        . var_export($fakeBase, true) . ');'
        . ' echo json_encode($u->installLatest());';
    $fallbackProc = proc_open(
        [PHP_BINARY, '-d', 'disable_functions=curl_init', '-r', $fallbackCode],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $fallbackPipes
    );
    $fallbackOut = '';
    $fallbackErr = '';
    if (is_resource($fallbackProc)) {
        if (isset($fallbackPipes[0]) && is_resource($fallbackPipes[0])) {
            fclose($fallbackPipes[0]);
        }
        $fallbackOut = (string) stream_get_contents($fallbackPipes[1]);
        $fallbackErr = (string) stream_get_contents($fallbackPipes[2]);
        fclose($fallbackPipes[1]);
        fclose($fallbackPipes[2]);
        proc_close($fallbackProc);
    }
    $fallbackResult = json_decode($fallbackOut, true);
    $fallbackBackups = glob($fallbackApp . '/updates/backup-*' . '/files/index.php') ?: [];
    $check(
        'the updater downloads without PHP curl and keeps a backup of the replaced files',
        $fallbackResult === ['from' => '1.2.0', 'to' => '1.6.0']
            && file_get_contents($fallbackApp . '/VERSION') === "1.6.0\n"
            && file_get_contents($fallbackApp . '/index.php') === "fallback index\n"
            && file_get_contents($fallbackApp . '/core/config.local.php') === "local config\n"
            && !file_exists($fallbackApp . '/extra/old.txt')
            && count($fallbackBackups) === 1
            && file_get_contents($fallbackBackups[0]) === "old index\n"
            && is_file($fallbackApp . '/updates/installed-files.json'),
        json_encode([$fallbackResult, $fallbackOut, $fallbackErr]),
    );
    @proc_terminate($fakeProc, 15);
    @proc_close($fakeProc);
    $unsafePackage = $updateApp . '/updates/unsafe.zip';
    $zip->open($unsafePackage, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('../escape.txt', 'bad path');
    $zip->close();
    $unsafeRefused = false;
    try {
        $updater->installArchive($unsafePackage);
    } catch (RuntimeException $error) {
        $unsafeRefused = str_contains($error->getMessage(), 'unsafe file path');
    }
    $check(
        'an update archive with an unsafe path is refused and removed',
        $unsafeRefused && !file_exists($unsafePackage) && !file_exists($updateApp . '/escape.txt'),
        'refused ' . (string) $unsafeRefused,
    );
    $rollbackApp = $tempRoot . '/rollback-app';
    if (!mkdir($rollbackApp . '/core', 0777, true) || !mkdir($rollbackApp . '/lib', 0777, true)
        || !mkdir($rollbackApp . '/backups', 0777, true) || !mkdir($rollbackApp . '/updates', 0777, true)) {
        throw new RuntimeException('Could not make the rollback test folder.');
    }
    file_put_contents($rollbackApp . '/VERSION', "1.0.0\n");
    file_put_contents($rollbackApp . '/index.php', "old index\n");
    file_put_contents($rollbackApp . '/a.txt', "old a\n");
    file_put_contents($rollbackApp . '/lib/FarmStore.php', "old store\n");
    $rollbackPackage = $rollbackApp . '/updates/rollback.zip';
    $zip->open($rollbackPackage, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $rollbackFiles = [
        'VERSION' => "1.2.0\n",
        'a.txt' => "new a\n",
        'index.php' => "new index\n",
        'core/api.php' => "new api\n",
        'core/config.php' => "new config\n",
        'core/router.php' => "new router\n",
        'farm-editor.js' => "new js\n",
        'farm-editor.css' => "new css\n",
        'lib/FarmStore.php' => "new store\n",
        'lib/new.php' => "new file\n",
        'newdir/new.txt' => "new folder file\n",
        'backups' => "a file where a folder is\n",
    ];
    foreach ($signedDist($rollbackFiles) as $path => $content) {
        $zip->addFromString($path, $content);
    }
    $zip->close();
    $rollbackUpdater = new FarmUpdater($rollbackApp, FarmUpdater::REPOSITORY, $signPublic);
    $rollbackError = '';
    try {
        $rollbackUpdater->installArchive($rollbackPackage);
    } catch (RuntimeException $error) {
        $rollbackError = $error->getMessage();
    }
    $rollbackLeftover = $updatesLeftover($rollbackApp);
    $check(
        'a failed dist copy restores the previous files and removes new files',
        str_contains($rollbackError, 'Could not write the updated file: backups')
            && file_get_contents($rollbackApp . '/VERSION') === "1.0.0\n"
            && file_get_contents($rollbackApp . '/index.php') === "old index\n"
            && file_get_contents($rollbackApp . '/a.txt') === "old a\n"
            && file_get_contents($rollbackApp . '/lib/FarmStore.php') === "old store\n"
            && !file_exists($rollbackApp . '/lib/new.php')
            && !file_exists($rollbackApp . '/newdir')
            && !file_exists($rollbackPackage) && $rollbackLeftover === []
            && (glob($rollbackApp . '/updates/backup-*') ?: []) === []
            && !file_exists($rollbackApp . '/updates/installed-files.json'),
        json_encode([$rollbackError, $rollbackLeftover]),
    );

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$socket) {
        throw new RuntimeException('Could not find a free port: ' . $errstr);
    }
    $address = (string) stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr($address, strrpos($address, ':') + 1);
    if ($port <= 0) {
        throw new RuntimeException('Could not get a free port.');
    }

    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    $env['FARM_DSN'] = $tempDsn;
    $env['FARM_DB_USER'] = (string) $config['user'];
    $env['FARM_DB_PASSWORD'] = (string) $config['password'];
    $env['FARM_TABLE_PREFIX'] = $prefix;
    $env['FARM_MAIL_LOG'] = $mailLog;
    $env['FARM_LOGIN_BG_DIR'] = $tempRoot . '/uploads/login';
    $env['FARM_SESSION_NAME'] = 'farm_standalone_check_' . $suffix;
    unset($env['FARM_AUTH_MODE'], $env['FARM_SITE_URL'], $env['FARM_AUTH_USERS']);

    $proc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $tempRoot, $tempRoot . '/core/router.php'],
        [
            0 => ['pipe', 'r'],
            1 => ['file', $serverLog, 'a'],
            2 => ['file', $serverLog, 'a'],
        ],
        $pipes,
        $tempRoot,
        $env,
    );
    if (!is_resource($proc)) {
        throw new RuntimeException('Could not start the temporary PHP server.');
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }

    $base = 'http://127.0.0.1:' . $port;
    $ready = false;
    $context = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
    for ($attempt = 0; $attempt < 100; $attempt += 1) {
        $raw = @file_get_contents($base . '/install', false, $context);
        $httpStatus = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                $httpStatus = (int) $m[1];
                break;
            }
        }
        if ($raw !== false && $httpStatus > 0) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        throw new RuntimeException('The temporary PHP server did not start. ' . @file_get_contents($serverLog));
    }

    $cookies = [];
    $http = static function (string $who, string $method, string $path, ?array $form = null, array $headers = [], ?array $json = null) use ($base, &$cookies, $tempRoot): array {
        $ch = curl_init($base . $path);
        $cookie = $cookies[$who] ?? ($tempRoot . '/cookie-' . preg_replace('/[^a-z0-9_-]/i', '-', $who) . '.txt');
        $cookies[$who] = $cookie;
        $headerList = $headers;
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR => $cookie,
            CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_TIMEOUT => 15,
        ]);
        if ($json !== null) {
            $headerList[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_SLASHES));
        } elseif ($form !== null) {
            $hasFile = false;
            foreach ($form as $value) {
                if ($value instanceof CURLFile) {
                    $hasFile = true;
                    break;
                }
            }
            if ($hasFile) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $form);
            } else {
                $headerList[] = 'Content-Type: application/x-www-form-urlencoded';
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
            }
        }
        if ($headerList !== []) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headerList);
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $responseHeaders = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);
        $decoded = json_decode($body, true);
        return [
            'status' => $status,
            'headers' => $responseHeaders,
            'body' => $body,
            'json' => is_array($decoded) ? $decoded : null,
        ];
    };

    /* Fresh folder falls back to the installation page. */
    $r = $http('guest', 'GET', '/login');
    $check(
        'login page falls back to install before setup',
        $r['status'] === 302 && ltrim((string) parse_url($headerValue($r['headers'], 'Location'), PHP_URL_PATH), '/') === 'install',
        'status ' . $r['status'] . ' location ' . $headerValue($r['headers'], 'Location'),
    );
    $r = $http('guest', 'GET', '/index.php');
    $check(
        'editor page falls back to install before setup',
        $r['status'] === 302 && ltrim((string) parse_url($headerValue($r['headers'], 'Location'), PHP_URL_PATH), '/') === 'install',
        'status ' . $r['status'] . ' location ' . $headerValue($r['headers'], 'Location'),
    );
    $r = $http('guest', 'GET', '/assets/editor.js');
    $check(
        'static editor files stay closed before setup',
        $r['status'] === 302
            && parse_url($headerValue($r['headers'], 'Location'), PHP_URL_PATH) === '/install',
        'status ' . $r['status'] . ' location ' . $headerValue($r['headers'], 'Location'),
    );

    /* Install page checks PHP 8, functions and JavaScript. */
    $r = $http('guest', 'GET', '/install');
    $installBody = $r['body'];
    $check(
        'install page checks PHP 8 and required functions',
        $r['status'] === 200
            && str_contains($installBody, 'PHP 8.0 or newer')
            && str_contains($installBody, 'PDO MySQL driver')
            && str_contains($installBody, 'password_hash')
            && str_contains($installBody, 'Server check'),
        'status ' . $r['status'],
    );
    $check(
        'install page warns when JavaScript is off',
        str_contains($installBody, '<noscript') && str_contains($installBody, 'JavaScript is off'),
    );
    $check(
        'install page offers show-password, field error hooks and no demo hint',
        str_contains($installBody, 'data-show-password')
            && str_contains($installBody, 'aria-controls="install-db-password install-admin-password install-admin-password-confirm"')
            && stripos($installBody, 'demo') === false
            && str_contains($installBody, 'aria-describedby="form-error"') === false,
    );
    $installCsrf = $csrfFrom($installBody);
    $check('install page has a CSRF token', strlen($installCsrf) === 64);

    $badInstall = $http('guest', 'POST', '/install', [
        'csrf_token' => 'bad',
        'admin_username' => 'admin',
        'admin_email' => 'admin@example.test',
        'admin_password' => 'AdminPass123',
        'admin_password_confirm' => 'AdminPass123',
    ]);
    $check(
        'install form refuses a bad CSRF token',
        $badInstall['status'] === 400 && str_contains($badInstall['body'], 'form expired'),
        'status ' . $badInstall['status'],
    );

    $adminEmail = 'admin@example.test';
    $adminPassword = 'AdminPass123';
    $install = $http('guest', 'POST', '/install', [
        'csrf_token' => $installCsrf,
        'db_host' => '127.0.0.1',
        'db_port' => '3306',
        'db_name' => $tempDb,
        'db_user' => (string) $config['user'],
        'db_password' => (string) $config['password'],
        'db_prefix' => $prefix,
        'admin_username' => 'admin',
        'admin_name' => 'Farm Admin',
        'admin_email' => $adminEmail,
        'admin_password' => $adminPassword,
        'admin_password_confirm' => $adminPassword,
    ]);
    $check(
        'install creates the database, config.local.php and first administrator',
        $install['status'] === 303
            && parse_url($headerValue($install['headers'], 'Location'), PHP_URL_PATH) === '/login'
            && str_contains($headerValue($install['headers'], 'Location'), 'installed=1')
            && is_file($tempRoot . '/core/config.local.php'),
        'status ' . $install['status'] . ' location ' . $headerValue($install['headers'], 'Location'),
    );

    /* Editor files and sensitive paths stay closed before sign-in. */
    $r = $http('guest', 'GET', '/assets/editor.js');
    $check(
        'an unsigned request cannot fetch the editor script',
        $r['status'] === 302
            && parse_url($headerValue($r['headers'], 'Location'), PHP_URL_PATH) === '/login',
        'status ' . $r['status'] . ' location ' . $headerValue($r['headers'], 'Location'),
    );
    $r = $http('guest', 'GET', '/vendor/aurorabox.min.js');
    $check(
        'nested static paths send unsigned visitors to the main login page',
        $r['status'] === 302
            && parse_url($headerValue($r['headers'], 'Location'), PHP_URL_PATH) === '/login',
        'status ' . $r['status'] . ' location ' . $headerValue($r['headers'], 'Location'),
    );
    $r = $http('guest', 'GET', '/lib/FarmRuntime.php');
    $check('library PHP files are not served directly', $r['status'] === 404, 'status ' . $r['status']);
    $r = $http('guest', 'GET', '/config.local.php');
    $check('config PHP files are not served directly', $r['status'] === 404, 'status ' . $r['status']);
    $r = $http('guest', 'GET', '/core/config.local.php');
    $check('core files are not served directly', $r['status'] === 404, 'status ' . $r['status']);
    mkdir($tempRoot . '/updates', 0777, true);
    file_put_contents($tempRoot . '/updates/release.zip', 'private update package');
    $r = $http('guest', 'GET', '/updates/release.zip');
    $check('uploaded update packages are not served directly', $r['status'] === 404, 'status ' . $r['status']);
    unlink($tempRoot . '/updates/release.zip');
    $r = $http('guest', 'GET', '/');
    $check(
        'the site root sends an unsigned visitor to the login page',
        $r['status'] === 302 && ltrim((string) parse_url($headerValue($r['headers'], 'Location'), PHP_URL_PATH), '/') === 'login',
        'status ' . $r['status'] . ' location ' . $headerValue($r['headers'], 'Location'),
    );

    $pdo = new PDO($tempDsn, (string) $config['user'], (string) $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $adminRow = $pdo->query("SELECT * FROM `{$prefix}users` WHERE username = 'admin'")->fetch();
    $flagsCount = (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}feature_flags`")->fetchColumn();
    $localConfigText = (string) file_get_contents($tempRoot . '/core/config.local.php');
    $check(
        'the installed administrator is a manager in SQL with a password hash',
        is_array($adminRow)
            && $adminRow['role'] === 'manager'
            && (int) $adminRow['active'] === 1
            && $adminRow['password_hash'] !== $adminPassword
            && farm_password_verify($adminPassword, (string) $adminRow['password_hash'])
            && $flagsCount === count(FarmAccounts::FEATURES)
            && str_contains($localConfigText, "'mode' => 'login'"),
        is_array($adminRow) ? 'role ' . $adminRow['role'] . ' flags ' . $flagsCount : 'missing admin row',
    );

    /* Login page and protected editor. */
    $r = $http('admin', 'GET', '/login');
    $loginBody = $r['body'];
    $check(
        'login page hides the server check when ready and keeps the JavaScript warning',
        $r['status'] === 200
            && str_contains($loginBody, 'Sign in')
            && !str_contains($loginBody, 'Server check')
            && !str_contains($loginBody, 'PHP 8.0 or newer')
            && str_contains($loginBody, '<noscript')
            && str_contains($loginBody, 'JavaScript is off'),
        'status ' . $r['status'],
    );
    $loginFormPos = strpos($loginBody, 'aria-labelledby="login-title"');
    $loginCheckPos = strpos($loginBody, 'id="server-check-title"');
    $check(
        'login form is visible without a server check when requirements are met',
        $loginFormPos !== false && $loginCheckPos === false,
        'form ' . (string) $loginFormPos . ' check ' . (string) $loginCheckPos,
    );
    $check(
        'guest login page does not request the gated manifest',
        !str_contains($loginBody, '<link rel="manifest"'),
    );
    $check(
        'login page has no top title bar or docs navigation and uses the centered login layout',
        str_contains($loginBody, 'class="page-wrap login-page"')
            && !str_contains($loginBody, 'class="site-head"')
            && !str_contains($loginBody, 'class="brand-logo"')
            && preg_match('#<a href="[^"]*docs">#', $loginBody) === 0,
    );
    $logoPath = '(?:[^"]*\/)?assets\/logo\.svg';
    $check(
        'login page shows the logo and title beside it, the apple icon and the favicon',
        preg_match('/<div class="login-brand">\s*<img class="login-logo" src="' . $logoPath . '"[^>]*>\s*<span class="login-title">AgronomyTas<\/span>/', $loginBody) === 1
            && preg_match('/<link rel="icon" type="image\/svg\+xml" href="' . $logoPath . '">/', $loginBody) === 1
            && preg_match('/<link rel="apple-touch-icon" href="[^"]*assets\/apple-touch-icon\.png">/', $loginBody) === 1,
    );
    $check(
        'login page offers the show-password control with no docs link and no demo hint',
        stripos($loginBody, 'demo') === false
            && str_contains($loginBody, 'data-show-password')
            && str_contains($loginBody, 'id="login-password"')
            && !str_contains($loginBody, 'Documentation')
            && !str_contains($loginBody, 'MIT License'),
    );
    $icon = $http('guest', 'GET', '/assets/apple-touch-icon.png');
    $manifest = $http('guest', 'GET', '/manifest.webmanifest');
    $check(
        'app icons are public and the manifest stays gated for guests',
        $icon['status'] === 200
            && str_contains($headerValue($icon['headers'], 'Content-Type'), 'image/png')
            && $manifest['status'] === 302,
        'icon ' . $icon['status'] . ' manifest ' . $manifest['status'],
    );
    $docs = $http('guest', 'GET', '/docs');
    $docsPage = $http('guest', 'GET', '/docs/getting-started');
    $docsExample = $http('guest', 'GET', '/docs/example-farm');
    $docsAccounts = $http('guest', 'GET', '/docs/accounts');
    $check(
        'documentation pages are public and use clean URLs',
        $docs['status'] === 200
            && $docsPage['status'] === 200
            && $docsExample['status'] === 200
            && str_contains($docs['body'], 'AgronomyTas documentation')
            && str_contains($docsPage['body'], 'Getting started')
            && str_contains($docs['body'], '/docs/map')
            && str_contains($docs['body'], '/docs/example-farm')
            && stripos($docs['body'], 'demo') === false
            && stripos($docsPage['body'], 'demo') === false
            && stripos($docsExample['body'], 'demo') === false
            && stripos($docsAccounts['body'], 'demo') === false,
        'index ' . $docs['status'] . ' page ' . $docsPage['status'] . ' example ' . $docsExample['status'],
    );
    $license = $http('guest', 'GET', '/LICENSE');
    $check(
        'the public docs show the MIT license note and link, and the license file is public',
        $license['status'] === 200
            && str_contains($license['body'], 'MIT License')
            && str_contains($license['body'], 'Permission is hereby granted')
            && str_contains($docs['body'], 'free and open source under the')
            && preg_match('/href="[^"]*LICENSE"/', $docs['body']) === 1,
        'license ' . $license['status'] . ' docs note ' . (str_contains($docs['body'], 'MIT License') ? 'yes' : 'no'),
    );
    $check(
        'docs cover the example farm, Nginx, heading links and scrollable tables',
        str_contains($docsExample['body'], 'What is in the example farm')
            && str_contains($docsExample['body'], 'Weather app (example)')
            && str_contains($docsExample['body'], 'Example snapshot after setup')
            && str_contains($docsExample['body'], 'Sign out')
            && str_contains($docsPage['body'], 'Nginx example')
            && str_contains($docsPage['body'], 'root /var/www/AgronomyTas;')
            && str_contains($docsPage['body'], 'root /var/www/AgronomyTas/dist;')
            && str_contains($docsPage['body'], 'fastcgi_pass')
            && str_contains($docsPage['body'], 'router.php?file=$uri')
            && str_contains($docsPage['body'], 'class="docs-anchor"')
            && str_contains($docsAccounts['body'], 'role="region"')
            && str_contains($docsAccounts['body'], 'tabindex="0"')
            && preg_match('/<h2 id="[a-z0-9-]+">/', $docsPage['body']) === 1
            && preg_match('/<h2 id="[a-z0-9-]+">/', $docsAccounts['body']) === 1,
        'example ' . strlen($docsExample['body']) . ' page ' . strlen($docsPage['body']),
    );
    $logo = $http('guest', 'GET', '/assets/logo.svg');
    $check(
        'logo and favicon are public images',
        $logo['status'] === 200
            && str_contains($headerValue($logo['headers'], 'Content-Type'), 'image/svg+xml')
            && str_contains($logo['body'], '<svg'),
        'logo ' . $logo['status'],
    );
    $check(
        'standalone pages send no-store cache headers',
        str_contains(strtolower($headerValue($r['headers'], 'Cache-Control')), 'no-store')
            && str_contains($headerValue($r['headers'], 'Referrer-Policy'), 'same-origin'),
        $headerValue($r['headers'], 'Cache-Control'),
    );
    $check(
        'standalone pages show the AgronomyTas name and the login footer links to GitHub',
        str_contains($installBody, 'Install AgronomyTas')
            && preg_match('#<footer class="site-foot"><a href="https://github\.com/DennisSuitters/AgronomyTas">AgronomyTas(?: v\d+\.\d+\.\d+)?</a></footer>#', $loginBody) === 1
            && !str_contains($loginBody, '· standalone'),
    );
    $adminLoginCsrf = $csrfFrom($loginBody);

    $wrongLogin = $http('admin', 'POST', '/login', [
        'csrf_token' => $adminLoginCsrf,
        'username' => 'admin',
        'password' => 'wrong-password',
    ]);
    $check(
        'login page refuses a wrong password and marks the fields invalid',
        $wrongLogin['status'] === 401
            && str_contains($wrongLogin['body'], 'not right')
            && str_contains($wrongLogin['body'], 'value="admin"')
            && str_contains($wrongLogin['body'], 'id="form-error"')
            && str_contains($wrongLogin['body'], 'aria-invalid="true"')
            && str_contains($wrongLogin['body'], 'aria-describedby="form-error"')
            && str_contains($wrongLogin['body'], 'autofocus'),
        'status ' . $wrongLogin['status'],
    );

    $login = $http('admin', 'POST', '/login', [
        'csrf_token' => $adminLoginCsrf,
        'username' => 'admin',
        'password' => $adminPassword,
    ]);
    $check(
        'login page signs in an SQL account and opens the editor',
        $login['status'] === 303
            && parse_url($headerValue($login['headers'], 'Location'), PHP_URL_PATH) === '/',
        'status ' . $login['status'] . ' location ' . $headerValue($login['headers'], 'Location'),
    );
    $editorPage = $http('admin', 'GET', '/index.php');
    $check(
        'the editor page is protected and marked as standalone login',
        $editorPage['status'] === 200
            && str_contains($editorPage['body'], 'data-farm-editor')
            && str_contains($editorPage['body'], 'data-standalone-login="1"')
            && str_contains($editorPage['body'], '<link rel="manifest"'),
        'status ' . $editorPage['status'],
    );
    $docsSigned = $http('admin', 'GET', '/docs');
    $docsBase = 'http://127.0.0.1:' . $port . '/';
    $check(
        'the docs page shows the main menu for a signed-in user',
        $docsSigned['status'] === 200
            && str_contains($docsSigned['body'], 'href="' . $docsBase . '">Map</a>')
            && str_contains($docsSigned['body'], 'href="' . $docsBase . 'photos">Photos</a>')
            && str_contains($docsSigned['body'], 'href="' . $docsBase . 'chemical-stock">Chemical stock</a>')
            && str_contains($docsSigned['body'], 'href="' . $docsBase . 'feed-stock">Feed stock</a>')
            && str_contains($docsSigned['body'], 'href="' . $docsBase . 'soil">Soil &amp; nutrition</a>')
            && str_contains($docsSigned['body'], 'href="' . $docsBase . 'reports">Reports</a>')
            && str_contains($docsSigned['body'], 'href="' . $docsBase . 'rainfall">Rainfall</a>')
            && str_contains($docsSigned['body'], 'Sign out')
            && !str_contains($docs['body'], 'href="' . $docsBase . 'photos">Photos</a>'),
        'status ' . $docsSigned['status'],
    );
    $versionLabel = trim((string) file_get_contents($root . '/VERSION'));
    $check(
        'the editor page shows the app version from VERSION, not the build date',
        $versionLabel !== ''
            && str_contains($editorPage['body'], 'data-version="' . $versionLabel . '"')
            && !str_contains($editorPage['body'], 'data-version="20'),
        'status ' . $editorPage['status'] . ' version ' . $versionLabel,
    );
    $manifestSigned = $http('admin', 'GET', '/manifest.webmanifest');
    $check(
        'the signed-in manifest lists the PNG app icons',
        $manifestSigned['status'] === 200
            && str_contains($manifestSigned['body'], 'assets/icon-192.png')
            && str_contains($manifestSigned['body'], 'assets/icon-512.png')
            && str_contains($manifestSigned['body'], 'assets/icon-maskable-512.png'),
        'status ' . $manifestSigned['status'],
    );
    $editorScript = $http('admin', 'GET', '/assets/editor.js');
    $check(
        'a signed-in user can load the editor script',
        $editorScript['status'] === 200
            && str_contains($headerValue($editorScript['headers'], 'Content-Type'), 'javascript')
            && strlen($editorScript['body']) > 1000,
        'status ' . $editorScript['status'],
    );
    $auth = $http('admin', 'GET', '/api.php?resource=auth');
    $check(
        'the SQL session works with the API and returns feature flags',
        $auth['status'] === 200
            && ($auth['json']['user']['username'] ?? '') === 'admin'
            && ($auth['json']['user']['role'] ?? '') === 'manager'
            && ($auth['json']['features']['weather'] ?? false) === true
            && str_contains($headerValue($auth['headers'], 'X-Farm-Features'), 'weather=1'),
        'status ' . $auth['status'],
    );

    /* Settings page: theme only. Profile, password and 2FA stay on the user edit page. */
    $r = $http('admin', 'GET', '/account');
    $accountCsrf = $csrfFrom($r['body']);
    $check(
        'settings page opens with theme only and without profile, password or 2FA forms',
        $r['status'] === 200 && str_contains($r['body'], '<h1 id="settings-title">Settings</h1>')
            && !str_contains($r['body'], 'Account settings') && strlen($accountCsrf) === 64
            && str_contains($r['body'], 'id="theme-title"')
            && !str_contains($r['body'], 'id="profile-title"')
            && !str_contains($r['body'], 'id="password-title"')
            && !str_contains($r['body'], 'id="two-factor-title"')
            && !str_contains($r['body'], 'Email two-step sign-in')
            && !str_contains($r['body'], 'Change password'),
        'status ' . $r['status'],
    );
    $themePost = $http('admin', 'POST', '/account', [
        'csrf_token' => $accountCsrf,
        'action' => 'theme',
        'theme' => 'dark',
    ]);
    $themeRow = (string) $pdo->query("SELECT theme FROM `{$prefix}users` WHERE username = 'admin'")->fetchColumn();
    $themePage = $http('admin', 'GET', '/account');
    $check(
        'settings page saves the user theme',
        $themePost['status'] === 303 && $themeRow === 'dark'
            && str_contains($themePage['body'], '<option value="dark" selected>Dark</option>')
            && strpos($themePage['body'], 'Theme saved.') > strpos($themePage['body'], 'id="theme-title"')
            && strpos($themePage['body'], 'Theme saved.') < strpos($themePage['body'], 'id="site-settings"'),
        'post ' . $themePost['status'] . ' theme ' . $themeRow,
    );
    $http('admin', 'POST', '/account', [
        'csrf_token' => $accountCsrf,
        'action' => 'theme',
        'theme' => 'light',
    ]);
    $settingsTwoFactor = $http('admin', 'POST', '/account', [
        'csrf_token' => $accountCsrf,
        'action' => 'two_factor',
        'two_factor' => '1',
    ]);
    $settingsTwoFactorRow = (int) $pdo->query("SELECT two_factor FROM `{$prefix}users` WHERE username = 'admin'")->fetchColumn();
    $check(
        'settings page cannot change email two-step sign-in',
        $settingsTwoFactor['status'] === 400 && $settingsTwoFactorRow === 0,
        'post ' . $settingsTwoFactor['status'] . ' value ' . $settingsTwoFactorRow,
    );

    /* Manager users page: create, view, disable and enable. */
    $usersPage = $http('admin', 'GET', '/users');
    $check(
        'manager users page lists SQL users',
        $usersPage['status'] === 200
            && str_contains($usersPage['body'], 'admin')
            && str_contains($usersPage['body'], 'Add user'),
        'status ' . $usersPage['status'],
    );
    $r = $http('admin', 'GET', '/users/add');
    $newUserCsrf = $csrfFrom($r['body']);
    $newUser = $http('admin', 'POST', '/users/add', [
        'csrf_token' => $newUserCsrf,
        'username' => 'editor',
        'name' => 'Editor One',
        'email' => 'editor@example.test',
        'role' => 'editor',
        'farms' => '1',
        'active' => '1',
        'two_factor' => '0',
        'can_manage_plants' => '1',
        'password' => 'EditorPass123',
        'password_confirm' => 'EditorPass123',
    ]);
    $editorRow = $pdo->query("SELECT * FROM `{$prefix}users` WHERE username = 'editor'")->fetch();
    $editorId = is_array($editorRow) ? (int) $editorRow['id'] : 0;
    $check(
        'manager creates a user with a SQL password hash',
        $newUser['status'] === 303 && is_array($editorRow)
            && $editorRow['role'] === 'editor'
            && $editorRow['email'] === 'editor@example.test'
            && (int) $editorRow['active'] === 1
            && (int) $editorRow['can_manage_plants'] === 1
            && farm_password_verify('EditorPass123', (string) $editorRow['password_hash'])
            && !str_contains($newUser['body'], 'EditorPass123'),
        'status ' . $newUser['status'] . ' user id ' . $editorId,
    );
    $usersPage = $http('admin', 'GET', '/users');
    $check(
        'manager sees the created user page link',
        $usersPage['status'] === 200
            && str_contains($usersPage['body'], 'editor')
            && str_contains($usersPage['body'], '/users/' . $editorId)
            && strpos($usersPage['body'], 'User editor was created.') > strpos($usersPage['body'], 'id="users-title"'),
        'status ' . $usersPage['status'],
    );

    $r = $http('admin', 'GET', '/users/' . $editorId);
    $editCsrf = $csrfFrom($r['body']);
    $check(
        'manager user edit page holds profile, password and farm access options',
        $r['status'] === 200
            && str_contains($r['body'], 'Edit user')
            && str_contains($r['body'], 'Display name')
            && str_contains($r['body'], 'Email address')
            && str_contains($r['body'], 'name="role"')
            && str_contains($r['body'], 'Account is active')
            && str_contains($r['body'], 'Allow this user to manage plants')
            && str_contains($r['body'], 'name="can_manage_plants" value="1" checked')
            && str_contains($r['body'], 'New password (optional)')
            && str_contains($r['body'], 'data-show-password')
            && str_contains($r['body'], 'data-farms-input')
            && str_contains($r['body'], 'data-can-edit="1"')
            && str_contains($r['body'], 'data-tag-select')
            && str_contains($r['body'], 'data-tag-remove="1"')
            && str_contains($r['body'], '>Briar Ridge Farm</option>')
            && str_contains($r['body'], 'class="data notify-table"')
            && str_contains($r['body'], '.field .notify-table input[type="checkbox"]'),
        'status ' . $r['status'],
    );
    $emptyFarms = $http('admin', 'POST', '/users/' . $editorId, [
        'csrf_token' => $editCsrf,
        'id' => (string) $editorId,
        'username' => 'editor',
        'name' => 'Editor One',
        'email' => 'editor@example.test',
        'role' => 'editor',
        'farms' => '',
        'active' => '1',
        'two_factor' => '0',
        'password' => '',
        'password_confirm' => '',
    ]);
    $farmsAfterEmpty = (string) $pdo->query("SELECT farms FROM `{$prefix}users` WHERE id = " . $editorId)->fetchColumn();
    $check(
        'the user edit page refuses an empty farm list',
        $emptyFarms['status'] === 400
            && str_contains($emptyFarms['body'], 'Choose at least one allowed farm.')
            && $farmsAfterEmpty === '[1]',
        'status ' . $emptyFarms['status'] . ' farms ' . $farmsAfterEmpty,
    );
    $unknownFarms = $http('admin', 'POST', '/users/' . $editorId, [
        'csrf_token' => $editCsrf,
        'id' => (string) $editorId,
        'username' => 'editor',
        'name' => 'Editor One',
        'email' => 'editor@example.test',
        'role' => 'editor',
        'farms' => '999',
        'active' => '1',
        'two_factor' => '0',
        'password' => '',
        'password_confirm' => '',
    ]);
    $farmsAfterUnknown = (string) $pdo->query("SELECT farms FROM `{$prefix}users` WHERE id = " . $editorId)->fetchColumn();
    $check(
        'the user edit page refuses unknown farm IDs',
        $unknownFarms['status'] === 400
            && str_contains($unknownFarms['body'], 'Choose farms from the list.')
            && $farmsAfterUnknown === '[1]',
        'status ' . $unknownFarms['status'] . ' farms ' . $farmsAfterUnknown,
    );
    $disable = $http('admin', 'POST', '/users/' . $editorId, [
        'csrf_token' => $editCsrf,
        'id' => (string) $editorId,
        'username' => 'editor',
        'name' => 'Editor One',
        'email' => 'editor@example.test',
        'role' => 'editor',
        'farms' => '1',
        'active' => '0',
        'two_factor' => '0',
        'password' => '',
        'password_confirm' => '',
    ]);
    $disabledLogin = $http('editor', 'GET', '/login');
    $disabledLogin = $http('editor', 'POST', '/login', [
        'csrf_token' => $csrfFrom($disabledLogin['body']),
        'username' => 'editor',
        'password' => 'EditorPass123',
    ]);
    $check(
        'manager can disable a user and the disabled user cannot sign in',
        $disable['status'] === 303
            && (int) $pdo->query("SELECT active FROM `{$prefix}users` WHERE id = " . $editorId)->fetchColumn() === 0
            && $disabledLogin['status'] === 401,
        'disable ' . $disable['status'] . ' login ' . $disabledLogin['status'],
    );

    $r = $http('admin', 'GET', '/users/' . $editorId);
    $editCsrf = $csrfFrom($r['body']);
    $enable = $http('admin', 'POST', '/users/' . $editorId, [
        'csrf_token' => $editCsrf,
        'id' => (string) $editorId,
        'username' => 'editor',
        'name' => 'Editor One',
        'email' => 'editor@example.test',
        'role' => 'editor',
        'farms' => '1',
        'active' => '1',
        'two_factor' => '0',
        'password' => '',
        'password_confirm' => '',
    ]);
    $editorLogin = $http('editor', 'GET', '/login');
    $editorLogin = $http('editor', 'POST', '/login', [
        'csrf_token' => $csrfFrom($editorLogin['body']),
        'username' => 'editor',
        'password' => 'EditorPass123',
    ]);
    $check(
        'manager can enable a user again and that user can sign in',
        $enable['status'] === 303 && $editorLogin['status'] === 303,
        'enable ' . $enable['status'] . ' login ' . $editorLogin['status'],
    );

    $plantFlagPage = $http('admin', 'GET', '/users/' . $editorId);
    $plantFlagCsrf = $csrfFrom($plantFlagPage['body']);
    $plantFlagSave = $http('admin', 'POST', '/users/' . $editorId, [
        'csrf_token' => $plantFlagCsrf,
        'id' => (string) $editorId,
        'username' => 'editor',
        'name' => 'Editor One',
        'email' => 'editor@example.test',
        'role' => 'editor',
        'farms' => '1',
        'active' => '1',
        'two_factor' => '0',
        'can_manage_plants' => '1',
        'password' => '',
        'password_confirm' => '',
    ]);
    $plantFlagRow = (int) $pdo->query("SELECT can_manage_plants FROM `{$prefix}users` WHERE id = " . $editorId)->fetchColumn();
    $check(
        'manager can allow a user to manage plants from the user edit page',
        $plantFlagPage['status'] === 200
            && $plantFlagPage['body'] !== ''
            && $plantFlagSave['status'] === 303
            && $plantFlagRow === 1,
        'status ' . $plantFlagSave['status'] . ' flag ' . $plantFlagRow,
    );

    /* Per-farm alert channels and webhook URL on a user account. */
    $notifyPage = $http('admin', 'GET', '/users/' . $editorId);
    $check(
        'the user edit page has per-farm email and webhook alert options',
        $notifyPage['status'] === 200
            && str_contains($notifyPage['body'], 'Outside-editor notifications')
            && str_contains($notifyPage['body'], 'name="notify[1][email]"')
            && str_contains($notifyPage['body'], 'name="notify[1][webhook]"')
            && str_contains($notifyPage['body'], 'name="webhook_url"'),
        'status ' . $notifyPage['status'],
    );
    $notifyCsrf = $csrfFrom($notifyPage['body']);
    $notifySave = $http('admin', 'POST', '/users/' . $editorId, [
        'csrf_token' => $notifyCsrf,
        'id' => (string) $editorId,
        'username' => 'editor',
        'name' => 'Editor One',
        'email' => 'editor@example.test',
        'role' => 'editor',
        'farms' => '1',
        'webhook_url' => 'https://alerts.example.test/hook',
        'notify' => ['1' => ['email' => '1']],
        'active' => '1',
        'two_factor' => '0',
        'password' => '',
        'password_confirm' => '',
    ]);
    $notifyRow = $pdo->query("SELECT notify, webhook_url FROM `{$prefix}users` WHERE id = " . $editorId)->fetch();
    $savedNotify = is_array($notifyRow) ? json_decode((string) $notifyRow['notify'], true) : null;
    $check(
        'the user edit page saves the per-farm alert channel and webhook URL',
        $notifySave['status'] === 303
            && ($savedNotify['1'] ?? []) === ['email']
            && is_array($notifyRow) && $notifyRow['webhook_url'] === 'https://alerts.example.test/hook',
        'status ' . $notifySave['status'] . ' row ' . json_encode($notifyRow),
    );
    $notifyPage = $http('admin', 'GET', '/users/' . $editorId);
    $check(
        'the saved alert option and webhook URL show on the edit page',
        $notifyPage['status'] === 200
            && str_contains($notifyPage['body'], 'name="notify[1][email]" value="1"')
            && str_contains($notifyPage['body'], 'value="https://alerts.example.test/hook"'),
        'status ' . $notifyPage['status'],
    );
    $noUrl = $http('admin', 'POST', '/users/' . $editorId, [
        'csrf_token' => $csrfFrom($notifyPage['body']),
        'id' => (string) $editorId,
        'username' => 'editor',
        'name' => 'Editor One',
        'email' => 'editor@example.test',
        'role' => 'editor',
        'farms' => '1',
        'webhook_url' => '',
        'notify' => ['1' => ['webhook' => '1']],
        'active' => '1',
        'two_factor' => '0',
        'password' => '',
        'password_confirm' => '',
    ]);
    $notifyAfterBad = json_decode((string) $pdo->query("SELECT notify FROM `{$prefix}users` WHERE id = " . $editorId)->fetchColumn(), true);
    $check(
        'the user edit page refuses a webhook option without a webhook URL',
        $noUrl['status'] === 400
            && str_contains($noUrl['body'], 'Add a webhook URL before you turn on webhook notifications.')
            && ($notifyAfterBad['1'] ?? []) === ['email'],
        'status ' . $noUrl['status'] . ' notify ' . json_encode($notifyAfterBad),
    );

    /* A manager without all farms cannot change farm access. */
    $r = $http('admin', 'GET', '/users/add');
    $restrictedAddCssrf = $csrfFrom($r['body']);
    $restrictedAdd = $http('admin', 'POST', '/users/add', [
        'csrf_token' => $restrictedAddCssrf,
        'username' => 'farmmanager',
        'name' => 'Farm Manager',
        'email' => 'farmmanager@example.test',
        'role' => 'manager',
        'farms' => '1',
        'active' => '1',
        'two_factor' => '0',
        'password' => 'ManagerPass123',
        'password_confirm' => 'ManagerPass123',
    ]);
    $restrictedLoginPage = $http('farmmgr', 'GET', '/login');
    $restrictedLogin = $http('farmmgr', 'POST', '/login', [
        'csrf_token' => $csrfFrom($restrictedLoginPage['body']),
        'username' => 'farmmanager',
        'password' => 'ManagerPass123',
    ]);
    $restrictedEdit = $http('farmmgr', 'GET', '/users/' . $editorId);
    $restrictedSave = $http('farmmgr', 'POST', '/users/' . $editorId, [
        'csrf_token' => $csrfFrom($restrictedEdit['body']),
        'id' => (string) $editorId,
        'username' => 'editor',
        'name' => 'Editor One',
        'email' => 'editor@example.test',
        'role' => 'editor',
        'farms' => '*',
        'active' => '1',
        'two_factor' => '0',
        'password' => '',
        'password_confirm' => '',
    ]);
    $farmsAfterRestricted = (string) $pdo->query("SELECT farms FROM `{$prefix}users` WHERE id = " . $editorId)->fetchColumn();
    $check(
        'only a manager with all farms can change farm access',
        $restrictedAdd['status'] === 303 && $restrictedLogin['status'] === 303
            && $restrictedEdit['status'] === 200
            && str_contains($restrictedEdit['body'], 'data-can-edit="0"')
            && !str_contains($restrictedEdit['body'], 'data-tag-select')
            && !str_contains($restrictedEdit['body'], 'data-tag-remove')
            && $restrictedSave['status'] === 303
            && $farmsAfterRestricted === '[1]',
        'add ' . $restrictedAdd['status'] . ' login ' . $restrictedLogin['status'] . ' edit ' . $restrictedEdit['status'] . ' save ' . $restrictedSave['status'] . ' farms ' . $farmsAfterRestricted,
    );

    /* Manager feature switches. */
    $featuresPage = $http('admin', 'GET', '/account');
    $featuresCsrf = $csrfFrom($featuresPage['body']);
    $check(
        'manager settings page lists feature switches',
        $featuresPage['status'] === 200
            && str_contains($featuresPage['body'], 'Site settings')
            && str_contains($featuresPage['body'], 'Weather')
            && str_contains($featuresPage['body'], 'Offline map areas')
            && strlen($featuresCsrf) === 64,
        'status ' . $featuresPage['status'],
    );
    $featureKeys = ['sharing', 'backup', 'reports', 'api_tokens', 'webhooks', 'notifications', 'offline_maps'];
    $postData = ['csrf_token' => $featuresCsrf];
    foreach ($featureKeys as $key) {
        $postData['features[' . $key . ']'] = '1';
    }
    $disableWeather = $http('admin', 'POST', '/account', $postData);
    $weatherRow = $pdo->query("SELECT enabled FROM `{$prefix}feature_flags` WHERE `key` = 'weather'")->fetchColumn();
    $weatherApi = $http('admin', 'GET', '/api.php?resource=weather&farm=1');
    $authOff = $http('admin', 'GET', '/api.php?resource=auth');
    $check(
        'a disabled feature is stored in SQL, blocked by the API and reported to the editor',
        $disableWeather['status'] === 303
            && (int) $weatherRow === 0
            && $weatherApi['status'] === 403
            && ($weatherApi['json']['code'] ?? '') === 'feature_disabled'
            && str_contains($headerValue($authOff['headers'], 'X-Farm-Features'), 'weather=0')
            && ($authOff['json']['features']['weather'] ?? true) === false,
        'post ' . $disableWeather['status'] . ' weather api ' . $weatherApi['status'] . ' flag ' . $weatherRow,
    );

    $featuresPage = $http('admin', 'GET', '/account');
    $featuresCsrf = $csrfFrom($featuresPage['body']);
    $postData = ['csrf_token' => $featuresCsrf];
    foreach (array_merge(['weather'], $featureKeys) as $key) {
        $postData['features[' . $key . ']'] = '1';
    }
    $enableWeather = $http('admin', 'POST', '/account', $postData);
    $weatherBack = $http('admin', 'GET', '/api.php?resource=weather&farm=1');
    $check(
        'a manager can enable a feature again',
        $enableWeather['status'] === 303
            && (int) $pdo->query("SELECT enabled FROM `{$prefix}feature_flags` WHERE `key` = 'weather'")->fetchColumn() === 1
            && !($weatherBack['status'] === 403 && ($weatherBack['json']['code'] ?? '') === 'feature_disabled'),
        'post ' . $enableWeather['status'] . ' weather api ' . $weatherBack['status'],
    );

    /* Settings page: weather key editor lives here, not in the Layers panel. */
    $prefPage = $http('admin', 'GET', '/account');
    $prefCsrf = $csrfFrom($prefPage['body']);
    $saveKeyPost = $http('admin', 'POST', '/account', [
        'csrf_token' => $prefCsrf,
        'preference_form' => 'weather',
        'weather_action' => 'save-key',
        'api_key' => 'prefkey123456',
    ]);
    $prefAfter = $http('admin', 'GET', '/account');
    $clearKeyPost = $http('admin', 'POST', '/account', [
        'csrf_token' => $prefCsrf,
        'preference_form' => 'weather',
        'weather_action' => 'clear-key',
    ]);
    $editorAfter = $http('admin', 'GET', '/');
    $check(
        'settings page holds the manager updates form and the weather API key editor',
        $prefPage['status'] === 200
            && str_contains($prefPage['body'], 'Site settings')
            && str_contains($prefPage['body'], 'id="updates"')
            && str_contains($prefPage['body'], 'Check GitHub for updates')
            && str_contains($prefPage['body'], 'name="package"')
            && str_contains($prefPage['body'], 'Upload and update')
            && str_contains($prefPage['body'], 'Installed version:')
            && str_contains($prefPage['body'], 'Weather API key')
            && str_contains($prefPage['body'], 'Save API key')
            && $saveKeyPost['status'] === 303
            && str_contains($prefAfter['body'], 'Saved key')
            && $clearKeyPost['status'] === 303
            && !str_contains($editorAfter['body'], 'data-weather-box'),
        'pref ' . $prefPage['status'] . ' save ' . $saveKeyPost['status'] . ' clear ' . $clearKeyPost['status'],
    );

    /* Preferences weather form actions: source, location, key test and CSRF. */
    $providerPost = $http('admin', 'POST', '/account', [
        'csrf_token' => $prefCsrf,
        'preference_form' => 'weather',
        'weather_action' => 'provider',
        'provider' => 'onecall',
    ]);
    $onecallPage = $http('admin', 'GET', '/account');
    $badProviderPost = $http('admin', 'POST', '/account', [
        'csrf_token' => $prefCsrf,
        'preference_form' => 'weather',
        'weather_action' => 'provider',
        'provider' => 'hourly',
    ]);
    $badProviderPage = $http('admin', 'GET', '/account');
    $forecastPost = $http('admin', 'POST', '/account', [
        'csrf_token' => $prefCsrf,
        'preference_form' => 'weather',
        'weather_action' => 'provider',
        'provider' => 'forecast',
    ]);
    $forecastPage = $http('admin', 'GET', '/account');
    $check(
        'preferences weather source switches and rejects an unknown source',
        $providerPost['status'] === 303
            && str_contains($onecallPage['body'], 'One Call 3.0')
            && $badProviderPost['status'] === 303
            && str_contains($badProviderPage['body'], 'Choose 5-day forecast or One Call 3.0.')
            && str_contains($badProviderPage['body'], 'One Call 3.0')
            && $forecastPost['status'] === 303
            && str_contains($forecastPage['body'], '5-day forecast'),
        'onecall ' . $providerPost['status'] . ' bad ' . $badProviderPost['status'] . ' back ' . $forecastPost['status'],
    );
    $saveLocationPost = $http('admin', 'POST', '/account', [
        'csrf_token' => $prefCsrf,
        'preference_form' => 'weather',
        'weather_action' => 'save-location',
        'location' => '-42.8821,147.3272',
    ]);
    $locationPage = $http('admin', 'GET', '/account');
    $clearLocationPost = $http('admin', 'POST', '/account', [
        'csrf_token' => $prefCsrf,
        'preference_form' => 'weather',
        'weather_action' => 'clear-location',
    ]);
    $centrePage = $http('admin', 'GET', '/account');
    $emptyLocationPost = $http('admin', 'POST', '/account', [
        'csrf_token' => $prefCsrf,
        'preference_form' => 'weather',
        'weather_action' => 'save-location',
        'location' => '',
    ]);
    $emptyLocationPage = $http('admin', 'GET', '/account');
    $badLocationPost = $http('admin', 'POST', '/account', [
        'csrf_token' => $prefCsrf,
        'preference_form' => 'weather',
        'weather_action' => 'save-location',
        'location' => '91,181',
    ]);
    $badLocationPage = $http('admin', 'GET', '/account');
    $check(
        'preferences weather location saves lat,lng, clears to farm centre and rejects bad input',
        $saveLocationPost['status'] === 303
            && str_contains($locationPage['body'], 'Location: -42.8821, 147.3272')
            && $clearLocationPost['status'] === 303
            && str_contains($centrePage['body'], 'Location: farm centre')
            && $emptyLocationPost['status'] === 303
            && str_contains($emptyLocationPage['body'], 'Enter a town, postcode or lat,lng coordinates.')
            && strpos($emptyLocationPage['body'], 'Enter a town, postcode or lat,lng coordinates.') > strpos($emptyLocationPage['body'], 'id="weather-title"')
            && str_contains($emptyLocationPage['body'], 'Location: farm centre')
            && $badLocationPost['status'] === 303
            && str_contains($badLocationPage['body'], 'Enter a valid latitude and longitude.')
            && str_contains($badLocationPage['body'], 'Location: farm centre'),
        'save ' . $saveLocationPost['status'] . ' clear ' . $clearLocationPost['status'] . ' empty ' . $emptyLocationPost['status'] . ' bad ' . $badLocationPost['status'],
    );
    $badKeyTest = $http('admin', 'POST', '/account', [
        'csrf_token' => $prefCsrf,
        'preference_form' => 'weather',
        'weather_action' => 'test-key',
        'api_key' => 'x',
    ]);
    $badKeyPage = $http('admin', 'GET', '/account');
    $emptyKeyTest = $http('admin', 'POST', '/account', [
        'csrf_token' => $prefCsrf,
        'preference_form' => 'weather',
        'weather_action' => 'test-key',
        'api_key' => '',
    ]);
    $emptyKeyPage = $http('admin', 'GET', '/account');
    $check(
        'preferences weather key test records the last result and rejects bad keys',
        $badKeyTest['status'] === 303
            && str_contains($badKeyPage['body'], 'Paste a valid OpenWeatherMap API key.')
            && str_contains($badKeyPage['body'], 'data-weather-last-test')
            && str_contains($badKeyPage['body'], 'Last key test:')
            && str_contains($badKeyPage['body'], 'Failed')
            && $emptyKeyTest['status'] === 303
            && str_contains($emptyKeyPage['body'], 'Paste or save an OpenWeatherMap API key first.')
            && str_contains($emptyKeyPage['body'], 'Failed'),
        'bad ' . $badKeyTest['status'] . ' empty ' . $emptyKeyTest['status'],
    );
    $badCsrfPost = $http('admin', 'POST', '/account', [
        'csrf_token' => 'bad',
        'preference_form' => 'weather',
        'weather_action' => 'save-key',
        'api_key' => 'prefkey123456',
    ]);
    $check(
        'preferences weather form rejects a bad CSRF token',
        $badCsrfPost['status'] === 400 && str_contains($badCsrfPost['body'], 'The form expired.'),
        'status ' . $badCsrfPost['status'],
    );
    $editorPrefs = $http('editor', 'GET', '/preferences');
    $editorPrefsPost = $http('editor', 'POST', '/preferences', [
        'csrf_token' => $editorPrefs['body'] !== '' ? $csrfFrom($editorPrefs['body']) : '',
        'preference_form' => 'weather',
        'weather_action' => 'clear-key',
    ]);
    $check(
        'the old preferences route redirects to settings and a non-manager cannot post to it',
        $editorPrefs['status'] === 302
            && parse_url($headerValue($editorPrefs['headers'], 'Location'), PHP_URL_PATH) === '/account'
            && $editorPrefsPost['status'] === 403
            && str_contains($editorPrefsPost['body'], 'Only a manager can change site settings.'),
        'get ' . $editorPrefs['status'] . ' post ' . $editorPrefsPost['status'],
    );
    $editorAccount = $http('editor', 'GET', '/account');
    $editorUpdatePost = $http('editor', 'POST', '/account', [
        'csrf_token' => $csrfFrom($editorAccount['body']),
        'action' => 'update_check',
    ]);
    $editorLatestPost = $http('editor', 'POST', '/account', [
        'csrf_token' => $csrfFrom($editorAccount['body']),
        'action' => 'update_latest',
    ]);
    $check(
        'a non-manager settings page hides the updates form and cannot start an update',
        $editorAccount['status'] === 200
            && !str_contains($editorAccount['body'], 'id="updates"')
            && $editorUpdatePost['status'] === 403
            && str_contains($editorUpdatePost['body'], 'Only a manager can update the app.')
            && $editorLatestPost['status'] === 403
            && str_contains($editorLatestPost['body'], 'Only a manager can update the app.'),
        'get ' . $editorAccount['status'] . ' check ' . $editorUpdatePost['status'] . ' latest ' . $editorLatestPost['status'],
    );
    $badUploadFile = $tempRoot . '/bad-update.zip';
    file_put_contents($badUploadFile, 'not a zip archive');
    $badUpload = $http('admin', 'POST', '/account', [
        'csrf_token' => $prefCsrf,
        'action' => 'update_upload',
        'package' => new CURLFile($badUploadFile, 'application/zip', 'release.zip'),
    ]);
    $uploadLeftover = array_values(array_filter(scandir($tempRoot . '/updates') ?: [], static fn (string $name): bool => !in_array($name, ['.', '..', '.htaccess'], true)));
    $check(
        'a manager update upload refuses a bad archive and removes the uploaded package',
        $badUpload['status'] === 400
            && str_contains($badUpload['body'], 'not a valid ZIP archive')
            && $uploadLeftover === []
            && str_contains((string) file_get_contents($tempRoot . '/updates/.htaccess'), 'Require all denied'),
        'status ' . $badUpload['status'] . ' leftover ' . json_encode($uploadLeftover),
    );

    /* App version and license are shown and reachable. */
    $versionFile = @file_get_contents($root . '/VERSION');
    $version = $versionFile === false ? '' : trim($versionFile);
    $distVersionFile = @file_get_contents($root . '/dist/VERSION');
    $distVersion = $distVersionFile === false ? null : trim($distVersionFile);
    $licenseResponse = $http('admin', 'GET', '/LICENSE');
    $check(
        'VERSION is a valid version and matches dist/VERSION',
        preg_match('/^\d+\.\d+\.\d+$/', $version) === 1
            && ($distVersion === null || $distVersion === $version),
        'version ' . $version . ' dist ' . (string) $distVersion,
    );
    $check(
        'the editor shows data-version and the footer shows the version and license link',
        $version !== ''
            && str_contains($editorAfter['body'], 'data-version="' . $version . '"')
            && $prefPage['status'] === 200
            && str_contains($prefPage['body'], 'data-version="' . $version . '"')
            && str_contains($prefPage['body'], 'v' . $version)
            && str_contains($prefPage['body'], 'LICENSE')
            && str_contains($prefPage['body'], 'MIT License')
            && $licenseResponse['status'] === 200
            && str_contains($licenseResponse['body'], 'MIT License'),
        'version ' . $version . ' license ' . $licenseResponse['status'],
    );

    /* Reports, Rainfall and Preferences are mounted pages, and Layers holds only map content. */
    $reportsPage = $http('admin', 'GET', '/reports');
    $chemicalStockPage = $http('admin', 'GET', '/chemical-stock');
    $feedStockPage = $http('admin', 'GET', '/feed-stock');
    $soilPage = $http('admin', 'GET', '/soil');
    $rainfallPage = $http('admin', 'GET', '/rainfall');
    $plantSettingsPage = $http('admin', 'GET', '/plants');
    $oldPlantSettingsPage = $http('admin', 'GET', '/plant-settings');
    $photosPage = $http('admin', 'GET', '/photos');
    $check(
        'reports, stock, rainfall, photos and preferences mount their own editor pages',
        $reportsPage['status'] === 200 && str_contains($reportsPage['body'], 'data-page="reports"')
            && $chemicalStockPage['status'] === 200 && str_contains($chemicalStockPage['body'], 'data-page="chemical-stock"')
            && $feedStockPage['status'] === 200 && str_contains($feedStockPage['body'], 'data-page="feed-stock"')
            && $soilPage['status'] === 200 && str_contains($soilPage['body'], 'data-page="soil"')
            && $rainfallPage['status'] === 200 && str_contains($rainfallPage['body'], 'data-page="rainfall"')
            && $plantSettingsPage['status'] === 200 && str_contains($plantSettingsPage['body'], 'data-page="plants"')
            && str_contains($plantSettingsPage['body'], '<title>Plants')
            && $oldPlantSettingsPage['status'] === 200 && str_contains($oldPlantSettingsPage['body'], 'data-page="plants"')
            && $photosPage['status'] === 200 && str_contains($photosPage['body'], 'data-page="photos"')
            && $prefPage['status'] === 200 && str_contains($prefPage['body'], 'data-page="preferences"'),
        'reports ' . $reportsPage['status'] . ' chemicals ' . $chemicalStockPage['status'] . ' feed ' . $feedStockPage['status']
            . ' soil ' . $soilPage['status'] . ' rainfall ' . $rainfallPage['status'] . ' plants ' . $plantSettingsPage['status'] . ' photos ' . $photosPage['status'] . ' pref ' . $prefPage['status'],
    );
    $check(
        'the mounted editor pages load the AuroraBox stylesheet',
        str_contains($reportsPage['body'], 'vendor/aurorabox.min.css')
            && str_contains($chemicalStockPage['body'], 'vendor/aurorabox.min.css')
            && str_contains($feedStockPage['body'], 'vendor/aurorabox.min.css')
            && str_contains($soilPage['body'], 'vendor/aurorabox.min.css')
            && str_contains($rainfallPage['body'], 'vendor/aurorabox.min.css')
            && str_contains($plantSettingsPage['body'], 'vendor/aurorabox.min.css')
            && str_contains($photosPage['body'], 'vendor/aurorabox.min.css')
            && str_contains($prefPage['body'], 'vendor/aurorabox.min.css'),
        'missing AuroraBox stylesheet link',
    );
    $legacyChemical = $http('guest', 'GET', '/chemical-stock.php');
    $legacyFeed = $http('guest', 'GET', '/feed-stock.php');
    $check(
        'old stock page addresses redirect to the clean routes',
        $legacyChemical['status'] === 301
            && parse_url($headerValue($legacyChemical['headers'], 'Location'), PHP_URL_PATH) === '/chemical-stock'
            && $legacyFeed['status'] === 301
            && parse_url($headerValue($legacyFeed['headers'], 'Location'), PHP_URL_PATH) === '/feed-stock',
        'chemical ' . $legacyChemical['status'] . ' feed ' . $legacyFeed['status'],
    );
    $check(
        'the map editor Layers panel no longer holds the moved preferences, reports or rainfall sections',
        !str_contains($editorAfter['body'], 'data-reports-box')
            && !str_contains($editorAfter['body'], 'data-rainfall-box')
            && !str_contains($editorAfter['body'], 'data-bin-box'),
        'editor body still has a moved section',
    );

    /* Email two-factor sign-in, set by a manager on the user edit page. */
    $adminUserId = (int) $pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'admin'")->fetchColumn();
    $r = $http('admin', 'GET', '/users/' . $adminUserId);
    $adminEditCsrf = $csrfFrom($r['body']);
    $enableTwoFactor = $http('admin', 'POST', '/users/' . $adminUserId, [
        'csrf_token' => $adminEditCsrf,
        'id' => (string) $adminUserId,
        'username' => 'admin',
        'name' => 'Farm Admin',
        'email' => 'admin@example.test',
        'role' => 'manager',
        'farms' => '*',
        'active' => '1',
        'two_factor' => '1',
        'password' => '',
        'password_confirm' => '',
    ]);
    $check(
        'a manager can turn on email two-step sign-in on the user edit page',
        $enableTwoFactor['status'] === 303
            && (int) $pdo->query("SELECT two_factor FROM `{$prefix}users` WHERE username = 'admin'")->fetchColumn() === 1,
        'status ' . $enableTwoFactor['status'],
    );

    $cleanPages = [];
    foreach (['/account', '/users', '/features', '/logout', '/forgot-password'] as $cleanPath) {
        $rClean = $http('admin', 'GET', $cleanPath);
        $cleanPages[$cleanPath] = $rClean['status'];
    }
    $rClean = $http('guest', 'GET', '/login');
    $cleanPages['/login'] = $rClean['status'];
    $rAccount = $http('admin', 'GET', '/account');
    $usersRoute = $http('admin', 'GET', '/users/' . $editorId);
    $check(
        'clean mod_rewrite style routes open the standalone pages',
        $cleanPages['/login'] === 200 && $cleanPages['/account'] === 200
            && $cleanPages['/users'] === 200 && $cleanPages['/features'] === 302
            && $cleanPages['/logout'] === 200 && $cleanPages['/forgot-password'] === 200
            && $usersRoute['status'] === 200
            && str_contains($usersRoute['body'], 'Edit user')
            && str_contains($usersRoute['body'], 'data-show-password')
            && str_contains($rAccount['body'], 'href="http://127.0.0.1:' . $port . '/users"'),
        json_encode($cleanPages) . ' user route ' . $usersRoute['status'],
    );
    $trailingSlash = $http('guest', 'GET', '/login/');
    $trailingDocs = $http('guest', 'GET', '/docs/');
    $check(
        'clean routes accept a trailing slash',
        $trailingSlash['status'] === 200 && $trailingDocs['status'] === 200,
        'login ' . $trailingSlash['status'] . ' docs ' . $trailingDocs['status'],
    );
    $redirectChecks = [
        '/login.php' => '/login',
        '/account.php' => '/account',
        '/admin-users.php' => '/users',
        '/admin-features.php' => '/features',
        '/login-background.php' => '/login-background',
        '/docs.php?page=map' => '/docs/map',
        '/admin-user.php?id=' . $editorId => '/users/' . $editorId,
        '/login.php?installed=1' => '/login?installed=1',
        '/reset-password.php?token=abc' => '/reset-password?token=abc',
    ];
    $redirectOk = true;
    $redirectDetail = [];
    foreach ($redirectChecks as $from => $to) {
        $redirect = $http('redirectguest', 'GET', $from);
        $location = $headerValue($redirect['headers'], 'Location');
        $locationPath = (string) parse_url($location, PHP_URL_PATH);
        $locationQuery = (string) parse_url($location, PHP_URL_QUERY);
        $targetPath = (string) parse_url($to, PHP_URL_PATH);
        $targetQuery = (string) parse_url($to, PHP_URL_QUERY);
        $redirectOk = $redirectOk && $redirect['status'] === 301
            && $locationPath === $targetPath && $locationQuery === $targetQuery;
        $redirectDetail[] = $from . ' -> ' . $redirect['status'] . ' ' . $location;
    }
    $check('old .php URLs redirect to clean URLs and keep the query', $redirectOk, implode(' | ', $redirectDetail));
    $notFound = $http('guest', 'GET', '/not-a-real-page');
    $notFoundPhp = $http('guest', 'GET', '/missing.php');
    $check(
        'unknown pages show a friendly 404 page',
        $notFound['status'] === 404 && $notFoundPhp['status'] === 404
            && str_contains($notFound['body'], 'Page not found')
            && str_contains($notFound['body'], 'Open the map')
            && str_contains($notFound['body'], 'Read the documentation')
            && str_contains($notFoundPhp['body'], 'Page not found'),
        'page ' . $notFound['status'] . ' php ' . $notFoundPhp['status'],
    );
    $htaccess = (string) file_get_contents($root . '/.htaccess');
    $check(
        'Apache rewrite rules keep clean URLs and mirror the router gate',
        str_contains($htaccess, 'RewriteRule ^(?:core|lib|bin|tests|updates|uploads/login)(?:/|$) - [F,L]')
            && str_contains($htaccess, 'RewriteRule ^(.*)$ core/router.php?file=/$1 [END,QSA]')
            && is_file($root . '/uploads/login/.htaccess'),
    );
    $_SESSION = [];
    ob_start();
    FarmPage::begin('Base test', ['id' => 1, 'username' => 'base', 'name' => 'Base', 'role' => 'manager'], ['base' => 'http://example.test/farm/']);
    $baseHtml = (string) ob_get_clean();
    $check(
        'a subfolder base URL keeps a slash before assets',
        str_contains($baseHtml, 'http://example.test/farm/assets/logo.svg')
            && str_contains($baseHtml, 'http://example.test/farm/docs')
            && !str_contains($baseHtml, 'farmassets'),
    );
    $savedServerVars = [
        'HTTP_HOST' => $_SERVER['HTTP_HOST'] ?? null,
        'SCRIPT_NAME' => $_SERVER['SCRIPT_NAME'] ?? null,
        'HTTPS' => $_SERVER['HTTPS'] ?? null,
        'HTTP_X_FORWARDED_PROTO' => $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null,
    ];
    $_SERVER['HTTP_HOST'] = 'example.test';
    $_SERVER['SCRIPT_NAME'] = '/farm/account.php';
    unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    $subfolderBase = FarmRuntime::baseUrl(['site_url' => '']);
    foreach ($savedServerVars as $serverKey => $serverValue) {
        if ($serverValue === null) {
            unset($_SERVER[$serverKey]);
        } else {
            $_SERVER[$serverKey] = $serverValue;
        }
    }
    $check(
        'base URL detects a subfolder install when site_url is empty',
        $subfolderBase === 'http://example.test/farm/',
        $subfolderBase,
    );

    $logoutPage = $http('admin', 'GET', '/logout');
    $adminLogoutCsrf = $csrfFrom($logoutPage['body']);
    $logout = $http('admin', 'POST', '/logout', ['csrf_token' => $adminLogoutCsrf]);
    $afterLogout = $http('admin', 'GET', '/api.php?resource=auth');
    $check(
        'signing out ends the SQL session',
        $logout['status'] === 303 && $afterLogout['status'] === 401,
        'logout ' . $logout['status'] . ' api ' . $afterLogout['status'],
    );

    $r = $http('admin2', 'GET', '/login');
    $loginCsrf = $csrfFrom($r['body']);
    $twoFactorStart = $http('admin2', 'POST', '/login', [
        'csrf_token' => $loginCsrf,
        'username' => 'admin',
        'password' => $adminPassword,
    ]);
    $pendingAuth = $http('admin2', 'GET', '/api.php?resource=auth');
    $mailText = is_file($mailLog) ? (string) file_get_contents($mailLog) : '';
    preg_match_all('/sign-in code is: (\d{6})/', $mailText, $codeMatches);
    $emailCode = (string) (end($codeMatches[1]) ?: '');
    $check(
        'email 2FA pauses sign-in and sends a 6-digit code',
        $twoFactorStart['status'] === 200
            && str_contains($twoFactorStart['body'], 'Check your email')
            && str_contains($twoFactorStart['body'], 'name="code"')
            && str_contains($twoFactorStart['body'], 'page-card login-card')
            && str_contains($twoFactorStart['body'], 'class="login-logo"')
            && str_contains($twoFactorStart['body'], 'name="resend"')
            && $pendingAuth['status'] === 401
            && strlen($emailCode) === 6,
        'status ' . $twoFactorStart['status'] . ' pending ' . $pendingAuth['status'] . ' code ' . strlen($emailCode),
    );
    $resendNow = $http('admin2', 'POST', '/login', [
        'csrf_token' => $loginCsrf,
        'resend' => '1',
    ]);
    $check(
        'a 2FA resend is rate limited and keeps the code form',
        $resendNow['status'] === 429
            && str_contains($resendNow['body'], 'Wait 30 seconds')
            && str_contains($resendNow['body'], 'name="code"'),
        'status ' . $resendNow['status'],
    );
    $wrongCode = $http('admin2', 'POST', '/login', [
        'csrf_token' => $loginCsrf,
        'code' => '000000',
    ]);
    $rightCode = $http('admin2', 'POST', '/login', [
        'csrf_token' => $loginCsrf,
        'code' => $emailCode,
    ]);
    $afterTwoFactor = $http('admin2', 'GET', '/api.php?resource=auth');
    $check(
        'the email code must be right, and a good code finishes sign-in',
        $wrongCode['status'] === 401
            && str_contains($wrongCode['body'], 'not right')
            && $rightCode['status'] === 303
            && parse_url($headerValue($rightCode['headers'], 'Location'), PHP_URL_PATH) === '/'
            && $afterTwoFactor['status'] === 200
            && ($afterTwoFactor['json']['user']['username'] ?? '') === 'admin',
        'wrong ' . $wrongCode['status'] . ' right ' . $rightCode['status'] . ' api ' . $afterTwoFactor['status'],
    );

    /* Login page background image, set by a manager in settings. */
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $bgFile = $tempRoot . '/login-bg.png';
    file_put_contents($bgFile, $pngBytes);
    $r = $http('guestbg', 'GET', '/login-background');
    $check('no login background is shown before one is set', $r['status'] === 404, 'status ' . $r['status']);
    $r = $http('admin2', 'GET', '/account');
    $bgCsrf = $csrfFrom($r['body']);
    $check(
        'manager settings page has the login background form',
        $r['status'] === 200
            && str_contains($r['body'], 'Login page background')
            && str_contains($r['body'], 'enctype="multipart/form-data"')
            && strlen($bgCsrf) === 64,
        'status ' . $r['status'],
    );
    $r = $http('editor', 'GET', '/account');
    $editorBgCsrf = $csrfFrom($r['body']);
    $check(
        'a non-manager settings page hides the login background form',
        $r['status'] === 200 && !str_contains($r['body'], 'Login page background'),
        'status ' . $r['status'],
    );
    $r = $http('editor', 'POST', '/account', [
        'csrf_token' => $editorBgCsrf,
        'action' => 'login_background',
        'background' => new CURLFile($bgFile, 'image/png', 'login-bg.png'),
    ]);
    $check(
        'a non-manager cannot upload a login background',
        $r['status'] === 403
            && $pdo->query("SELECT value FROM `{$prefix}meta` WHERE name = 'login_background_file'")->fetchColumn() === false,
        'status ' . $r['status'],
    );
    $upload = $http('admin2', 'POST', '/account', [
        'csrf_token' => $bgCsrf,
        'action' => 'login_background',
        'position' => 'top',
        'overlay' => 'strong',
        'background' => new CURLFile($bgFile, 'image/png', 'login-bg.png'),
    ]);
    $bgName = (string) $pdo->query("SELECT value FROM `{$prefix}meta` WHERE name = 'login_background_file'")->fetchColumn();
    $bgOnDisk = $tempRoot . '/uploads/login/' . $bgName;
    $bgInfo = is_file($bgOnDisk) ? getimagesize($bgOnDisk) : false;
    $check(
        'a manager can upload a login background image',
        $upload['status'] === 303
            && parse_url($headerValue($upload['headers'], 'Location'), PHP_URL_PATH) === '/account'
            && preg_match('/^background-[a-f0-9]{32}\.jpg$/', $bgName) === 1
            && is_file($bgOnDisk)
            && is_array($bgInfo) && $bgInfo[2] === IMAGETYPE_JPEG
            && (string) $pdo->query("SELECT value FROM `{$prefix}meta` WHERE name = 'login_background_position'")->fetchColumn() === 'top'
            && (string) $pdo->query("SELECT value FROM `{$prefix}meta` WHERE name = 'login_background_overlay'")->fetchColumn() === 'strong',
        'status ' . $upload['status'] . ' file ' . $bgName,
    );
    $bgPublic = $http('guestbg', 'GET', '/login-background');
    $bgEtag = $headerValue($bgPublic['headers'], 'ETag');
    $bgConditional = $http('guestbg', 'GET', '/login-background', null, ['If-None-Match: ' . $bgEtag]);
    $check(
        'the login background is served to unsigned visitors with ETag revalidation',
        $bgPublic['status'] === 200
            && str_contains($headerValue($bgPublic['headers'], 'Content-Type'), 'image/jpeg')
            && strlen($bgPublic['body']) > 0 && $bgEtag !== ''
            && $bgConditional['status'] === 304 && $bgConditional['body'] === '',
        'status ' . $bgPublic['status'] . ' etag ' . $bgEtag . ' conditional ' . $bgConditional['status'],
    );
    $loginWithBg = $http('guestbg', 'GET', '/login');
    $check(
        'the login page shows the uploaded background image, focal point and overlay',
        $loginWithBg['status'] === 200
            && str_contains($loginWithBg['body'], '<body class="has-login-background"')
            && str_contains($loginWithBg['body'], 'login-background?v=')
            && str_contains($loginWithBg['body'], '--login-bg-position: top')
            && str_contains($loginWithBg['body'], '--login-bg-overlay: .70'),
        'status ' . $loginWithBg['status'],
    );
    $r = $http('admin2', 'GET', '/account');
    $bgCsrf = $csrfFrom($r['body']);
    $check(
        'settings page previews the login background with focal point and overlay choices',
        $r['status'] === 200
            && str_contains($r['body'], 'id="login-bg-stage"')
            && str_contains($r['body'], 'id="login-bg-image"')
            && str_contains($r['body'], 'id="login-bg-overlay"')
            && str_contains($r['body'], 'value="strong" selected')
            && str_contains($r['body'], 'Replace image (optional)')
            && !str_contains($r['body'], 'name="background" type="file" accept="image/jpeg,image/png,image/webp,image/gif" required'),
    );
    $overlayOnly = $http('admin2', 'POST', '/account', [
        'csrf_token' => $bgCsrf,
        'action' => 'login_background',
        'position' => 'bottom',
        'overlay' => 'light',
    ]);
    $check(
        'a manager can change the crop and overlay without a new image',
        $overlayOnly['status'] === 303
            && (string) $pdo->query("SELECT value FROM `{$prefix}meta` WHERE name = 'login_background_position'")->fetchColumn() === 'bottom'
            && (string) $pdo->query("SELECT value FROM `{$prefix}meta` WHERE name = 'login_background_overlay'")->fetchColumn() === 'light'
            && (string) $pdo->query("SELECT value FROM `{$prefix}meta` WHERE name = 'login_background_file'")->fetchColumn() === $bgName
            && is_file($bgOnDisk),
        'status ' . $overlayOnly['status'],
    );
    $directBg = $http('guestbg', 'GET', '/uploads/login/' . rawurlencode($bgName));
    $check(
        'the stored background file is not served directly',
        $directBg['status'] === 404 && is_file($root . '/uploads/login/.htaccess'),
        'status ' . $directBg['status'],
    );
    $badBgFile = $tempRoot . '/not-an-image.txt';
    file_put_contents($badBgFile, 'not an image');
    $r = $http('admin2', 'GET', '/account');
    $bgCsrf = $csrfFrom($r['body']);
    $badUpload = $http('admin2', 'POST', '/account', [
        'csrf_token' => $bgCsrf,
        'action' => 'login_background',
        'background' => new CURLFile($badBgFile, 'text/plain', 'notes.txt'),
    ]);
    $check(
        'a non-image upload is refused and keeps the old background',
        $badUpload['status'] === 400
            && $pdo->query("SELECT value FROM `{$prefix}meta` WHERE name = 'login_background_file'")->fetchColumn() === $bgName
            && is_file($bgOnDisk),
        'status ' . $badUpload['status'],
    );
    $r = $http('admin2', 'GET', '/account');
    $bgCsrf = $csrfFrom($r['body']);
    $removeBg = $http('admin2', 'POST', '/account', [
        'csrf_token' => $bgCsrf,
        'action' => 'login_background_remove',
    ]);
    clearstatcache(true, $bgOnDisk);
    $bgAfterRemove = $http('guestbg', 'GET', '/login-background');
    $loginAfterRemove = $http('guestbg', 'GET', '/login');
    $check(
        'a manager can remove the login background image',
        $removeBg['status'] === 303
            && $pdo->query("SELECT value FROM `{$prefix}meta` WHERE name = 'login_background_file'")->fetchColumn() === false
            && !is_file($bgOnDisk)
            && $bgAfterRemove['status'] === 404
            && !str_contains($loginAfterRemove['body'], '<body class="has-login-background"')
            && !str_contains($loginAfterRemove['body'], 'login-background?v='),
        'remove ' . $removeBg['status'] . ' endpoint ' . $bgAfterRemove['status'],
    );

    /* Password reset through an email link. */
    $r = $http('resetguest', 'GET', '/forgot-password');
    $forgotCsrf = $csrfFrom($r['body']);
    $check(
        'forgot password page has no top title bar, shows the centered login card and links to GitHub',
        $r['status'] === 200
            && str_contains($r['body'], 'class="page-wrap login-page"')
            && !str_contains($r['body'], 'class="site-head"')
            && str_contains($r['body'], 'page-card login-card')
            && preg_match('/<div class="login-brand">\s*<img class="login-logo" src="' . $logoPath . '"[^>]*>\s*<span class="login-title">AgronomyTas<\/span>/', $r['body']) === 1
            && preg_match('#<footer class="site-foot"><a href="https://github\.com/DennisSuitters/AgronomyTas">AgronomyTas(?: v\d+\.\d+\.\d+)?</a></footer>#', $r['body']) === 1
            && !str_contains($r['body'], '· standalone')
            && !str_contains($r['body'], 'Documentation')
            && !str_contains($r['body'], 'MIT License')
            && str_contains($r['body'], 'action="http://127.0.0.1:' . $port . '/forgot-password"'),
        'status ' . $r['status'],
    );
    $forgot = $http('resetguest', 'POST', '/forgot-password', [
        'csrf_token' => $forgotCsrf,
        'login' => 'editor@example.test',
    ]);
    $mailText = (string) file_get_contents($mailLog);
    preg_match_all('#reset-password\?token=([a-f0-9]{64})#', $mailText, $tokenMatches);
    $resetToken = (string) (end($tokenMatches[1]) ?: '');
    $storedReset = $resetToken !== ''
        ? $pdo->query("SELECT * FROM `{$prefix}password_resets` ORDER BY id DESC LIMIT 1")->fetch()
        : null;
    $check(
        'forgot password sends a one-time link and stores only its hash',
        $forgot['status'] === 200
            && str_contains($forgot['body'], 'If an account matches')
            && strlen($resetToken) === 64
            && is_array($storedReset)
            && $storedReset['token_hash'] === hash('sha256', $resetToken)
            && $storedReset['token_hash'] !== $resetToken
            && $storedReset['used_at'] === null,
        'status ' . $forgot['status'] . ' token ' . strlen($resetToken),
    );

    $r = $http('resetguest', 'GET', '/reset-password?token=' . rawurlencode($resetToken));
    $check(
        'reset password page matches the centered login card style',
        $r['status'] === 200
            && str_contains($r['body'], 'page-card login-card')
            && str_contains($r['body'], 'class="login-logo"')
            && str_contains($r['body'], 'data-show-password')
            && str_contains($r['body'], 'aria-controls="reset-password reset-password-confirm"')
            && str_contains($r['body'], 'action="http://127.0.0.1:' . $port . '/reset-password"'),
        'status ' . $r['status'],
    );
    $resetCsrf = $csrfFrom($r['body']);
    $mismatchReset = $http('resetguest', 'POST', '/reset-password', [
        'csrf_token' => $resetCsrf,
        'token' => $resetToken,
        'password' => 'EditorPass456',
        'password_confirm' => 'DifferentPass456',
    ]);
    $check(
        'a reset password mismatch marks the fields invalid and keeps the token',
        $mismatchReset['status'] === 400
            && str_contains($mismatchReset['body'], 'id="form-error"')
            && str_contains($mismatchReset['body'], 'aria-invalid="true"')
            && str_contains($mismatchReset['body'], 'aria-describedby="form-error"')
            && str_contains($mismatchReset['body'], 'autofocus')
            && $pdo->query("SELECT used_at FROM `{$prefix}password_resets` ORDER BY id DESC LIMIT 1")->fetchColumn() === null,
        'status ' . $mismatchReset['status'],
    );
    $reset = $http('resetguest', 'POST', '/reset-password', [
        'csrf_token' => $resetCsrf,
        'token' => $resetToken,
        'password' => 'EditorPass456',
        'password_confirm' => 'EditorPass456',
    ]);
    $editorHash = (string) $pdo->query("SELECT password_hash FROM `{$prefix}users` WHERE username = 'editor'")->fetchColumn();
    $check(
        'a valid reset link sets a new password and marks the token used',
        $reset['status'] === 303
            && parse_url($headerValue($reset['headers'], 'Location'), PHP_URL_PATH) === '/login'
            && str_contains($headerValue($reset['headers'], 'Location'), 'reset=1')
            && farm_password_verify('EditorPass456', $editorHash)
            && !farm_password_verify('EditorPass123', $editorHash)
            && $pdo->query("SELECT used_at FROM `{$prefix}password_resets` ORDER BY id DESC LIMIT 1")->fetchColumn() !== null,
        'status ' . $reset['status'],
    );
    $reuse = $http('resetguest', 'GET', '/reset-password?token=' . rawurlencode($resetToken));
    $check(
        'a used reset link cannot be opened again',
        $reuse['status'] === 400 && str_contains($reuse['body'], 'not valid or has expired'),
        'status ' . $reuse['status'],
    );

    $oldEditorLogin = $http('editor_old', 'GET', '/login');
    $oldEditorLogin = $http('editor_old', 'POST', '/login', [
        'csrf_token' => $csrfFrom($oldEditorLogin['body']),
        'username' => 'editor',
        'password' => 'EditorPass123',
    ]);
    $newEditorLogin = $http('editor2', 'GET', '/login');
    $newEditorLogin = $http('editor2', 'POST', '/login', [
        'csrf_token' => $csrfFrom($newEditorLogin['body']),
        'username' => 'editor',
        'password' => 'EditorPass456',
    ]);
    $oldSession = $http('editor', 'GET', '/api.php?resource=auth');
    $check(
        'password reset signs out older sessions and works with the new password',
        $oldEditorLogin['status'] === 401
            && $newEditorLogin['status'] === 303
            && $oldSession['status'] === 401
            && $http('editor2', 'GET', '/api.php?resource=auth')['status'] === 200,
        'old ' . $oldEditorLogin['status'] . ' new ' . $newEditorLogin['status'] . ' old session ' . $oldSession['status'],
    );

    /* Non-managers cannot open admin pages. */
    $editorAccount = $http('editor2', 'GET', '/account');
    $editorAdmin = $http('editor2', 'GET', '/users');
    $check(
        'a non-manager can open settings but not admin pages',
        $editorAccount['status'] === 200
            && str_contains($editorAccount['body'], '<h1 id="settings-title">Settings</h1>')
            && !str_contains($editorAccount['body'], 'id="site-settings-title"')
            && !str_contains($editorAccount['body'], 'id="login-bg-stage"')
            && $editorAdmin['status'] === 403
            && str_contains($editorAdmin['body'], 'Only a manager'),
        'account ' . $editorAccount['status'] . ' admin ' . $editorAdmin['status'],
    );

    /* Read-only demo account and showcase data. */
    $demoRowBefore = $pdo->query("SELECT * FROM `{$prefix}users` WHERE username = 'demo'")->fetch();
    $demoCreatePage = $http('admin2', 'GET', '/users/add');
    $demoCreate = $http('admin2', 'POST', '/users/add', [
        'csrf_token' => $csrfFrom($demoCreatePage['body']),
        'username' => 'demo',
        'name' => 'Demo account',
        'email' => 'demo@example.test',
        'role' => 'demo',
        'farms' => '1',
        'active' => '1',
        'two_factor' => '0',
        'password' => 'DemoPass123',
        'password_confirm' => 'DemoPass123',
    ]);
    $demoRow = $pdo->query("SELECT * FROM `{$prefix}users` WHERE username = 'demo'")->fetch();
    $seedCounts = [];
    foreach ([
        'features', 'livestock', 'records', 'reminders', 'rainfall', 'treatment_rules',
        'photos', 'share_links', 'backup_snapshots', 'api_tokens', 'webhooks', 'notification_deliveries',
    ] as $seedTable) {
        $seedCounts[$seedTable] = (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}{$seedTable}`")->fetchColumn();
    }
    $check(
        'install seeds a full example farm without a public demo account',
        $demoRowBefore === false
            && $seedCounts['features'] === 14 && $seedCounts['livestock'] === 10
            && $seedCounts['records'] === 18 && $seedCounts['reminders'] === 6
            && $seedCounts['rainfall'] === 5 && $seedCounts['treatment_rules'] === 2
            && $seedCounts['photos'] === 2 && $seedCounts['share_links'] === 2
            && $seedCounts['backup_snapshots'] === 1 && $seedCounts['api_tokens'] === 1
            && $seedCounts['webhooks'] === 1 && $seedCounts['notification_deliveries'] === 2,
        json_encode($seedCounts),
    );
    $check(
        'manager can create a read-only demo account with a normal password',
        $demoCreate['status'] === 303 && is_array($demoRow)
            && $demoRow['role'] === 'demo' && (int) $demoRow['active'] === 1
            && $demoRow['farms'] === '[1]'
            && farm_password_verify('DemoPass123', (string) $demoRow['password_hash']),
        'status ' . $demoCreate['status'] . ' demo ' . json_encode(is_array($demoRow) ? ['role' => $demoRow['role'], 'farms' => $demoRow['farms']] : null),
    );
    $demoLoginPage = $http('demovis', 'GET', '/login');
    $demoStart = $http('demovis', 'POST', '/login', [
        'csrf_token' => $csrfFrom($demoLoginPage['body']),
        'username' => 'demo',
        'password' => 'DemoPass123',
    ]);
    $demoAuth = $http('demovis', 'GET', '/api.php?resource=auth');
    $demoCsrf = $headerValue($demoAuth['headers'], 'X-Farm-CSRF');
    $demoFeatures = $http('demovis', 'GET', '/api.php?resource=features&farm=1');
    $demoWrite = $http('demovis', 'POST', '/api.php?resource=farms', null, [
        'Content-Type: application/json',
        'X-Farm-Request: 1',
        'X-Farm-CSRF: ' . $demoCsrf,
    ], ['name' => 'Demo change']);
    $check(
        'the demo role signs in read-only and blocks farm changes',
        $demoStart['status'] === 303
            && parse_url($headerValue($demoStart['headers'], 'Location'), PHP_URL_PATH) === '/'
            && $demoAuth['status'] === 200
            && ($demoAuth['json']['user']['role'] ?? '') === 'demo'
            && $demoFeatures['status'] === 200
            && $demoWrite['status'] === 403
            && str_contains((string) ($demoWrite['json']['error'] ?? ''), 'demo account is read-only'),
        'start ' . $demoStart['status'] . ' auth ' . $demoAuth['status'] . ' write ' . $demoWrite['status'],
    );
    $demoPrefs = $http('demovis', 'GET', '/preferences');
    $demoAccount = $http('demovis', 'GET', '/account');
    $check(
        'the demo role gets no site settings on the settings page',
        $demoPrefs['status'] === 302
            && parse_url($headerValue($demoPrefs['headers'], 'Location'), PHP_URL_PATH) === '/account'
            && $demoAccount['status'] === 200
            && str_contains($demoAccount['body'], '<h1 id="settings-title">Settings</h1>')
            && !str_contains($demoAccount['body'], 'id="site-settings-title"')
            && !str_contains($demoAccount['body'], 'id="login-bg-stage"'),
        'prefs ' . $demoPrefs['status'] . ' account ' . $demoAccount['status'],
    );
    $seedPhotoRows = $pdo->query(
        "SELECT entity_type, caption, data_url, thumb_url, file_path, taken_at FROM `{$prefix}photos` ORDER BY id"
    )->fetchAll();
    $seedPhotoOk = count($seedPhotoRows) === 2;
    $seedPhotoKinds = [];
    foreach ($seedPhotoRows as $seedPhoto) {
        $seedPhotoKinds[] = (string) $seedPhoto['entity_type'];
        $dataUrl = (string) $seedPhoto['data_url'];
        $encoded = str_starts_with($dataUrl, 'data:image/jpeg;base64,')
            ? base64_decode(substr($dataUrl, strlen('data:image/jpeg;base64,')), true) : false;
        if (!is_string($encoded) || strlen($encoded) < 20
            || !str_starts_with((string) $seedPhoto['thumb_url'], 'data:image/jpeg;base64,')
            || (string) $seedPhoto['file_path'] !== ''
            || (string) $seedPhoto['caption'] === ''
            || (string) $seedPhoto['taken_at'] === '') {
            $seedPhotoOk = false;
        }
    }
    sort($seedPhotoKinds);
    $demoPhotos = $http('demovis', 'GET', '/api.php?resource=photos&farm=1&all=1');
    $demoPhotoItems = is_array($demoPhotos['json']) ? $demoPhotos['json'] : [];
    $demoPhotoThumbs = $http('demovis', 'GET', '/api.php?resource=photos&farm=1&all=1&thumbs=1');
    $demoPhotoThumbItems = is_array($demoPhotoThumbs['json']) ? $demoPhotoThumbs['json'] : [];
    $demoPhotosWithImages = $http('demovis', 'GET', '/api.php?resource=photos&farm=1&all=1&images=1');
    $demoPhotoImageItems = is_array($demoPhotosWithImages['json']) ? $demoPhotosWithImages['json'] : [];
    $photoId = (int) ($demoPhotoItems[0]['id'] ?? 0);
    $demoPhotoOne = $http('demovis', 'GET', '/api.php?resource=photos&farm=1&id=' . $photoId);
    $demoPhotoOneRow = is_array($demoPhotoOne['json']) ? $demoPhotoOne['json'] : [];
    $demoPhotoMissing = $http('demovis', 'GET', '/api.php?resource=photos&farm=1&id=999999');
    $photoPageApiOk = $demoPhotos['status'] === 200 && count($demoPhotoItems) === 2
        && $demoPhotoMissing['status'] === 404
        && $demoPhotoThumbs['status'] === 200 && count($demoPhotoThumbItems) === 2
        && $demoPhotosWithImages['status'] === 200 && count($demoPhotoImageItems) === 2
        && $demoPhotoOne['status'] === 200 && (int) ($demoPhotoOneRow['id'] ?? 0) === $photoId
        && !array_key_exists('thumb_url', $demoPhotoItems[0] ?? [])
        && !array_key_exists('data_url', $demoPhotoItems[0] ?? []);
    foreach ($demoPhotoThumbItems as $photoThumbRow) {
        if (!str_starts_with((string) ($photoThumbRow['thumb_url'] ?? ''), 'data:image/')
            || array_key_exists('data_url', $photoThumbRow)
            || (string) ($photoThumbRow['entity_name'] ?? '') === '') {
            $photoPageApiOk = false;
        }
    }
    foreach ($demoPhotoImageItems as $photoImageRow) {
        if (!str_starts_with((string) ($photoImageRow['thumb_url'] ?? ''), 'data:image/')
            || (string) ($photoImageRow['data_url'] ?? '') === ''
            || (string) ($photoImageRow['entity_name'] ?? '') === '') {
            $photoPageApiOk = false;
        }
    }
    if (!str_starts_with((string) ($demoPhotoOneRow['thumb_url'] ?? ''), 'data:image/')
        || (string) ($demoPhotoOneRow['data_url'] ?? '') === ''
        || (string) ($demoPhotoOneRow['entity_name'] ?? '') === '') {
        $photoPageApiOk = false;
    }
    $check(
        'the photos page API lists thumbnails first and returns full images on demand',
        $photoPageApiOk,
        'thumbs ' . $demoPhotoThumbs['status'] . ' images ' . $demoPhotosWithImages['status']
            . ' one ' . $demoPhotoOne['status'] . ' missing ' . $demoPhotoMissing['status']
            . ' items ' . json_encode($demoPhotoThumbItems),
    );
    $seedShareRows = $pdo->query(
        "SELECT label, layers, hide_notes, expires_at, revoked_at FROM `{$prefix}share_links` ORDER BY id"
    )->fetchAll();
    $seedShareOk = count($seedShareRows) === 2;
    foreach ($seedShareRows as $index => $seedShare) {
        if ($seedShare['revoked_at'] !== null
            || $seedShare['expires_at'] !== null
            || (string) $seedShare['label'] === ''
            || (string) $seedShare['layers'] === '') {
            $seedShareOk = false;
        }
        if ($index === 1 && (int) $seedShare['hide_notes'] !== 1) {
            $seedShareOk = false;
        }
    }
    $snapshotRow = $pdo->query(
        "SELECT reason, created_by, payload FROM `{$prefix}backup_snapshots` ORDER BY id DESC LIMIT 1"
    )->fetch();
    $snapshotPayload = is_array($snapshotRow) ? json_decode((string) $snapshotRow['payload'], true) : null;
    $seedSnapshotOk = is_array($snapshotPayload)
        && ($snapshotRow['reason'] ?? '') === 'Example snapshot after setup'
        && ($snapshotRow['created_by'] ?? '') === 'Demo data'
        && count(is_array($snapshotPayload['photos'] ?? null) ? $snapshotPayload['photos'] : []) === 2
        && count(is_array($snapshotPayload['features'] ?? null) ? $snapshotPayload['features'] : []) === 14
        && count(is_array($snapshotPayload['animals'] ?? null) ? $snapshotPayload['animals'] : []) === 10;
    $tokenRow = $pdo->query(
        "SELECT label, scope, expires_at, revoked_at FROM `{$prefix}api_tokens` LIMIT 1"
    )->fetch();
    $hookRow = $pdo->query(
        "SELECT label, url, active, last_status, last_called_at FROM `{$prefix}webhooks` LIMIT 1"
    )->fetch();
    $seedTokenOk = is_array($tokenRow) && $tokenRow['label'] === 'Weather app (example)'
        && $tokenRow['scope'] === 'read' && $tokenRow['revoked_at'] === null
        && $tokenRow['expires_at'] === null;
    $seedHookOk = is_array($hookRow) && $hookRow['label'] === 'Farm alerts (example)'
        && str_starts_with((string) $hookRow['url'], 'https://alerts.example.test/')
        && (int) $hookRow['active'] === 1 && (int) $hookRow['last_status'] === 200
        && $hookRow['last_called_at'] !== null;
    $alertRows = $pdo->query(
        "SELECT channel, status, item_count FROM `{$prefix}notification_deliveries` ORDER BY id"
    )->fetchAll();
    $seedAlertOk = count($alertRows) === 2;
    foreach ($alertRows as $alertRow) {
        if (!in_array($alertRow['channel'], ['email', 'webhook'], true)
            || $alertRow['status'] !== 'sent' || (int) $alertRow['item_count'] !== 2) {
            $seedAlertOk = false;
        }
    }
    $alertSentAt = $pdo->query("SELECT value FROM `{$prefix}meta` WHERE name = 'notify_sent_at:1'")->fetchColumn();
    $seedAlertOk = $seedAlertOk && is_string($alertSentAt) && $alertSentAt !== '';
    $shareResponse = $http('admin2', 'GET', '/api.php?resource=share&farm=1');
    $shareListStatus = $shareResponse['status'];
    $shareList = $shareResponse['json'];
    $snapshotResponse = $http('admin2', 'GET', '/api.php?resource=backup&farm=1&list=1');
    $snapshotListStatus = $snapshotResponse['status'];
    $snapshotList = $snapshotResponse['json'];
    $seedTokenResponse = $http('admin2', 'GET', '/api.php?resource=api-tokens&farm=1');
    $seedTokenListStatus = $seedTokenResponse['status'];
    $seedTokenList = $seedTokenResponse['json'];
    $seedHookResponse = $http('admin2', 'GET', '/api.php?resource=webhooks&farm=1');
    $seedHookListStatus = $seedHookResponse['status'];
    $seedHookList = $seedHookResponse['json'];
    $seedAlertResponse = $http('admin2', 'GET', '/api.php?resource=notifications&farm=1');
    $seedAlertListStatus = $seedAlertResponse['status'];
    $seedAlertList = $seedAlertResponse['json'];
    $listedShares = is_array($shareList) ? array_filter(
        $shareList,
        static fn ($row): bool => is_array($row) && ($row['active'] ?? false) === true,
    ) : [];
    $listedSnapshots = is_array($snapshotList['snapshots'] ?? null) ? $snapshotList['snapshots'] : [];
    $listedTokens = is_array($seedTokenList) ? $seedTokenList : [];
    $listedHooks = is_array($seedHookList) ? $seedHookList : [];
    $listedAlerts = is_array($seedAlertList['recent_deliveries'] ?? null) ? $seedAlertList['recent_deliveries'] : [];
    $alertChannels = [];
    foreach ($listedAlerts as $row) {
        $alertChannels[] = (string) ($row['channel'] ?? '') . ':' . (string) ($row['status'] ?? '');
    }
    sort($alertChannels);
    $phpShareRows = $shareListStatus === 200 && count($listedShares) === 2;
    $check(
        'the example farm shows photo, share, backup, token, webhook and alert examples',
        $seedPhotoOk && $seedPhotoKinds === ['animal', 'feature']
            && $demoPhotos['status'] === 200 && count($demoPhotoItems) === 2
            && $seedShareOk && $phpShareRows
            && $snapshotListStatus === 200 && count($listedSnapshots) === 1
            && ($listedSnapshots[0]['reason'] ?? '') === 'Example snapshot after setup'
            && $seedSnapshotOk
            && $seedTokenOk && $seedTokenListStatus === 200
            && count($listedTokens) === 1 && ($listedTokens[0]['label'] ?? '') === 'Weather app (example)'
            && $seedHookOk && $seedHookListStatus === 200
            && count($listedHooks) === 1 && ($listedHooks[0]['label'] ?? '') === 'Farm alerts (example)'
            && $seedAlertOk && $seedAlertListStatus === 200
            && $alertChannels === ['email:sent', 'webhook:sent'],
        'status '
            . "share {$shareListStatus} snapshot {$snapshotListStatus} token {$seedTokenListStatus} hook {$seedHookListStatus} alert {$seedAlertListStatus}"
            . ', photos ' . json_encode($seedPhotoRows) . ', shares ' . json_encode($shareList)
            . ', snapshots ' . json_encode($snapshotList) . ', tokens ' . json_encode($listedTokens)
            . ', hooks ' . json_encode($listedHooks) . ', alerts ' . json_encode($listedAlerts)
            . ', counts ' . json_encode($seedCounts),
    );
    $pdo->exec("UPDATE `{$prefix}share_links` SET last_ip = '203.0.113.9', open_count = 1, last_used_at = NOW() WHERE farm_id = 1");
    $demoShare = $http('demovis', 'GET', '/api.php?resource=share&farm=1');
    $demoSnapshots = $http('demovis', 'GET', '/api.php?resource=backup&farm=1&list=1');
    $demoFullBackup = $http('demovis', 'GET', '/api.php?resource=backup&farm=1');
    $demoAccountApis = [];
    foreach (['sessions', 'auth-log', 'api-tokens', 'webhooks'] as $demoResource) {
        $demoAccountApis[$demoResource] = $http('demovis', 'GET', '/api.php?resource=' . $demoResource . '&farm=1');
    }
    $demoShareLinks = is_array($demoShare['json']) ? $demoShare['json'] : [];
    $demoShareSafe = $demoShare['status'] === 200 && count($demoShareLinks) === 2;
    foreach ($demoShareLinks as $demoShareLink) {
        if (($demoShareLink['last_ip'] ?? null) !== ''
            || !array_key_exists('expires_at', $demoShareLink) || $demoShareLink['expires_at'] !== null) {
            $demoShareSafe = false;
        }
    }
    $demoSnapshotList = is_array($demoSnapshots['json']['snapshots'] ?? null) ? $demoSnapshots['json']['snapshots'] : [];
    $demoAccountApisBlocked = true;
    foreach ($demoAccountApis as $demoResponse) {
        $demoAccountApisBlocked = $demoAccountApisBlocked && $demoResponse['status'] === 403
            && str_contains((string) ($demoResponse['json']['error'] ?? ''), 'demo account cannot open account data');
    }
    $check(
        'the demo account can view example share links and snapshots but no account data',
        $demoShareSafe
            && $demoSnapshots['status'] === 200 && count($demoSnapshotList) === 1
            && $demoFullBackup['status'] === 403
            && $demoAccountApisBlocked,
        'share ' . $demoShare['status'] . ' snapshots ' . $demoSnapshots['status'] . ' full backup ' . $demoFullBackup['status']
            . ' apis ' . json_encode(array_map(static fn (array $x): int => $x['status'], $demoAccountApis))
            . ' shares ' . json_encode($demoShareLinks),
    );
    $adminAuthForFarm = $http('admin2', 'GET', '/api.php?resource=auth');
    $adminCsrfForFarm = $headerValue($adminAuthForFarm['headers'], 'X-Farm-CSRF');
    $secondFarm = $http('admin2', 'POST', '/api.php?resource=farms', null, [
        'Content-Type: application/json',
        'X-Farm-Request: 1',
        'X-Farm-CSRF: ' . $adminCsrfForFarm,
    ], ['name' => 'Second Farm']);
    $secondFarmId = (int) ($secondFarm['json']['id'] ?? 0);
    $demoOtherFarm = $http('demovis', 'GET', '/api.php?resource=features&farm=' . $secondFarmId);
    $demoFarmList = $http('demovis', 'GET', '/api.php?resource=farms');
    $demoFarmIds = is_array($demoFarmList['json'])
        ? array_map(static fn ($farm): int => (int) ($farm['id'] ?? 0), $demoFarmList['json'])
        : [];
    $demoAdminPages = [
        'users' => $http('demovis', 'GET', '/users'),
        'add user' => $http('demovis', 'GET', '/users/add'),
        'features' => $http('demovis', 'POST', '/features'),
    ];
    $demoAdminBlocked = true;
    foreach ($demoAdminPages as $demoAdminPage) {
        $demoAdminBlocked = $demoAdminBlocked && $demoAdminPage['status'] === 403;
    }
    $check(
        'the demo account is limited to the example farm and cannot open admin pages',
        $secondFarm['status'] === 201 && $secondFarmId > 0
            && $demoOtherFarm['status'] === 403
            && $demoFarmList['status'] === 200 && $demoFarmIds === [1]
            && $demoAdminBlocked,
        'second farm ' . $secondFarm['status'] . ' other ' . $demoOtherFarm['status']
            . ' farms ' . json_encode($demoFarmIds) . ' pages ' . json_encode(array_map(static fn (array $x): int => $x['status'], $demoAdminPages)),
    );
    $demoLogoutLogin = $http('demologout', 'GET', '/login');
    $http('demologout', 'POST', '/login', [
        'csrf_token' => $csrfFrom($demoLogoutLogin['body']),
        'username' => 'demo',
        'password' => 'DemoPass123',
    ]);
    $demoLogoutPage = $http('demologout', 'GET', '/logout');
    $demoLogout = $http('demologout', 'POST', '/logout', ['csrf_token' => $csrfFrom($demoLogoutPage['body'])]);
    $demoAfterLogout = $http('demologout', 'GET', '/api.php?resource=auth');
    $check(
        'the demo account can sign out like a normal account',
        $demoLogoutPage['status'] === 200
            && str_contains($demoLogoutPage['body'], 'Sign out')
            && $demoLogout['status'] === 303
            && $headerValue($demoLogout['headers'], 'Location') === 'http://127.0.0.1:' . $port . '/login?logged_out=1'
            && $demoAfterLogout['status'] === 401,
        'page ' . $demoLogoutPage['status'] . ' post ' . $demoLogout['status']
            . ' location ' . $headerValue($demoLogout['headers'], 'Location') . ' api ' . $demoAfterLogout['status'],
    );
    $styleCss = (string) file_get_contents($root . '/assets/style.css');
    $editorJs = (string) file_get_contents($root . '/assets/editor.js');
    $check(
        'read-only style keeps the Sign out control visible',
        str_contains($styleCss, '.fe-app.is-readonly .fe-left .fe-mini:not([data-action="sign-out"])')
            && str_contains($styleCss, '.fe-app.is-readonly .fe-theme-row [data-action="sign-out"]'),
    );
    $check(
        'editor script has the demo view text, clean login links and read-only share list',
        str_contains($editorJs, 'Read-only example farm. You can look at the map and print it. Use Sign out to leave.')
            && str_contains($editorJs, 'login?logged_out=1')
            && str_contains($editorJs, 'login?expired=1')
            && !str_contains($editorJs, 'login.php?logged_out=1')
            && !str_contains($editorJs, 'login.php?expired=1')
            && str_contains($editorJs, 'state.permissions.edit && !state.readOnly')
            && !str_contains($editorJs, 'state.readOnly || state.offline || navigator.onLine === false')
            && str_contains($editorJs, 'if (!state.permissions.edit && !serverRole)')
            && str_contains($editorJs, "'.fe-left .fe-mini:not([data-action=\"sign-out\"])'")
            && str_contains($editorJs, "serverRole && serverRole !== 'demo'"),
    );
    $demoAccountPage = $http('demovis', 'GET', '/account');
    $demoAccountPost = $http('demovis', 'POST', '/account', [
        'csrf_token' => $csrfFrom($demoAccountPage['body']),
        'action' => 'profile',
        'name' => 'Changed demo',
        'email' => 'demo@example.test',
    ]);
    $demoNameAfter = (string) $pdo->query("SELECT name FROM `{$prefix}users` WHERE username = 'demo'")->fetchColumn();
    $check(
        'the demo account cannot change account settings',
        $demoAccountPage['status'] === 200
            && str_contains($demoAccountPage['body'], 'The demo account is read-only.')
            && !str_contains($demoAccountPage['body'], 'Change password')
            && $demoAccountPost['status'] === 403
            && $demoNameAfter === 'Demo account',
        'page ' . $demoAccountPage['status'] . ' post ' . $demoAccountPost['status'],
    );
    $usersPage = $http('admin2', 'GET', '/users');
    $demoEdit = $http('admin2', 'GET', '/users/' . (int) $demoRow['id']);
    $check(
        'manager users page lists the read-only demo account and role',
        $usersPage['status'] === 200 && str_contains($usersPage['body'], 'demo')
            && $demoEdit['status'] === 200
            && str_contains($demoEdit['body'], 'Demo accounts can view every feature but cannot change farm data.')
            && preg_match('/<option value="demo" selected>/', $demoEdit['body']) === 1,
        'status ' . $usersPage['status'] . ' edit ' . $demoEdit['status'],
    );

    /* An upgraded database does not recreate a demo account or expose a demo button. */
    $pdo->exec("DELETE FROM `{$prefix}users` WHERE username = 'demo'");
    $upgradeAccounts = new FarmAccounts($pdo, $prefix, $config);
    $upgradeAccounts->ensureDefaults();
    $upgradedDemoRow = $pdo->query("SELECT * FROM `{$prefix}users` WHERE username = 'demo'")->fetch();
    $upgradeLogin = $http('upgradeguest', 'GET', '/login');
    $upgradePost = $http('upgradeguest', 'POST', '/login', [
        'csrf_token' => $csrfFrom($upgradeLogin['body']),
        'demo' => '1',
    ]);
    $check(
        'an upgraded database has no demo account or public demo button',
        $upgradedDemoRow === false
            && $upgradePost['status'] === 401
            && stripos($upgradeLogin['body'], 'demo') === false,
        'status ' . $upgradeLogin['status'] . ' post ' . $upgradePost['status'],
    );
} catch (Throwable $error) {
    $check('the check completes', false, $error->getMessage());
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc, 15);
        @proc_close($proc);
    }
    if ($pdo instanceof PDO) {
        $pdo = null;
    }
    if (isset($config) && $tempDb !== $farmDb && preg_match('/^farm_standalone_check_[a-f0-9]+$/', $tempDb)) {
        try {
            $server = new PDO($serverDsn, (string) $config['user'], (string) $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
        } catch (Throwable $dropError) {
            fwrite(STDERR, 'Could not drop the temporary database: ' . $dropError->getMessage() . "\n");
        }
    }
    $removeDir($tempRoot);
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'STANDALONE CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
