<?php
declare(strict_types=1);

/*
 * Real-API browser check runner.
 * Run: php tests/real-api/run.php
 *
 * It creates a temporary database, copies the app files to a temporary web
 * root without config.local.php, starts a temporary PHP server with the
 * FARM_DSN/FARM_DB_USER/FARM_DB_PASSWORD/FARM_TABLE_PREFIX environment
 * variables, runs headless Chrome on tests/real-api/check.html, then stops the
 * server, drops the temporary database and removes all temporary files.
 * It never opens or changes the real farm database.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

$root = dirname(__DIR__, 2);
$config = require $root . '/core/config.php';
$dsn = (string) ($config['dsn'] ?? '');
$prefix = (string) ($config['prefix'] ?? 'farm_');
preg_match('/dbname=([^;]+)/', $dsn, $match);
$farmDb = $match[1] ?? '';
$serverDsn = trim((string) preg_replace('/dbname=[^;]*;?/', '', $dsn), ';');
if ($farmDb === '' || $serverDsn === '') {
    fwrite(STDERR, "config.php does not give a database connection.\n");
    exit(1);
}

$suffix = bin2hex(random_bytes(4));
$tempDb = 'pasture_realapi_check_' . $suffix;
$tempDsn = preg_match('/dbname=/', $dsn)
    ? (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $tempDb, $dsn)
    : rtrim($dsn, ';') . ';dbname=' . $tempDb;
$webRoot = sys_get_temp_dir() . '/farm-real-api-web-' . $suffix;
$uploadDir = sys_get_temp_dir() . '/farm-real-api-uploads-' . $suffix;
$profileDir = sys_get_temp_dir() . '/farm-real-api-chrome-' . $suffix;
$serverLog = sys_get_temp_dir() . '/farm-real-api-server-' . $suffix . '.log';
$chromeLog = sys_get_temp_dir() . '/farm-real-api-chrome-' . $suffix . '.log';

$removeDir = static function (string $dir) use (&$removeDir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path) && !is_link($path)) {
            $removeDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
};

$copyDir = static function (string $from, string $to) use (&$copyDir): void {
    if (!is_dir($to) && !mkdir($to, 0777, true) && !is_dir($to)) {
        throw new RuntimeException('Could not make folder ' . $to);
    }
    foreach (scandir($from) ?: [] as $item) {
        if ($item === '.' || $item === '..' || $item === 'config.local.php') {
            continue;
        }
        $source = $from . '/' . $item;
        $target = $to . '/' . $item;
        if (is_dir($source)) {
            $copyDir($source, $target);
        } elseif (!copy($source, $target)) {
            throw new RuntimeException('Could not copy ' . $source);
        }
    }
};

$server = null;
$proc = null;
$pdo = null;
$status = 1;
$failures = [];

try {
    if ($tempDb === $farmDb || !preg_match('/^pasture_realapi_check_[a-f0-9]+$/', $tempDb)) {
        throw new RuntimeException('The temporary database name is not safe: ' . $tempDb);
    }

    $pdo = new PDO($serverDsn, $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $pdo->exec("CREATE DATABASE `{$tempDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    if (!mkdir($webRoot, 0777, true) && !is_dir($webRoot)) {
        throw new RuntimeException('Could not make the temporary web root.');
    }
    if (!mkdir($webRoot . '/core', 0777, true) && !is_dir($webRoot . '/core')) {
        throw new RuntimeException('Could not make the core folder.');
    }
    foreach (['api.php', 'config.php'] as $file) {
        if (!copy($root . '/core/' . $file, $webRoot . '/core/' . $file)) {
            throw new RuntimeException('Could not copy core/' . $file);
        }
    }
    file_put_contents($webRoot . '/api.php', "<?php\nrequire __DIR__ . '/core/api.php';\n");
    foreach (['assets', 'vendor', 'icons', 'lib'] as $dir) {
        $copyDir($root . '/' . $dir, $webRoot . '/' . $dir);
    }
    if (!mkdir($webRoot . '/tests/real-api', 0777, true) && !is_dir($webRoot . '/tests/real-api')) {
        throw new RuntimeException('Could not make the temp test folder.');
    }
    if (!copy(__DIR__ . '/check.html', $webRoot . '/tests/real-api/check.html')) {
        throw new RuntimeException('Could not copy check.html');
    }
    if (!mkdir($uploadDir, 0777, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Could not make the temporary upload folder.');
    }
    if (!mkdir($profileDir, 0777, true) && !is_dir($profileDir)) {
        throw new RuntimeException('Could not make the temporary Chrome folder.');
    }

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
    $env['FARM_UPLOAD_DIR'] = $uploadDir;
    $env['FARM_AUTH_MODE'] = 'login';
    $env['FARM_AUTH_USERS'] = json_encode([
        'check-manager' => [
            'name' => 'Check Manager',
            'password_hash' => password_hash('check-pass-123', PASSWORD_DEFAULT),
            'role' => 'manager',
            'farms' => '*',
        ],
    ], JSON_UNESCAPED_SLASHES);
    $env['FARM_SESSION_NAME'] = 'farm_real_api_check_session';

    $proc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $webRoot],
        [
            0 => ['pipe', 'r'],
            1 => ['file', $serverLog, 'a'],
            2 => ['file', $serverLog, 'a'],
        ],
        $pipes,
        $webRoot,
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
        $raw = @file_get_contents($base . '/api.php?resource=auth', false, $context);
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

    $chrome = getenv('CHROME') ?: '';
    if ($chrome === '' || !is_executable($chrome)) {
        $found = trim((string) shell_exec('command -v google-chrome 2>/dev/null || command -v chromium 2>/dev/null || command -v chromium-browser 2>/dev/null'));
        $chrome = $found !== '' ? $found : '/usr/bin/google-chrome';
    }
    if (!is_executable($chrome)) {
        throw new RuntimeException('Chrome was not found. Set CHROME to the browser program.');
    }

    $chromeProc = proc_open(
        [
            $chrome,
            '--headless=new',
            '--no-sandbox',
            '--disable-gpu',
            '--user-data-dir=' . $profileDir,
            '--window-size=1440,1000',
            '--virtual-time-budget=90000',
            '--dump-dom',
            $base . '/tests/real-api/check.html',
        ],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', $chromeLog, 'a'],
        ],
        $chromePipes,
    );
    if (!is_resource($chromeProc)) {
        throw new RuntimeException('Could not start Chrome.');
    }
    if (isset($chromePipes[0]) && is_resource($chromePipes[0])) {
        fclose($chromePipes[0]);
    }
    $dom = (string) stream_get_contents($chromePipes[1]);
    fclose($chromePipes[1]);
    $chromeCode = proc_close($chromeProc);
    if ($chromeCode !== 0 || trim($dom) === '') {
        throw new RuntimeException('Chrome did not return the page. Exit ' . $chromeCode . '. ' . @file_get_contents($chromeLog));
    }

    $title = '';
    if (preg_match('#<title>(.*?)</title>#s', $dom, $titleMatch)) {
        $title = html_entity_decode(trim($titleMatch[1]));
    }
    $output = '';
    if (preg_match('#<pre id="check-output">(.*?)</pre>#s', $dom, $outMatch)) {
        $output = html_entity_decode($outMatch[1]);
    }
    $lines = $output === '' ? [] : explode("\n", $output);
    echo $title . "\n";
    foreach ($lines as $line) {
        echo $line . "\n";
        if (str_starts_with($line, 'FAIL')) {
            $failures[] = $line;
        }
    }
    if ($title === '' || $lines === []) {
        throw new RuntimeException('The browser check gave no result. ' . substr(strip_tags($dom), 0, 500));
    }
    $status = (str_ends_with($title, ' PASS') && $failures === []) ? 0 : 1;
} catch (Throwable $error) {
    fwrite(STDERR, 'Real API browser check error: ' . $error->getMessage() . "\n");
    $status = 1;
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc, 15);
        @proc_close($proc);
    }
    if ($pdo instanceof PDO) {
        try {
            if ($tempDb !== $farmDb && preg_match('/^pasture_realapi_check_[a-f0-9]+$/', $tempDb)) {
                $pdo->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
            }
        } catch (Throwable $dropError) {
            fwrite(STDERR, 'Could not drop the temporary database: ' . $dropError->getMessage() . "\n");
            $status = 1;
        }
    }
    $removeDir($webRoot);
    $removeDir($uploadDir);
    $removeDir($profileDir);
    @unlink($serverLog);
    @unlink($chromeLog);
}

exit($status);
