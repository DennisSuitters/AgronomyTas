<?php
declare(strict_types=1);

/*
 * Real-server check for server-side roles, farm access and history actors.
 * Run: php tests/access-check.php
 *
 * It makes a temporary database and a temporary web folder, starts PHP with
 * login auth enabled, then removes everything it made.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

require_once dirname(__DIR__) . '/lib/FarmStore.php';

$config = require dirname(__DIR__) . '/core/config.php';
$dsn = (string) ($config['dsn'] ?? '');
$prefix = (string) ($config['prefix'] ?? 'farm_');
preg_match('/dbname=([^;]+)/', $dsn, $match);
$farmDb = $match[1] ?? '';
$serverDsn = trim((string) preg_replace('/dbname=[^;]*;?/', '', $dsn), ';');
$root = dirname(__DIR__);
$tempDb = 'pasture_access_check_' . bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . '/farm-access-check-' . bin2hex(random_bytes(4));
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
    $setup = new FarmStore($pdo, $prefix);
    $setup->ensureSchema();
    $secondFarm = $setup->createFarm(['name' => 'Access farm two']);

    if (!mkdir($tempRoot . '/lib', 0777, true) && !is_dir($tempRoot . '/lib')) {
        throw new RuntimeException('Could not make the temporary folder.');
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
        'viewer' => [
            'name' => 'Viewer Three',
            'password_hash' => password_hash('viewer-pass', PASSWORD_DEFAULT),
            'role' => 'viewer',
            'farms' => '*',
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
    $env['FARM_AUTH_MODE'] = 'login';
    $env['FARM_AUTH_USERS'] = json_encode($users, JSON_UNESCAPED_SLASHES);
    $env['FARM_SESSION_NAME'] = 'farm_access_check_' . bin2hex(random_bytes(3));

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

    [$status, $data] = $http('guest', 'POST', '/api.php?resource=auth', ['username' => 'manager', 'password' => 'manager-pass']);
    $check('a login without the editor header is refused', $status === 403 && ($data['code'] ?? '') === 'csrf_failed', "status {$status}");

    [$status, $data] = $login('guest', 'manager', 'wrong');
    $check('a wrong password is refused', $status === 401 && ($data['code'] ?? '') === 'invalid_login', "status {$status}");

    [$status, $data] = $login('viewer', 'viewer', 'viewer-pass');
    $viewerLoginOk = $status === 200 && ($data['user']['role'] ?? '') === 'viewer';
    [$viewerReadStatus, $viewerRead] = $http('viewer', 'GET', '/api.php?resource=features&farm=1');
    [$viewerWriteStatus, $viewerWrite] = $http('viewer', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Viewer area', 'category' => 'pasture',
        'points' => [[-37.65, 144.75], [-37.65, 144.751], [-37.651, 144.751]],
    ], $csrf);
    $check(
        'a viewer can read but cannot add a feature',
        $viewerLoginOk && $viewerReadStatus === 200 && is_array($viewerRead)
            && $viewerWriteStatus === 403 && ($viewerWrite['code'] ?? '') === 'forbidden_role',
        "login {$status}, read {$viewerReadStatus}, write {$viewerWriteStatus}",
    );

    [$status, $data, $raw, $headers] = $login('editor', 'editor', 'editor-pass');
    $editorLoginOk = $status === 200 && ($data['user']['role'] ?? '') === 'editor'
        && stripos($headers, 'X-Farm-User-Role: editor') !== false;
    $areaName = 'Access check paddock ' . bin2hex(random_bytes(2));
    [$createStatus, $created] = $http('editor', 'POST', '/api.php?resource=features&farm=1', [
        'name' => $areaName, 'category' => 'pasture',
        'points' => [[-37.65, 144.75], [-37.65, 144.751], [-37.651, 144.751]],
    ], $csrf);
    $areaId = (int) ($created['id'] ?? 0);
    $check(
        'an editor can add a feature on an allowed farm',
        $editorLoginOk && $createStatus === 201 && $areaId > 0,
        "login {$status}, create {$createStatus}",
    );
    [$deleteStatus, $deleteData] = $http('editor', 'DELETE', "/api.php?resource=features&farm=1&id={$areaId}", null, $csrf);
    [$mergeStatus, $mergeData] = $http('editor', 'POST', '/api.php?resource=merge&farm=1', ['feature_ids' => [$areaId, 1]], $csrf);
    [$divideStatus, $divideData] = $http('editor', 'POST', '/api.php?resource=divide&farm=1', ['feature_id' => $areaId, 'pieces' => []], $csrf);
    [$geojsonUndoStatus, $geojsonUndoData] = $http('editor', 'POST', '/api.php?resource=geojson-undo&farm=1', ['history_id' => 1], $csrf);
    [$bulkStatus, $bulkData] = $http('editor', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_ids' => [1, 2], 'kind' => 'treatment', 'record_date' => '2026-12-18', 'note' => 'Bulk check',
    ], $csrf);
    $check(
        'an editor cannot delete, divide, undo GeoJSON, merge or add a bulk animal record',
        $deleteStatus === 403 && ($deleteData['code'] ?? '') === 'forbidden_role'
            && $mergeStatus === 403 && ($mergeData['code'] ?? '') === 'forbidden_role'
            && $divideStatus === 403 && ($divideData['code'] ?? '') === 'forbidden_role'
            && $geojsonUndoStatus === 403 && ($geojsonUndoData['code'] ?? '') === 'forbidden_role'
            && $bulkStatus === 403 && ($bulkData['code'] ?? '') === 'forbidden_role',
        "delete {$deleteStatus}, merge {$mergeStatus}, divide {$divideStatus}, geo undo {$geojsonUndoStatus}, bulk {$bulkStatus}",
    );
    [$editorBackupStatus, $editorBackup] = $http('editor', 'POST', '/api.php?resource=backup&farm=1', ['features' => [], 'animals' => []], $csrf);
    [$editorTokenStatus, $editorToken] = $http('editor', 'POST', '/api.php?resource=api-tokens&farm=1', ['label' => 'Editor token', 'scope' => 'read'], $csrf);
    [$editorExportStatus, $editorExport] = $http('editor', 'GET', '/api.php?resource=export&farm=1&type=records');
    [$editorExportFarmStatus, $editorExportFarm] = $http('editor', 'GET', '/api.php?resource=farms&farm=1&export=1&id=' . $secondFarm['id']);
    [$editorFarmDeleteStatus, $editorFarmDelete] = $http('editor', 'DELETE', '/api.php?resource=farms&farm=1&id=' . $secondFarm['id'], ['confirm_name' => (string) ($secondFarm['name'] ?? '')], $csrf);
    $check(
        'an editor cannot restore backups, create tokens, export data or delete a farm',
        $editorBackupStatus === 403 && ($editorBackup['code'] ?? '') === 'forbidden_role'
            && $editorTokenStatus === 403 && ($editorToken['code'] ?? '') === 'forbidden_role'
            && $editorExportStatus === 403 && ($editorExport['code'] ?? '') === 'forbidden_role'
            && $editorExportFarmStatus === 403 && ($editorExportFarm['code'] ?? '') === 'forbidden_role'
            && $editorFarmDeleteStatus === 403 && ($editorFarmDelete['code'] ?? '') === 'forbidden_role',
        "backup {$editorBackupStatus}, token {$editorTokenStatus}, export {$editorExportStatus}, farm export {$editorExportFarmStatus}, farm delete {$editorFarmDeleteStatus}",
    );
    [$forbiddenStatus, $forbiddenData] = $http('editor', 'GET', '/api.php?resource=features&farm=' . $secondFarm['id']);
    [$farmsStatus, $editorFarms] = $http('editor', 'GET', '/api.php?resource=farms');
    [$createFarmStatus, $createFarmData] = $http('editor', 'POST', '/api.php?resource=farms', ['name' => 'Editor farm'], $csrf);
    $check(
        'a restricted editor sees only the allowed farm and cannot open or create another',
        $forbiddenStatus === 403 && ($forbiddenData['code'] ?? '') === 'forbidden_farm'
            && $farmsStatus === 200 && is_array($editorFarms) && count($editorFarms) === 1
            && (int) ($editorFarms[0]['id'] ?? 0) === 1
            && $createFarmStatus === 403 && ($createFarmData['code'] ?? '') === 'forbidden_farm',
        "farm {$forbiddenStatus}, list " . (is_array($editorFarms) ? count($editorFarms) : 'bad') . ", create {$createFarmStatus}",
    );

    [$historyStatus, $historyRows] = $http('editor', 'GET', '/api.php?resource=history&farm=1&entity_type=feature&entity=' . $areaId);
    $actorStored = false;
    if (is_array($historyRows)) {
        foreach ($historyRows as $row) {
            if (($row['summary'] ?? '') === 'Created area ' . $areaName && ($row['actor'] ?? '') === 'Editor Two') {
                $actorStored = true;
            }
        }
    }
    [$filterStatus, $filterRows] = $http('editor', 'GET', '/api.php?resource=history&farm=1&actor=' . rawurlencode('Editor Two'));
    [$actorsStatus, $actorList] = $http('editor', 'GET', '/api.php?resource=history-actors&farm=1');
    $check(
        'history stores the user and filters by that user',
        $historyStatus === 200 && $actorStored
            && $filterStatus === 200 && is_array($filterRows) && count($filterRows) >= 1
            && $actorsStatus === 200 && is_array($actorList) && in_array('Editor Two', $actorList, true),
        "history {$historyStatus}, actor " . ($actorStored ? 'yes' : 'no') . ", actors " . json_encode($actorList),
    );
    [$meStatus, $meData] = $http('editor', 'GET', '/api.php?resource=auth');
    $check(
        'the session endpoint returns the signed-in user',
        $meStatus === 200 && ($meData['mode'] ?? '') === 'login' && ($meData['user']['username'] ?? '') === 'editor',
        "status {$meStatus}",
    );

    [$status, $data] = $login('manager', 'manager', 'manager-pass');
    [$managerFarmsStatus, $managerFarms] = $http('manager', 'GET', '/api.php?resource=farms');
    [$managerDeleteStatus] = $http('manager', 'DELETE', "/api.php?resource=features&farm=1&id={$areaId}", null, $csrf);
    $check(
        'a manager can see every farm and delete a feature',
        $status === 200 && $managerFarmsStatus === 200 && is_array($managerFarms) && count($managerFarms) >= 2
            && $managerDeleteStatus === 204,
        "login {$status}, farms " . (is_array($managerFarms) ? count($managerFarms) : 'bad') . ", delete {$managerDeleteStatus}",
    );

    [$logoutStatus] = $http('manager', 'DELETE', '/api.php?resource=auth', null, $csrf);
    [$afterLogoutStatus, $afterLogout] = $http('manager', 'GET', '/api.php?resource=farms');
    $check(
        'signing out ends the session',
        $logoutStatus === 204 && $afterLogoutStatus === 401 && ($afterLogout['code'] ?? '') === 'auth_required',
        "logout {$logoutStatus}, after {$afterLogoutStatus}",
    );
} catch (Throwable $error) {
    $check('the check completes', false, $error->getMessage());
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc, 15);
        @proc_close($proc);
    }
    if ($pdo instanceof PDO) {
        try {
            $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
        } catch (Throwable $dropError) {
            fwrite(STDERR, 'Could not drop the temporary database: ' . $dropError->getMessage() . "\n");
        }
    }
    $removeDir($tempRoot);
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'ACCESS CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
