<?php
declare(strict_types=1);

/*
 * Real-server check for sign-in limits, session expiry, share links, audit log,
 * change feed, storage usage and photo quota.
 * Run: php tests/auth-hardening-check.php
 *
 * It makes a temporary database, upload folder and PHP server, then removes
 * everything it made. It never opens the farm database.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

require_once dirname(__DIR__) . '/lib/FarmStore.php';
require_once dirname(__DIR__) . '/lib/FarmAccess.php';

$config = require dirname(__DIR__) . '/core/config.php';
$dsn = (string) ($config['dsn'] ?? '');
$prefix = (string) ($config['prefix'] ?? 'farm_');
preg_match('/dbname=([^;]+)/', $dsn, $match);
$farmDb = $match[1] ?? '';
$serverDsn = trim((string) preg_replace('/dbname=[^;]*;?/', '', $dsn), ';');
$root = dirname(__DIR__);
$tempDb = 'pasture_auth_check_' . bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . '/farm-auth-check-' . bin2hex(random_bytes(4));
$uploadDir = $tempRoot . '/uploads';
$serverLog = $tempRoot . '/server.log';
$pdo = null;
$proc = null;

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' :: ' . $detail);
};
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
    $server = new PDO($serverDsn, $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $server->exec("CREATE DATABASE `{$tempDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $tempDsn = preg_match('/dbname=/', $dsn)
        ? (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $tempDb, $dsn)
        : rtrim($dsn, ';') . ';dbname=' . $tempDb;
    $pdo = new PDO($tempDsn, $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $setup = new FarmStore($pdo, $prefix, $config);
    $setup->ensureSchema();
    $setup->seedIfEmpty();
    $pdo->exec("UPDATE `{$prefix}livestock` SET eid = eid WHERE farm_id = 1");

    if (!mkdir($tempRoot . '/lib', 0777, true) && !is_dir($tempRoot . '/lib')) {
        throw new RuntimeException('Could not make the temporary folder.');
    }
    if (!mkdir($uploadDir, 0777, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Could not make the upload folder.');
    }
    if (!mkdir($tempRoot . '/core', 0777, true) && !is_dir($tempRoot . '/core')) {
        throw new RuntimeException('Could not make the core folder.');
    }
    foreach (['api.php', 'config.php'] as $file) {
        if (!copy($root . '/core/' . $file, $tempRoot . '/core/' . $file)) {
            throw new RuntimeException('Could not copy core/' . $file);
        }
    }
    file_put_contents($tempRoot . '/api.php', "<?php\nrequire __DIR__ . '/core/api.php';\n");
    foreach (['FarmStore.php', 'FarmApi.php', 'FarmAccounts.php', 'FarmMail.php', 'FarmAccess.php', 'password_compat.php', 'geometry.php'] as $file) {
        if (!copy($root . '/lib/' . $file, $tempRoot . '/lib/' . $file)) {
            throw new RuntimeException('Could not copy lib/' . $file);
        }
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

    $users = [
        'manager' => [
            'name' => 'Manager One',
            'password_hash' => password_hash('manager-pass', PASSWORD_DEFAULT),
            'role' => 'manager',
            'farms' => '*',
        ],
        'editor' => [
            'name' => 'Editor Two',
            'password_hash' => password_hash('editor-pass', PASSWORD_DEFAULT),
            'role' => 'editor',
            'farms' => [1],
        ],
    ];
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
    $env['FARM_AUTH_USERS'] = json_encode($users, JSON_UNESCAPED_SLASHES);
    $env['FARM_SESSION_NAME'] = 'farm_auth_check_' . bin2hex(random_bytes(3));
    $env['FARM_AUTH_MAX_FAILED'] = '2';
    $env['FARM_AUTH_LOCKOUT_SECONDS'] = '2';
    $env['FARM_AUTH_IP_MAX_FAILED'] = '5';
    $env['FARM_AUTH_IP_LOCKOUT_SECONDS'] = '2';
    $env['FARM_AUTH_IDLE_TIMEOUT'] = '8';
    $env['FARM_AUTH_ABSOLUTE_TIMEOUT'] = '3600';
    $env['FARM_PHOTO_QUOTA_BYTES'] = '800';
    unset($env['FARM_SHARE_SECRET']);

    $proc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $tempRoot],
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

    $cookies = [];
    $csrfTokens = [];
    $http = static function (string $who, string $method, string $path, ?array $body = null, array $headers = []) use ($base, &$cookies, &$csrfTokens, $tempRoot): array {
        $ch = curl_init($base . $path);
        $cookie = $cookies[$who] ?? ($tempRoot . '/cookie-' . preg_replace('/[^a-z0-9_-]/i', '-', $who) . '.txt');
        $cookies[$who] = $cookie;
        $headerList = ['Content-Type: application/json'];
        foreach ($headers as $key => $value) {
            $headerList[] = $key . ': ' . $value;
        }
        if (!in_array($method, ['GET', 'HEAD'], true) && !array_key_exists('X-Farm-CSRF', $headers) && !empty($csrfTokens[$who])) {
            $headerList[] = 'X-Farm-CSRF: ' . $csrfTokens[$who];
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => $headerList,
            CURLOPT_COOKIEJAR => $cookie,
            CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_TIMEOUT => 10,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $responseHeaders = substr($raw, 0, $headerSize);
        $responseBody = substr($raw, $headerSize);
        curl_close($ch);
        if (preg_match('/^X-Farm-CSRF:\s*([A-Fa-f0-9]+)\s*$/mi', $responseHeaders, $tokenMatch)) {
            $csrfTokens[$who] = $tokenMatch[1];
        }
        $decoded = json_decode($responseBody, true);
        return [$status, $decoded, $responseBody, $responseHeaders];
    };
    $csrf = ['X-Farm-Request' => '1'];
    $login = static function (string $who, string $username, string $password) use ($http, $csrf): array {
        return $http($who, 'POST', '/api.php?resource=auth', ['username' => $username, 'password' => $password], $csrf);
    };

    [$status, $data] = $http('guest', 'GET', '/api.php?resource=features&farm=1');
    $check('a request without a session is refused', $status === 401 && ($data['code'] ?? '') === 'auth_required', "status {$status}");

    [$status] = $login('manager', 'manager', 'wrong');
    $firstFailOk = $status === 401;
    [$status] = $login('manager', 'manager', 'wrong');
    $secondFailOk = $status === 401;
    [$lockedStatus, $lockedData, $lockedRaw, $lockedHeaders] = $login('manager', 'manager', 'wrong');
    $check(
        'failed sign-in attempts lock the account',
        $firstFailOk && $secondFailOk && $lockedStatus === 429
            && ($lockedData['code'] ?? '') === 'login_locked'
            && (int) ($lockedData['retry_after'] ?? 0) > 0
            && stripos($lockedHeaders, 'Retry-After:') !== false,
        "status {$lockedStatus}, body {$lockedRaw}",
    );
    sleep(3);
    [$status, $data] = $login('manager', 'manager', 'manager-pass');
    $check(
        'the account signs in again after the lockout ends',
        $status === 200 && ($data['user']['role'] ?? '') === 'manager',
        "status {$status}, body " . json_encode($data),
    );
    [$badCsrfStatus, $badCsrfData] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'CSRF blocked paddock', 'category' => 'pasture',
        'points' => [[-37.65, 144.75], [-37.65, 144.751], [-37.651, 144.751]],
    ], ['X-Farm-Request' => '1', 'X-Farm-CSRF' => 'bad-token']);
    $check(
        'a write without the session CSRF token is refused',
        $badCsrfStatus === 403 && ($badCsrfData['code'] ?? '') === 'csrf_failed',
        "status {$badCsrfStatus}, body " . json_encode($badCsrfData),
    );
    $ipFail1 = $login('ipguest', 'ghost1', 'wrong')[0];
    $ipFail2 = $login('ipguest', 'ghost2', 'wrong')[0];
    [$validBetween] = $login('manager2', 'manager', 'manager-pass');
    $ipFail3 = $login('ipguest', 'ghost3', 'wrong')[0];
    [$ipLockStatus, $ipLockData] = $login('ipguest', 'manager', 'manager-pass');
    $check(
        'a separate IP limit locks every username from one address',
        $ipFail1 === 401 && $ipFail2 === 401 && $validBetween === 200 && $ipFail3 === 401
            && $ipLockStatus === 429 && ($ipLockData['code'] ?? '') === 'login_locked',
        "fails {$ipFail1}/{$ipFail2}/{$validBetween}/{$ipFail3}, lock {$ipLockStatus}, body " . json_encode($ipLockData),
    );
    sleep(3);
    [$ipUnlockStatus] = $login('ipguest', 'manager', 'manager-pass');
    $check('the IP lock ends after its wait time', $ipUnlockStatus === 200, "status {$ipUnlockStatus}");
    [$managerLoginAgain] = $login('manager', 'manager', 'manager-pass');
    $check('a manager can sign in again after the IP lock', $managerLoginAgain === 200, "status {$managerLoginAgain}");

    $batchId = 'batch-check-' . bin2hex(random_bytes(4));
    $batchIds = [];
    foreach (['Batch check A', 'Batch check B'] as $batchName) {
        [$batchStatus, $batchRow] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
            'name' => $batchName, 'category' => 'pasture',
            'points' => [[-37.66, 144.76], [-37.66, 144.761], [-37.661, 144.761]],
        ], $csrf);
        if ($batchStatus === 201 && (int) ($batchRow['id'] ?? 0) > 0) {
            $batchIds[] = (int) $batchRow['id'];
        }
    }
    $batchPatched = count($batchIds) === 2;
    foreach ($batchIds as $batchFeatureId) {
        [$batchPatchStatus, $batchPatchedRow] = $http('manager', 'PATCH', '/api.php?resource=features&farm=1&id=' . $batchFeatureId, [
            'name' => 'Batch check changed ' . $batchFeatureId,
        ], $csrf + ['X-Farm-Batch' => $batchId]);
        $batchPatched = $batchPatched && $batchPatchStatus === 200 && (int) ($batchPatchedRow['id'] ?? 0) === $batchFeatureId;
    }
    [$batchHistoryStatus, $batchHistory] = $http('manager', 'GET', '/api.php?resource=history&farm=1&limit=20');
    $batchRows = is_array($batchHistory) ? array_values(array_filter($batchHistory, static fn ($row): bool =>
        ($row['batch_id'] ?? '') === $batchId)) : [];
    $batchRestorable = count($batchRows) === 2 && count(array_filter($batchRows, static fn ($row): bool =>
        ($row['batch_restorable'] ?? false) === true)) === 2;
    [$batchUndoStatus, $batchUndo] = $http('manager', 'POST', '/api.php?resource=history&farm=1', [
        'batch_id' => $batchId,
    ], $csrf);
    $batchRestored = $batchUndoStatus === 200 && (int) ($batchUndo['restored'] ?? 0) === 2;
    $batchNames = [];
    foreach ($batchIds as $batchFeatureId) {
        $stmtBatch = $pdo->prepare("SELECT name FROM `{$prefix}features` WHERE farm_id = 1 AND id = ?");
        $stmtBatch->execute([$batchFeatureId]);
        $batchNames[] = (string) $stmtBatch->fetchColumn();
    }
    $check(
        'one batch header groups edits and restores them in one request',
        $batchPatched && $batchHistoryStatus === 200 && $batchRestorable
            && $batchRestored && $batchNames === ['Batch check A', 'Batch check B'],
        json_encode(['patched' => $batchPatched, 'rows' => count($batchRows), 'undo' => $batchUndo, 'names' => $batchNames]),
    );
    $login('manager', 'manager', 'manager-pass');

    [$shareStatus, $shareData, $shareRaw] = $http('manager', 'POST', '/api.php?resource=share&farm=1', ['expires_days' => 0], $csrf);
    $token = (string) ($shareData['token'] ?? '');
    $check(
        'a manager can create a signed read-only share link',
        $shareStatus === 201 && $token !== '' && ($shareData['farm_id'] ?? 0) === 1
            && array_key_exists('expires_at', $shareData ?? []) && $shareData['expires_at'] === null,
        "status {$shareStatus}, body {$shareRaw}",
    );

    [$status, $data, $raw, $headers] = $http('shareguest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($token));
    $check(
        'a share link reads farm features without sign in',
        $status === 200 && is_array($data) && count($data) > 0
            && stripos($headers, 'X-Farm-User-Role:') === false,
        "status {$status}, body " . substr($raw, 0, 80),
    );
    [$status, $data] = $http('shareguest', 'GET', '/api.php?resource=farms&share=' . rawurlencode($token));
    $check(
        'a share link sees only its own farm',
        $status === 200 && is_array($data) && count($data) === 1 && (int) ($data[0]['id'] ?? 0) === 1,
        "status {$status}, body " . json_encode($data),
    );
    [$status, $data] = $http('shareguest', 'GET', '/api.php?resource=features&farm=2&share=' . rawurlencode($token));
    $check('a share link cannot open another farm', $status === 403 && ($data['code'] ?? '') === 'forbidden_farm', "status {$status}");
    [$beforeFeatureCount, $beforeFeatures] = $http('manager', 'GET', '/api.php?resource=features&farm=1');
    [$status, $data] = $http('shareguest', 'POST', '/api.php?resource=features&farm=1&share=' . rawurlencode($token), [
        'name' => 'Shared write try', 'category' => 'pasture',
        'points' => [[-37.65, 144.75], [-37.65, 144.751], [-37.651, 144.751]],
    ], $csrf);
    $check('a share link refuses a write', $status === 403 && ($data['code'] ?? '') === 'share_read_only', "status {$status}, body " . json_encode($data));
    [$status, $data] = $http('shareguest', 'GET', '/api.php?resource=auth-log&farm=1&share=' . rawurlencode($token));
    $check('a share link cannot read the sign-in log', $status === 403, "status {$status}");
    [$status, $data] = $http('shareguest', 'GET', '/api.php?resource=changes&farm=1&share=' . rawurlencode($token));
    $shareRevision = (string) ($data['revision'] ?? '');
    $check('a share link can read the change feed', $status === 200 && $shareRevision !== '', "status {$status}");
    [$status, $data] = $http('shareguest', 'GET', '/api.php?resource=storage&farm=1&share=' . rawurlencode($token));
    $check(
        'a share link can read storage usage',
        $status === 200 && (int) ($data['photos']['quota_bytes'] ?? 0) === 800,
        "status {$status}, body " . json_encode($data),
    );
    [$status, $data] = $http('shareguest', 'GET', '/api.php?resource=features&farm=1&share=not-a-token');
    $check('a bad share token is refused', $status === 403 && ($data['code'] ?? '') === 'share_invalid', "status {$status}");

    $secret = (string) $pdo->query("SELECT value FROM `{$prefix}meta` WHERE name = 'share_secret'")->fetchColumn();
    $expiredToken = FarmAccess::encodeShareToken(['f' => 1, 'e' => time() - 10, 'v' => 0], $secret);
    [$status, $data] = $http('shareguest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($expiredToken));
    $check('an expired share token is refused', $status === 403 && ($data['code'] ?? '') === 'share_invalid', "status {$status}");

    [$status, $data] = $http('editor', 'POST', '/api.php?resource=auth', ['username' => 'editor', 'password' => 'editor-pass'], $csrf);
    [$statusLog, $logData] = $http('editor', 'GET', '/api.php?resource=auth-log&farm=1');
    $check('an editor cannot read the sign-in log', $statusLog === 403 && ($logData['code'] ?? '') === 'forbidden_role', "status {$statusLog}");

    [$weatherEditorSave, $weatherEditorSaveData] = $http('editor', 'POST', '/api.php?resource=weather-settings&farm=1', [
        'api_key' => 'weatherkey123456',
    ], $csrf);
    [$weatherEditorClear, $weatherEditorClearData] = $http('editor', 'DELETE', '/api.php?resource=weather-settings&farm=1', null, $csrf);
    [$weatherSave, $weatherSaveData] = $http('manager', 'POST', '/api.php?resource=weather-settings&farm=1', [
        'api_key' => 'weatherkey123456',
    ], $csrf);
    [$weatherClear, $weatherClearData] = $http('manager', 'DELETE', '/api.php?resource=weather-settings&farm=1', null, $csrf);
    $check(
        'only a manager can save or clear the weather key',
        $weatherEditorSave === 403 && ($weatherEditorSaveData['code'] ?? '') === 'forbidden_role'
            && $weatherEditorClear === 403 && ($weatherEditorClearData['code'] ?? '') === 'forbidden_role'
            && $weatherSave === 200 && ($weatherSaveData['configured'] ?? false) === true
            && !str_contains(json_encode($weatherSaveData), 'weatherkey123456')
            && $weatherClear === 200 && ($weatherClearData['configured'] ?? true) === false,
        "editor save {$weatherEditorSave}, editor clear {$weatherEditorClear}, manager save {$weatherSave}, manager clear {$weatherClear}",
    );
    [$weatherEditorRefresh, $weatherEditorRefreshData] = $http('editor', 'GET', '/api.php?resource=weather&farm=1&refresh=1');
    [$weatherEditorRead, $weatherEditorReadData] = $http('editor', 'GET', '/api.php?resource=weather&farm=1');
    [$weatherManagerRefresh, $weatherManagerRefreshData] = $http('manager', 'GET', '/api.php?resource=weather&farm=1&refresh=1');
    $check(
        'only a manager can force a weather refresh and viewers can still read the forecast route',
        $weatherEditorRefresh === 403 && ($weatherEditorRefreshData['code'] ?? '') === 'forbidden_role'
            && $weatherEditorRead === 400 && str_contains(json_encode($weatherEditorReadData), 'API key')
            && $weatherManagerRefresh === 400 && str_contains(json_encode($weatherManagerRefreshData), 'API key'),
        "editor refresh {$weatherEditorRefresh} " . json_encode($weatherEditorRefreshData) . ", editor read {$weatherEditorRead} "
            . json_encode($weatherEditorReadData) . ", manager refresh {$weatherManagerRefresh} " . json_encode($weatherManagerRefreshData),
    );

    [$status, $data] = $http('manager', 'GET', '/api.php?resource=changes&farm=1');
    $revisionBefore = (string) ($data['revision'] ?? '');
    [$status, $created] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Change feed paddock', 'category' => 'pasture',
        'points' => [[-37.65, 144.75], [-37.65, 144.751], [-37.651, 144.751]],
    ], $csrf);
    $createdId = (int) ($created['id'] ?? 0);
    [$status, $data] = $http('manager', 'GET', '/api.php?resource=changes&farm=1&since=' . rawurlencode($revisionBefore));
    $revisionAfter = (string) ($data['revision'] ?? '');
    $check(
        'the change feed reports a new farm revision after a change',
        $createdId > 0 && ($data['changed'] ?? false) === true
            && $revisionAfter !== '' && $revisionAfter !== $revisionBefore
            && ($data['latest_history_id'] ?? 0) > 0,
        json_encode($data),
    );
    $http('manager', 'GET', '/api.php?resource=features&farm=1');
    [$status, $data] = $http('manager', 'GET', '/api.php?resource=changes&farm=1&since=' . rawurlencode($revisionAfter));
    $check(
        'the change feed reports no change for the same revision after a read',
        $status === 200 && ($data['changed'] ?? true) === false
            && (string) ($data['revision'] ?? '') === $revisionAfter,
        json_encode($data),
    );

    [$status, $data] = $http('manager', 'GET', '/api.php?resource=auth-log&farm=1');
    $actions = is_array($data) ? array_column($data, 'action') : [];
    $check(
        'the sign-in log records failed, locked, successful sign in and refused access',
        $status === 200 && in_array('login_failed', $actions, true) && in_array('login_locked', $actions, true)
            && in_array('login', $actions, true) && in_array('forbidden_role', $actions, true),
        json_encode(array_slice($actions, 0, 12)),
    );

    [$status, $logoutData] = $http('manager', 'DELETE', '/api.php?resource=auth', null, $csrf);
    [$status2, $afterLogout] = $http('manager', 'GET', '/api.php?resource=features&farm=1');
    $check('signing out ends the manager session', $status === 204 && $status2 === 401 && ($afterLogout['code'] ?? '') === 'auth_required', "logout {$status}, after {$status2}");
    [$status] = $login('manager', 'manager', 'manager-pass');
    [$statusShare2, $shareData2] = $http('manager', 'POST', '/api.php?resource=share&farm=1', [
        'expires_days' => 7, 'label' => 'Vet visit', 'view_name' => 'North gate',
    ], $csrf);
    $token2 = (string) ($shareData2['token'] ?? '');
    $shareId2 = (int) ($shareData2['id'] ?? 0);
    [$statusShare3, $shareData3] = $http('manager', 'POST', '/api.php?resource=share&farm=1', [
        'expires_days' => 30, 'label' => 'Family',
    ], $csrf);
    $token3 = (string) ($shareData3['token'] ?? '');
    [$listStatus, $linkList] = $http('manager', 'GET', '/api.php?resource=share&farm=1');
    $listed = is_array($linkList) ? array_column($linkList, null, 'id') : [];
    $check(
        'share links are listed with their labels and expiry state',
        $statusShare2 === 201 && $shareId2 > 0 && ($shareData2['label'] ?? '') === 'Vet visit'
            && $listStatus === 200 && isset($listed[$shareId2])
            && ($listed[$shareId2]['view_name'] ?? '') === 'North gate'
            && ($listed[$shareId2]['active'] ?? false) === true,
        "status {$listStatus}, body " . json_encode($linkList),
    );
    [$oneRevokeStatus] = $http('manager', 'DELETE', '/api.php?resource=share&farm=1&id=' . $shareId2, null, $csrf);
    [$revokedStatus, $revokedData] = $http('shareguest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($token2));
    [$otherStatus, $otherData] = $http('shareguest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($token3));
    $check(
        'revoking one share link keeps the other link working',
        $oneRevokeStatus === 204 && $revokedStatus === 403
            && ($revokedData['code'] ?? '') === 'share_invalid'
            && $otherStatus === 200 && is_array($otherData),
        "revoke {$oneRevokeStatus}, revoked {$revokedStatus}, other {$otherStatus}",
    );
    [$revokeStatus] = $http('manager', 'DELETE', '/api.php?resource=share&farm=1', null, $csrf);
    [$status] = $http('shareguest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($token3));
    [$oldStatus] = $http('shareguest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($token));
    $check(
        'revoking every share link invalidates all remaining tokens',
        $statusShare3 === 201 && $token3 !== '' && $revokeStatus === 204
            && $status === 403 && $oldStatus === 403,
        "revoke {$revokeStatus}, other {$status}, old {$oldStatus}",
    );

    $pdo->exec("DELETE FROM `{$prefix}photos`");
    [$status, $featuresList] = $http('manager', 'GET', '/api.php?resource=features&farm=1');
    $firstFeature = is_array($featuresList) && $featuresList ? (int) ($featuresList[0]['id'] ?? 0) : 0;
    $pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    [$photoStatus, $photo1] = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'feature', 'entity_id' => $firstFeature, 'caption' => 'Quota one',
        'data_url' => $pixel, 'thumb_url' => $pixel,
    ], $csrf);
    [$overStatus, $overData] = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'feature', 'entity_id' => $firstFeature, 'caption' => 'Quota two',
        'data_url' => $pixel, 'thumb_url' => $pixel,
    ], $csrf);
    [$status, $storage] = $http('manager', 'GET', '/api.php?resource=storage&farm=1');
    $check(
        'photo storage has a per-farm quota and reports its usage',
        $photoStatus === 201 && ($photo1['id'] ?? 0) > 0 && !empty($photo1['thumb_url'])
            && $overStatus === 413 && str_contains((string) ($overData['error'] ?? ''), 'photo storage limit')
            && $status === 200 && (int) ($storage['photos']['count'] ?? 0) === 1
            && (int) ($storage['photos']['bytes'] ?? 0) > 0 && (int) ($storage['photos']['quota_bytes'] ?? 0) === 800,
        "photo {$photoStatus}, over {$overStatus}, storage " . json_encode($storage),
    );

    sleep(9);
    [$status, $data] = $http('manager', 'GET', '/api.php?resource=features&farm=1');
    $check('an idle session expires', $status === 401 && ($data['code'] ?? '') === 'auth_required', "status {$status}, body " . json_encode($data));
    $status = $login('manager', 'manager', 'manager-pass')[0];
    [$statusLog, $logData] = $http('manager', 'GET', '/api.php?resource=auth-log&farm=1');
    $actions = is_array($logData) ? array_column($logData, 'action') : [];
    $check(
        'the sign-in log records the expired session and sign out',
        $status === 200 && $statusLog === 200
            && in_array('session_expired', $actions, true) && in_array('logout', $actions, true),
        json_encode(array_slice($actions, 0, 15)),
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
    if (isset($server) && $server instanceof PDO && preg_match('/^pasture_auth_check_[a-f0-9]+$/', $tempDb)) {
        $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
    }
    $removeDir($tempRoot);
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'AUTH HARDENING CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
