<?php
declare(strict_types=1);

/*
 * Real-server check for all remaining follow-up features.
 * Run: php tests/all-followups-api-check.php
 *
 * It makes a temporary database, upload folder, backup folder and two PHP
 * servers (the app and a small webhook target), then removes everything it
 * made. It never opens the farm database.
 * It checks movement edit/delete sync and atomic saves, withdrawal sale
 * checks, restore by stable IDs and preview, token scope and expiry, webhook
 * secret rotation, manager permissions, the medicine report, paging and
 * per-channel alert retries.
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
$tempDb = 'pasture_allfollow_check_' . bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . '/farm-allfollow-check-' . bin2hex(random_bytes(4));
$uploadDir = $tempRoot . '/uploads';
$backupDir = $tempRoot . '/automatic-backups';
$serverLog = $tempRoot . '/server.log';
$hookRoot = $tempRoot . '/hook';
$hookLog = $hookRoot . '/requests.log';
$hookModeFile = $hookRoot . '/mode.txt';
$hookServerLog = $tempRoot . '/hook-server.log';
$pdo = null;
$proc = null;
$hookProc = null;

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
        if (is_dir($path) && !is_link($path)) {
            $removeDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
};
$freePort = static function (): int {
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
    return $port;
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
    foreach ([$tempRoot . '/lib', $uploadDir, $backupDir, $hookRoot] as $folder) {
        if (!mkdir($folder, 0777, true) && !is_dir($folder)) {
            throw new RuntimeException('Could not make the temporary folder ' . $folder);
        }
    }
    $setupConfig = $config;
    $setupConfig['backups'] = ['dir' => $backupDir];
    $setup = new FarmStore($pdo, $prefix, $setupConfig);
    $setup->ensureSchema();
    $setup->seedIfEmpty();
    foreach (glob($backupDir . '/farm-1-*.json') ?: [] as $seedBackup) {
        @unlink($seedBackup);
    }
    $pdo->exec("DELETE FROM `{$prefix}meta` WHERE name = 'auto_backup_at:1'");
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

    $hookSource = <<<'PHP'
<?php
$mode = trim((string) @file_get_contents(__DIR__ . '/mode.txt'));
$headers = [];
foreach ($_SERVER as $key => $value) {
    if (str_starts_with($key, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
    }
}
file_put_contents(
    __DIR__ . '/requests.log',
    json_encode(['mode' => $mode, 'headers' => $headers, 'body' => (string) file_get_contents('php://input')]) . "\n",
    FILE_APPEND | LOCK_EX
);
http_response_code($mode === '500' ? 500 : 200);
echo 'ok';
PHP;
    if (file_put_contents($hookRoot . '/index.php', $hookSource) === false) {
        throw new RuntimeException('Could not write the hook server file.');
    }
    if (file_put_contents($hookModeFile, '200') === false) {
        throw new RuntimeException('Could not write the hook mode file.');
    }

    $port = $freePort();
    $hookPort = $freePort();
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
            'farms' => '*',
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
    $env['FARM_UPLOAD_DIR'] = $uploadDir;
    $env['FARM_BACKUP_DIR'] = $backupDir;
    $env['FARM_AUTH_MODE'] = 'login';
    $env['FARM_AUTH_USERS'] = json_encode($users, JSON_UNESCAPED_SLASHES);
    $env['FARM_SESSION_NAME'] = 'farm_allfollow_check_' . bin2hex(random_bytes(3));
    $env['FARM_AUTH_IDLE_TIMEOUT'] = '1800';
    $env['FARM_AUTH_ABSOLUTE_TIMEOUT'] = '86400';
    $env['FARM_AUTH_MAX_FAILED'] = '5';
    $env['FARM_AUTH_LOCKOUT_SECONDS'] = '60';
    $env['FARM_AUTH_IP_MAX_FAILED'] = '50';
    $env['FARM_AUTH_IP_LOCKOUT_SECONDS'] = '600';
    $env['FARM_PHOTO_QUOTA_BYTES'] = '52428800';
    $env['FARM_BACKUP_KEY'] = '';
    $env['FARM_SHARE_SECRET'] = 'all-followups-check-secret-1234567890';
    $env['FARM_NOTIFY_EMAIL'] = '';
    $env['FARM_NOTIFY_WEBHOOK'] = 'http://127.0.0.1:' . $hookPort . '/index.php';
    $env['FARM_WEBHOOK_ALLOW_PRIVATE'] = '1';
    $env['FARM_NOTIFY_FROM'] = '';
    $env['FARM_NOTIFY_TOKEN'] = '';
    $env['FARM_BACKUP_REMOTE_URL'] = '';

    $hookProc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $hookPort, '-t', $hookRoot],
        [
            0 => ['pipe', 'r'],
            1 => ['file', $hookServerLog, 'a'],
            2 => ['file', $hookServerLog, 'a'],
        ],
        $hookPipes,
        $hookRoot,
        $env,
    );
    if (!is_resource($hookProc)) {
        throw new RuntimeException('Could not start the temporary hook server.');
    }
    if (isset($hookPipes[0]) && is_resource($hookPipes[0])) {
        fclose($hookPipes[0]);
    }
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
    $hookBase = 'http://127.0.0.1:' . $hookPort;
    $context = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
    $waitFor = static function (string $url) use ($context): bool {
        for ($attempt = 0; $attempt < 100; $attempt += 1) {
            $raw = @file_get_contents($url, false, $context);
            $httpStatus = 0;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                    $httpStatus = (int) $m[1];
                    break;
                }
            }
            if ($raw !== false && $httpStatus > 0) {
                return true;
            }
            usleep(100000);
        }
        return false;
    };
    if (!$waitFor($hookBase . '/index.php')) {
        throw new RuntimeException('The temporary hook server did not start. ' . @file_get_contents($hookServerLog));
    }
    if (!$waitFor($base . '/api.php?resource=auth')) {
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
            CURLOPT_TIMEOUT => 15,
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
        return [$status, json_decode($responseBody, true), $responseBody, $responseHeaders];
    };
    $write = ['X-Farm-Request' => '1'];
    $login = static function (string $who, string $username, string $password) use ($http, $write): array {
        return $http($who, 'POST', '/api.php?resource=auth', ['username' => $username, 'password' => $password], $write);
    };
    $hookLines = static function () use ($hookLog): array {
        return is_file($hookLog) ? file($hookLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    };
    $setHookMode = static function (string $mode) use ($hookModeFile): void {
        file_put_contents($hookModeFile, $mode);
    };
    $list = static fn (mixed $value): array => is_array($value) && array_is_list($value) ? $value : [];
    $isPaged = static function (mixed $value): bool {
        return is_array($value) && array_key_exists('items', $value) && array_key_exists('total', $value)
            && array_key_exists('page', $value) && array_key_exists('per_page', $value) && array_key_exists('pages', $value);
    };
    $findAnimal = static function (mixed $rows, int $id): ?array {
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) === $id) {
                return $row;
            }
        }
        return null;
    };
    $findBy = static function (mixed $rows, string $key, mixed $value): ?array {
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && ($row[$key] ?? null) === $value) {
                return $row;
            }
        }
        return null;
    };

    foreach ([
        ['manager', 'manager', 'manager-pass'],
        ['editor', 'editor', 'editor-pass'],
        ['viewer', 'viewer', 'viewer-pass'],
    ] as [$who, $username, $password]) {
        [$loginStatus] = $login($who, $username, $password);
        if ($loginStatus !== 200) {
            throw new RuntimeException('The ' . $username . ' user could not sign in: ' . $loginStatus);
        }
    }

    $suffix = bin2hex(random_bytes(4));
    $today = gmdate('Y-m-d');
    $day = static fn (int $offset): string => gmdate('Y-m-d', strtotime($today . ' ' . ($offset >= 0 ? '+' : '') . $offset . ' days'));
    $plus3 = $day(3);
    $plus5 = $day(5);
    $plus6 = $day(6);
    $plus7 = $day(7);
    $plus10 = $day(10);
    $tomorrow = $day(1);
    $yesterday = $day(-1);
    $polyA = [[-37.615, 144.770], [-37.615, 144.771], [-37.616, 144.771], [-37.616, 144.770]];
    $polyB = [[-37.618, 144.773], [-37.618, 144.774], [-37.619, 144.774], [-37.619, 144.773]];
    $pixelPng = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /* ============ 1. Movement edit/delete sync and atomic saves =========== */
    [$areaAStatus, $areaA] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Sync A ' . $suffix, 'category' => 'pasture', 'points' => $polyA,
    ], $write);
    [$areaBStatus, $areaB] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Sync B ' . $suffix, 'category' => 'pasture', 'points' => $polyB,
    ], $write);
    $areaAId = (int) ($areaA['id'] ?? 0);
    $areaBId = (int) ($areaB['id'] ?? 0);
    [$moveAnimalStatus, $moveAnimal] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => 'MOVE-' . $suffix, 'name' => 'Sync cow', 'species' => 'Cattle',
    ], $write);
    $moveAnimalId = (int) ($moveAnimal['id'] ?? 0);
    $areasOk = $areaAStatus === 201 && $areaBStatus === 201 && $areaAId > 0 && $areaBId > 0 && $moveAnimalStatus === 201 && $moveAnimalId > 0;

    [$m1Status, $m1] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $moveAnimalId, 'move_date' => '2026-01-10', 'kind' => 'move',
        'to_area_id' => $areaAId, 'note' => 'First move',
    ], $write);
    $m1Id = (int) ($m1['id'] ?? 0);
    [, $listAfterM1] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $afterM1 = $findAnimal($listAfterM1, $moveAnimalId);
    [$m2Status, $m2] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $moveAnimalId, 'move_date' => '2026-01-12', 'kind' => 'move',
        'to_area_id' => $areaBId, 'note' => 'Second move',
    ], $write);
    $m2Id = (int) ($m2['id'] ?? 0);
    [, $listAfterM2] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $afterM2 = $findAnimal($listAfterM2, $moveAnimalId);
    $check(
        'movements move the animal to each new area',
        $areasOk && $m1Status === 201 && $m2Status === 201
            && (int) ($afterM1['area_id'] ?? 0) === $areaAId
            && (int) ($afterM2['area_id'] ?? 0) === $areaBId
            && (string) ($afterM2['area_since'] ?? '') === '2026-01-12',
        "areas {$areaAStatus}/{$areaBStatus}, m1 {$m1Status}, m2 {$m2Status}, animal " . json_encode($afterM2),
    );

    [$patchStatus, $patched] = $http('manager', 'PATCH', '/api.php?resource=animal-movements&farm=1&id=' . $m1Id, [
        'move_date' => '2026-01-05', 'note' => 'Edited history note',
    ], $write);
    [, $listAfterPatch] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $afterPatch = $findAnimal($listAfterPatch, $moveAnimalId);
    $check(
        'editing an old movement keeps the current animal area and writes history',
        $patchStatus === 200 && ($patched['move_date'] ?? '') === '2026-01-05'
            && ($patched['note'] ?? '') === 'Edited history note'
            && (int) ($afterPatch['area_id'] ?? 0) === $areaBId
            && (string) ($afterPatch['area_since'] ?? '') === '2026-01-12',
        "patch {$patchStatus}, body " . json_encode($patched) . ', animal ' . json_encode($afterPatch),
    );

    [$badPatchStatus, $badPatch] = $http('manager', 'PATCH', '/api.php?resource=animal-movements&farm=1&id=' . $m1Id, [
        'to_area_id' => 999999,
    ], $write);
    [, $movesAfterBad] = $http('manager', 'GET', '/api.php?resource=animal-movements&farm=1&animal=' . $moveAnimalId);
    $m1AfterBad = null;
    foreach ($list($movesAfterBad) as $row) {
        if ((int) ($row['id'] ?? 0) === $m1Id) {
            $m1AfterBad = $row;
        }
    }
    [$missingPatchStatus] = $http('manager', 'PATCH', '/api.php?resource=animal-movements&farm=1&id=999999', ['note' => 'Nope'], $write);
    $check(
        'an invalid movement edit fails without changing the row or the animal',
        $badPatchStatus === 400 && $missingPatchStatus === 404
            && is_array($m1AfterBad)
            && (int) ($m1AfterBad['to_area_id'] ?? 0) === $areaAId
            && ($m1AfterBad['note'] ?? '') === 'Edited history note'
            && (int) ($afterPatch['area_id'] ?? 0) === $areaBId,
        "bad patch {$badPatchStatus}, missing {$missingPatchStatus}, movement " . json_encode($m1AfterBad),
    );

    [$deleteM2Status] = $http('manager', 'DELETE', '/api.php?resource=animal-movements&farm=1&id=' . $m2Id, null, $write);
    [, $listAfterDeleteM2] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $afterDeleteM2 = $findAnimal($listAfterDeleteM2, $moveAnimalId);
    $check(
        'deleting the latest move puts the animal back in the earlier area',
        $deleteM2Status === 204 && (int) ($afterDeleteM2['area_id'] ?? 0) === $areaAId,
        "delete {$deleteM2Status}, animal " . json_encode($afterDeleteM2),
    );

    [$deleteM1Status] = $http('manager', 'DELETE', '/api.php?resource=animal-movements&farm=1&id=' . $m1Id, null, $write);
    [, $listAfterDeleteM1] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $afterDeleteM1 = $findAnimal($listAfterDeleteM1, $moveAnimalId);
    $check(
        'deleting the only movement clears the area it gave the animal',
        $deleteM1Status === 204 && array_key_exists('area_id', $afterDeleteM1) && $afterDeleteM1['area_id'] === null
            && ($afterDeleteM1['status'] ?? '') === 'active',
        "delete {$deleteM1Status}, animal " . json_encode($afterDeleteM1),
    );

    [$revertStatus, $revertAnimal] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => 'REVERT-' . $suffix, 'name' => 'Revert cow', 'species' => 'Cattle', 'area_id' => $areaAId,
    ], $write);
    $revertId = (int) ($revertAnimal['id'] ?? 0);
    [$revertMoveStatus, $revertMove] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $revertId, 'move_date' => $today, 'kind' => 'move', 'to_area_id' => $areaBId,
    ], $write);
    $revertMoveId = (int) ($revertMove['id'] ?? 0);
    [$revertPatchStatus] = $http('manager', 'PATCH', '/api.php?resource=animal-movements&farm=1&id=' . $revertMoveId, [
        'kind' => 'sale',
    ], $write);
    [, $listAfterRevert] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $afterRevert = $findAnimal($listAfterRevert, $revertId);
    $check(
        'changing the only move to a sale puts the animal back in its earlier area',
        $revertStatus === 201 && $revertMoveStatus === 201 && $revertPatchStatus === 200
            && (int) ($afterRevert['area_id'] ?? 0) === $areaAId && ($afterRevert['status'] ?? '') === 'sold',
        "animal {$revertStatus}, move {$revertMoveStatus}, patch {$revertPatchStatus}, body " . json_encode($afterRevert),
    );

    [$saleStatus, $saleMove] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $moveAnimalId, 'move_date' => '2026-02-01', 'kind' => 'sale', 'note' => 'Sold at market',
    ], $write);
    $saleMoveId = (int) ($saleMove['id'] ?? 0);
    [, $listAfterSale] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $afterSale = $findAnimal($listAfterSale, $moveAnimalId);
    [$deleteSaleStatus] = $http('manager', 'DELETE', '/api.php?resource=animal-movements&farm=1&id=' . $saleMoveId, null, $write);
    [, $listAfterSaleDelete] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $afterSaleDelete = $findAnimal($listAfterSaleDelete, $moveAnimalId);
    [$historyStatus, $animalHistory] = $http('manager', 'GET', '/api.php?resource=history&farm=1&entity_type=animal&entity=' . $moveAnimalId);
    $movementLogs = array_values(array_filter(
        $list($animalHistory),
        static fn (array $row): bool => in_array($row['action'] ?? '', ['move', 'movement'], true),
    ));
    $check(
        'a sale sets the animal status and deleting it makes the animal active again',
        $saleStatus === 201 && $saleMoveId > 0 && ($afterSale['status'] ?? '') === 'sold'
            && ($afterSale['status_date'] ?? '') === '2026-02-01'
            && $deleteSaleStatus === 204 && ($afterSaleDelete['status'] ?? '') === 'active'
            && ($afterSaleDelete['status_date'] ?? null) === null,
        "sale {$saleStatus}, animal " . json_encode($afterSale) . ', after delete ' . json_encode($afterSaleDelete),
    );
    $check(
        'movement create, edit and delete each add a history entry',
        $historyStatus === 200 && count($movementLogs) >= 4,
        "history {$historyStatus}, logs " . count($movementLogs),
    );

    /* ================= 2. Withdrawal safety before sale =================== */
    [$wa1Status, $wa1] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => 'WITH1-' . $suffix, 'name' => 'Withdraw cow one', 'species' => 'Cattle',
    ], $write);
    [$wa2Status, $wa2] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => 'WITH2-' . $suffix, 'name' => 'Withdraw cow two', 'species' => 'Cattle',
    ], $write);
    [$wa3Status, $wa3] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => 'WITH3-' . $suffix, 'name' => 'Withdraw cow three', 'species' => 'Cattle',
    ], $write);
    $wa1Id = (int) ($wa1['id'] ?? 0);
    $wa2Id = (int) ($wa2['id'] ?? 0);
    $wa3Id = (int) ($wa3['id'] ?? 0);
    $withMed = 'WithMed ' . $suffix;
    [$treat1Status, $treat1] = $http('manager', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => $wa1Id, 'kind' => 'treatment', 'record_date' => $today, 'medicine' => $withMed,
        'dose' => '10 ml', 'meat_withdrawal_until' => $plus10, 'milk_withdrawal_until' => $plus5,
    ], $write);
    [$treat2Status] = $http('manager', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => $wa2Id, 'kind' => 'treatment', 'record_date' => $today, 'medicine' => $withMed,
        'dose' => '8 ml', 'meat_withdrawal_until' => $plus5,
    ], $write);
    [$treat3Status] = $http('manager', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => $wa3Id, 'kind' => 'treatment', 'record_date' => $today, 'medicine' => $withMed,
        'dose' => '4 ml', 'milk_withdrawal_until' => $plus6,
    ], $write);
    [, $livestockNow] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $wa1Row = $findAnimal($livestockNow, $wa1Id);
    $wInfo = is_array($wa1Row['withdrawal'] ?? null) ? $wa1Row['withdrawal'] : [];
    $check(
        'the animal list shows the active meat and milk withdrawal',
        $wa1Status === 201 && $wa2Status === 201 && $wa3Status === 201
            && $treat1Status === 201 && $treat2Status === 201 && $treat3Status === 201
            && ($wInfo['active'] ?? false) === true
            && ($wInfo['meat_until'] ?? '') === $plus10
            && ($wInfo['milk_until'] ?? '') === $plus5
            && ($wInfo['until'] ?? '') === $plus10
            && in_array($withMed, is_array($wInfo['medicines'] ?? null) ? $wInfo['medicines'] : [], true),
        "treatments {$treat1Status}/{$treat2Status}/{$treat3Status}, withdrawal " . json_encode($wInfo),
    );

    [$saleBlockedStatus, $saleBlocked] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $wa1Id, 'move_date' => $today, 'kind' => 'sale', 'note' => 'Try sale',
    ], $write);
    [$deathBlockedStatus, $deathBlocked] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $wa1Id, 'move_date' => $today, 'kind' => 'death', 'note' => 'Try death',
    ], $write);
    [$transferBlockedStatus, $transferBlocked] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $wa1Id, 'move_date' => $today, 'kind' => 'transfer', 'note' => 'Try transfer',
    ], $write);
    [, $wa1MovesBefore] = $http('manager', 'GET', '/api.php?resource=animal-movements&farm=1&animal=' . $wa1Id);
    [, $listAfterBlocked] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $wa1BlockedRow = $findAnimal($listAfterBlocked, $wa1Id);
    $check(
        'sale, death and transfer are blocked during withdrawal until confirmed',
        $saleBlockedStatus === 409 && ($saleBlocked['code'] ?? '') === 'withdrawal_active'
            && ($saleBlocked['withdrawal']['meat_until'] ?? '') === $plus10
            && $deathBlockedStatus === 409 && ($deathBlocked['code'] ?? '') === 'withdrawal_active'
            && $transferBlockedStatus === 409 && ($transferBlocked['code'] ?? '') === 'withdrawal_active'
            && count($list($wa1MovesBefore)) === 0
            && ($wa1BlockedRow['status'] ?? '') === 'active',
        "sale {$saleBlockedStatus}, death {$deathBlockedStatus}, transfer {$transferBlockedStatus}, body " . json_encode($saleBlocked),
    );

    [$saleConfirmStatus, $saleConfirm] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $wa1Id, 'move_date' => $today, 'kind' => 'sale', 'note' => 'Confirmed sale',
        'confirm_withdrawal' => true,
    ], $write);
    [, $listAfterConfirm] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $wa1Sold = $findAnimal($listAfterConfirm, $wa1Id);
    [$saleAfterDateStatus] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $wa2Id, 'move_date' => $plus10, 'kind' => 'sale', 'note' => 'Sale after withdrawal',
    ], $write);
    [, $listAfterW2] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $wa2Sold = $findAnimal($listAfterW2, $wa2Id);
    $check(
        'a confirmed withdrawal sale saves, and a sale dated after the withdrawal is allowed',
        $saleConfirmStatus === 201 && ($wa1Sold['status'] ?? '') === 'sold'
            && $saleAfterDateStatus === 201 && ($wa2Sold['status'] ?? '') === 'sold'
            && ($wa2Sold['status_date'] ?? '') === $plus10,
        "confirm {$saleConfirmStatus}, later sale {$saleAfterDateStatus}, w1 " . json_encode($wa1Sold) . ', w2 ' . json_encode($wa2Sold),
    );

    [$w3TransferStatus] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $wa3Id, 'move_date' => $today, 'kind' => 'transfer', 'note' => 'Try transfer',
    ], $write);
    [$w3DeathStatus] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $wa3Id, 'move_date' => $today, 'kind' => 'death', 'note' => 'Confirmed death',
        'confirm_withdrawal' => true,
    ], $write);
    [, $listAfterW3] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $wa3Dead = $findAnimal($listAfterW3, $wa3Id);
    $check(
        'a milk withdrawal blocks transfer and a confirmed death saves',
        $w3TransferStatus === 409 && $w3DeathStatus === 201 && ($wa3Dead['status'] ?? '') === 'dead',
        "transfer {$w3TransferStatus}, death {$w3DeathStatus}, animal " . json_encode($wa3Dead),
    );

    [$wa4Status, $wa4] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => 'WITH4-' . $suffix, 'name' => 'Withdraw cow four', 'species' => 'Cattle',
    ], $write);
    $wa4Id = (int) ($wa4['id'] ?? 0);
    [$wa4TreatStatus] = $http('manager', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => $wa4Id, 'kind' => 'treatment', 'record_date' => $today, 'medicine' => 'PatchMed ' . $suffix,
        'dose' => '5 ml', 'meat_withdrawal_until' => $plus10,
    ], $write);
    [, $listBeforeWa4Patch] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $wa4Before = $findAnimal($listBeforeWa4Patch, $wa4Id);
    [$wa4BlockedStatus, $wa4Blocked] = $http('manager', 'PATCH', '/api.php?resource=livestock&farm=1&id=' . $wa4Id, [
        'status' => 'sold', 'status_date' => $today, 'base_version' => (int) ($wa4Before['version'] ?? 1),
    ], $write);
    [, $listAfterWa4Blocked] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $wa4AfterBlock = $findAnimal($listAfterWa4Blocked, $wa4Id);
    $wa4ConfirmStatus = 0;
    $wa4AfterConfirm = null;
    if ($wa4BlockedStatus === 409) {
        [$wa4ConfirmStatus] = $http('manager', 'PATCH', '/api.php?resource=livestock&farm=1&id=' . $wa4Id, [
            'status' => 'sold', 'status_date' => $today, 'confirm_withdrawal' => true,
            'base_version' => (int) ($wa4AfterBlock['version'] ?? 1),
        ], $write);
        [, $listAfterWa4Confirm] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
        $wa4AfterConfirm = $findAnimal($listAfterWa4Confirm, $wa4Id);
    }
    $check(
        'an animal status change to sold during withdrawal is blocked until confirmed',
        $wa4Status === 201 && $wa4TreatStatus === 201 && $wa4BlockedStatus === 409
            && ($wa4Blocked['code'] ?? '') === 'withdrawal_active'
            && ($wa4AfterBlock['status'] ?? '') === 'active'
            && $wa4ConfirmStatus === 200 && ($wa4AfterConfirm['status'] ?? '') === 'sold',
        "blocked {$wa4BlockedStatus} " . json_encode($wa4Blocked) . ", confirm {$wa4ConfirmStatus}, animal " . json_encode($wa4AfterConfirm),
    );

    /* ============ 3. Backup restore by stable IDs and preview ============= */
    [$farm2Status, $farm2] = $http('manager', 'POST', '/api.php?resource=farms&farm=1', [
        'name' => 'Restore Farm ' . $suffix,
    ], $write);
    $farm2Id = (int) ($farm2['id'] ?? 0);
    $farm2Query = '&farm=' . $farm2Id;
    [$dupAStatus, $dupA] = $http('manager', 'POST', '/api.php?resource=features' . $farm2Query, [
        'name' => 'Duplicate Paddock', 'category' => 'pasture', 'points' => $polyA, 'notes' => 'left-marker',
    ], $write);
    [$dupBStatus, $dupB] = $http('manager', 'POST', '/api.php?resource=features' . $farm2Query, [
        'name' => 'Duplicate Paddock', 'category' => 'pasture', 'points' => $polyB, 'notes' => 'right-marker',
    ], $write);
    $leftOldId = (int) ($dupA['id'] ?? 0);
    $rightOldId = (int) ($dupB['id'] ?? 0);
    [$recStatus] = $http('manager', 'POST', '/api.php?resource=records' . $farm2Query, [
        'feature_id' => $leftOldId, 'kind' => 'grazing', 'record_date' => $today, 'note' => 'record-left-' . $suffix,
    ], $write);
    [$photoStatus] = $http('manager', 'POST', '/api.php?resource=photos' . $farm2Query, [
        'entity_type' => 'feature', 'entity_id' => $rightOldId, 'caption' => 'photo-right-' . $suffix,
        'data_url' => $pixelPng,
    ], $write);
    [$remLeftStatus] = $http('manager', 'POST', '/api.php?resource=reminders' . $farm2Query, [
        'title' => 'reminder-left-' . $suffix, 'kind' => 'other', 'due_on' => $today,
        'entity_type' => 'feature', 'entity_id' => $leftOldId,
    ], $write);
    [$restAnimalStatus, $restAnimal] = $http('manager', 'POST', '/api.php?resource=livestock' . $farm2Query, [
        'eid' => 'REST-' . $suffix, 'name' => 'Restore cow', 'species' => 'Cattle', 'area_id' => $rightOldId,
    ], $write);
    $restAnimalId = (int) ($restAnimal['id'] ?? 0);
    [$remAnimalStatus] = $http('manager', 'POST', '/api.php?resource=reminders' . $farm2Query, [
        'title' => 'reminder-animal-' . $suffix, 'kind' => 'other', 'due_on' => $today,
        'entity_type' => 'animal', 'entity_id' => $restAnimalId,
    ], $write);
    [$ruleStatus] = $http('manager', 'POST', '/api.php?resource=treatment-rules' . $farm2Query, [
        'species' => 'Cattle', 'medicine' => 'RMed ' . $suffix, 'meat_days' => 7, 'milk_days' => 3,
    ], $write);
    [$treatRestStatus] = $http('manager', 'POST', '/api.php?resource=animal-records' . $farm2Query, [
        'animal_id' => $restAnimalId, 'kind' => 'treatment', 'record_date' => $today,
        'medicine' => 'RMed ' . $suffix, 'dose' => '5 ml', 'meat_withdrawal_until' => $plus7,
        'note' => 'animalrec-' . $suffix,
    ], $write);
    [$moveRestStatus] = $http('manager', 'POST', '/api.php?resource=animal-movements' . $farm2Query, [
        'animal_id' => $restAnimalId, 'move_date' => $today, 'kind' => 'move',
        'from_area_id' => $leftOldId, 'to_area_id' => $rightOldId, 'note' => 'move-right-' . $suffix,
    ], $write);
    [$rainRestStatus] = $http('manager', 'POST', '/api.php?resource=rainfall' . $farm2Query, [
        'rain_date' => $today, 'amount_mm' => 12.5, 'area_id' => $leftOldId, 'note' => 'rain-left-' . $suffix,
    ], $write);
    $seedOk = $farm2Status === 201 && $farm2Id > 0 && $dupAStatus === 201 && $dupBStatus === 201
        && $leftOldId > 0 && $rightOldId > 0 && $leftOldId !== $rightOldId
        && $recStatus === 201 && $photoStatus === 201 && $remLeftStatus === 201
        && $restAnimalStatus === 201 && $remAnimalStatus === 201 && $treatRestStatus === 201
        && $moveRestStatus === 201 && $rainRestStatus === 201 && $ruleStatus === 201;

    [$backupStatus, $backupPayload] = $http('manager', 'GET', '/api.php?resource=backup' . $farm2Query);
    $backupFeatures = $list($backupPayload['features'] ?? []);
    $backupIdsOk = $backupStatus === 200 && count($backupFeatures) === 2;
    foreach ($backupFeatures as $feature) {
        $backupIdsOk = $backupIdsOk && (int) ($feature['id'] ?? 0) > 0;
    }
    $backupPhotos = $list($backupPayload['photos'] ?? []);
    $backupRecords = $list($backupPayload['records'] ?? []);
    $backupMoves = $list($backupPayload['animal_movements'] ?? []);
    $backupRain = $list($backupPayload['rainfall'] ?? []);
    $backupIdsOk = $backupIdsOk && count($backupPhotos) === 1 && (int) ($backupPhotos[0]['entity_id'] ?? 0) === $rightOldId
        && count($backupRecords) === 1 && (int) ($backupRecords[0]['feature_id'] ?? 0) === $leftOldId
        && count($backupMoves) === 1 && (int) ($backupMoves[0]['to_area_id'] ?? 0) === $rightOldId
        && count($backupRain) === 1 && (int) ($backupRain[0]['area_id'] ?? 0) === $leftOldId;
    $check(
        'a farm backup keeps the stable feature and animal IDs',
        $seedOk && $backupIdsOk,
        "seed ok " . ($seedOk ? 'yes' : 'no') . ", backup {$backupStatus}, photos " . json_encode($backupPhotos)
            . ', moves ' . json_encode($backupMoves) . ', rain ' . json_encode($backupRain),
    );

    [$extraStatus, $extraFeature] = $http('manager', 'POST', '/api.php?resource=features' . $farm2Query, [
        'name' => 'Live extra ' . $suffix, 'category' => 'pasture', 'points' => $polyA, 'notes' => 'live-extra',
    ], $write);
    $extraFeatureId = (int) ($extraFeature['id'] ?? 0);
    [$extraRecStatus] = $http('manager', 'POST', '/api.php?resource=records' . $farm2Query, [
        'feature_id' => $extraFeatureId, 'kind' => 'grazing', 'record_date' => $today, 'note' => 'live-record',
    ], $write);
    [$previewStatus, $preview] = $http('manager', 'POST', '/api.php?resource=backup' . $farm2Query . '&preview=1', is_array($backupPayload) ? $backupPayload : [], $write);
    $current = is_array($preview['current'] ?? null) ? $preview['current'] : [];
    $changes = is_array($preview['changes'] ?? null) ? $preview['changes'] : [];
    $removed = is_array($preview['removed'] ?? null) ? $preview['removed'] : [];
    $featureChange = is_array($changes['features'] ?? null) ? $changes['features'] : [];
    $check(
        'the restore preview shows before and after counts without changing live data',
        $extraStatus === 201 && $extraRecStatus === 201
            && $previewStatus === 200 && ($preview['features'] ?? -1) === 2 && ($preview['animals'] ?? 0) === 1
            && ($preview['photos'] ?? 0) === 1 && ($preview['reminders'] ?? 0) === 2
            && ($preview['animal_movements'] ?? 0) === 1 && ($preview['rainfall'] ?? 0) === 1
            && ($preview['treatment_rules'] ?? 0) === 1 && ($preview['has_farm_settings'] ?? false) === true
            && ($preview['name'] ?? '') === 'Restore Farm ' . $suffix
            && (int) ($featureChange['backup'] ?? -1) === 2 && (int) ($featureChange['current'] ?? 0) === 3
            && (int) ($featureChange['delta'] ?? 0) === -1 && (int) ($removed['features'] ?? 0) === 1
            && (int) ($current['features'] ?? 0) === 3 && (int) ($current['records'] ?? 0) === 2,
        "preview {$previewStatus}, body " . json_encode($preview),
    );
    [, $featuresAfterPreview] = $http('manager', 'GET', '/api.php?resource=features' . $farm2Query);
    $previewReadOnly = $findBy($featuresAfterPreview, 'notes', 'live-extra') !== null;
    $check('the restore preview does not change the farm', $previewReadOnly, 'live extra feature missing after preview');

    [$restoreStatus, $restored] = $http('manager', 'POST', '/api.php?resource=backup' . $farm2Query, is_array($backupPayload) ? $backupPayload : [], $write);
    $restoredFeatures = $list($restored['features'] ?? []);
    $findByNotes = static function (string $notes) use ($restoredFeatures): ?array {
        foreach ($restoredFeatures as $feature) {
            if (is_array($feature) && ($feature['notes'] ?? '') === $notes) {
                return $feature;
            }
        }
        return null;
    };
    $newLeft = $findByNotes('left-marker');
    $newRight = $findByNotes('right-marker');
    $newLeftId = (int) ($newLeft['id'] ?? 0);
    $newRightId = (int) ($newRight['id'] ?? 0);
    $restoredRecords = $list($restored['records'] ?? []);
    $recRow = $findBy($restoredRecords, 'note', 'record-left-' . $suffix);
    $rightRecord = null;
    foreach ($restoredRecords as $row) {
        if (is_array($row) && (int) ($row['feature_id'] ?? 0) === $newRightId) {
            $rightRecord = $row;
        }
    }
    $check(
        'restore keeps both duplicate-named areas apart and links the record by ID',
        $restoreStatus === 200 && is_array($newLeft) && is_array($newRight)
            && $newLeftId > 0 && $newRightId > 0 && $newLeftId !== $newRightId
            && ($newLeft['name'] ?? '') === 'Duplicate Paddock' && ($newRight['name'] ?? '') === 'Duplicate Paddock'
            && is_array($recRow) && (int) ($recRow['feature_id'] ?? 0) === $newLeftId
            && $rightRecord === null,
        "restore {$restoreStatus}, left {$newLeftId}, right {$newRightId}, records " . json_encode($restoredRecords),
    );

    $restoredReminders = $list($restored['reminders'] ?? []);
    $leftReminder = $findBy($restoredReminders, 'title', 'reminder-left-' . $suffix);
    $restoredAnimals = $list($restored['animals'] ?? []);
    $restoredAnimal = $findBy($restoredAnimals, 'eid', 'REST-' . $suffix);
    $newAnimalId = (int) ($restoredAnimal['id'] ?? 0);
    $animalReminder = $findBy($restoredReminders, 'title', 'reminder-animal-' . $suffix);
    $check(
        'restored feature and animal reminders link to the new IDs',
        is_array($leftReminder) && ($leftReminder['entity_type'] ?? '') === 'feature'
            && (int) ($leftReminder['entity_id'] ?? 0) === $newLeftId
            && is_array($animalReminder) && ($animalReminder['entity_type'] ?? '') === 'animal'
            && (int) ($animalReminder['entity_id'] ?? 0) === $newAnimalId && $newAnimalId > 0,
        'left reminder ' . json_encode($leftReminder) . ', animal reminder ' . json_encode($animalReminder),
    );

    [, $photosRestored] = $http('manager', 'GET', '/api.php?resource=photos' . $farm2Query . '&all=1');
    $restoredPhoto = $findBy($photosRestored, 'caption', 'photo-right-' . $suffix);
    $wrongPhoto = null;
    foreach ($list($photosRestored) as $row) {
        if (is_array($row) && (int) ($row['entity_id'] ?? 0) === $newLeftId) {
            $wrongPhoto = $row;
        }
    }
    $check(
        'a restored photo stays on the right same-named area by ID',
        is_array($restoredPhoto) && ($restoredPhoto['entity_type'] ?? '') === 'feature'
            && (int) ($restoredPhoto['entity_id'] ?? 0) === $newRightId && $wrongPhoto === null,
        'photos ' . json_encode($photosRestored),
    );

    [, $movesRestored] = $http('manager', 'GET', '/api.php?resource=animal-movements' . $farm2Query . '&animal=' . $newAnimalId);
    $moveRow = $findBy($movesRestored, 'note', 'move-right-' . $suffix);
    [, $rainRestored] = $http('manager', 'GET', '/api.php?resource=rainfall' . $farm2Query);
    $rainRow = $findBy($rainRestored, 'note', 'rain-left-' . $suffix);
    [, $animalRecsRestored] = $http('manager', 'GET', '/api.php?resource=animal-records' . $farm2Query . '&animal=' . $newAnimalId);
    $animalRecRow = $findBy($animalRecsRestored, 'note', 'animalrec-' . $suffix);
    [, $rulesRestored] = $http('manager', 'GET', '/api.php?resource=treatment-rules' . $farm2Query);
    $ruleRow = $findBy($rulesRestored, 'medicine', 'RMed ' . $suffix);
    $check(
        'restored movements, rainfall, treatments and rules link by stable IDs',
        is_array($moveRow) && (int) ($moveRow['from_area_id'] ?? 0) === $newLeftId && (int) ($moveRow['to_area_id'] ?? 0) === $newRightId
            && is_array($rainRow) && (int) ($rainRow['area_id'] ?? 0) === $newLeftId
            && is_array($animalRecRow) && (int) ($animalRecRow['animal_id'] ?? 0) === $newAnimalId
            && ($animalRecRow['medicine'] ?? '') === 'RMed ' . $suffix
            && is_array($ruleRow) && ($ruleRow['medicine'] ?? '') === 'RMed ' . $suffix,
        'move ' . json_encode($moveRow) . ', rain ' . json_encode($rainRow) . ', record ' . json_encode($animalRecRow),
    );

    $oldPayload = [
        'format' => 'farm-map-backup',
        'version' => 3,
        'farm' => ['name' => 'Restore Farm ' . $suffix],
        'features' => [['name' => 'Old Paddock', 'category' => 'pasture', 'points' => $polyA]],
        'animals' => [['eid' => 'OLD-' . $suffix, 'name' => 'Old cow', 'species' => 'Cattle']],
        'records' => [['feature_name' => 'Old Paddock', 'kind' => 'grazing', 'record_date' => $today, 'note' => 'old-record']],
        'photos' => [['entity_type' => 'feature', 'entity_ref' => 'Old Paddock', 'caption' => 'old-photo', 'data_url' => $pixelPng]],
        'reminders' => [[
            'title' => 'old-reminder', 'kind' => 'other', 'due_on' => $today,
            'entity_type' => 'feature', 'entity_ref' => 'Old Paddock',
        ]],
    ];
    [$oldRestoreStatus, $oldRestored] = $http('manager', 'POST', '/api.php?resource=backup' . $farm2Query, $oldPayload, $write);
    $oldFeature = $findBy($oldRestored['features'] ?? [], 'name', 'Old Paddock');
    $oldFeatureId = (int) ($oldFeature['id'] ?? 0);
    $oldRecord = $findBy($oldRestored['records'] ?? [], 'note', 'old-record');
    $oldReminder = $findBy($oldRestored['reminders'] ?? [], 'title', 'old-reminder');
    [, $oldPhotos] = $http('manager', 'GET', '/api.php?resource=photos' . $farm2Query . '&all=1');
    $oldPhoto = $findBy($oldPhotos, 'caption', 'old-photo');
    $check(
        'an old backup without IDs still restores by name',
        $oldRestoreStatus === 200 && $oldFeatureId > 0
            && is_array($oldRecord) && (int) ($oldRecord['feature_id'] ?? 0) === $oldFeatureId
            && is_array($oldReminder) && (int) ($oldReminder['entity_id'] ?? 0) === $oldFeatureId
            && is_array($oldPhoto) && (int) ($oldPhoto['entity_id'] ?? 0) === $oldFeatureId,
        "restore {$oldRestoreStatus}, feature {$oldFeatureId}, record " . json_encode($oldRecord)
            . ', reminder ' . json_encode($oldReminder) . ', photo ' . json_encode($oldPhoto),
    );

    /* ============ 4. Token scope, expiry and usage records ================ */
    [$readTokenStatus, $readToken] = $http('manager', 'POST', '/api.php?resource=api-tokens&farm=1', [
        'label' => 'Read token ' . $suffix, 'scope' => 'read', 'expires_at' => $plus10,
    ], $write);
    $readTokenValue = (string) ($readToken['token'] ?? '');
    $readTokenId = (int) ($readToken['id'] ?? 0);
    [$readGetStatus, $readGetData] = $http('token-read', 'GET', '/api.php?resource=livestock', null, ['X-Farm-API-Token' => $readTokenValue]);
    [$readWriteStatus, $readWriteData] = $http('token-read', 'POST', '/api.php?resource=rainfall', [
        'amount_mm' => 1.5, 'note' => 'read token write try',
    ], ['X-Farm-API-Token' => $readTokenValue, 'X-Farm-Request' => '1']);
    [$writeTokenStatus, $writeToken] = $http('manager', 'POST', '/api.php?resource=api-tokens&farm=1', [
        'label' => 'Write token ' . $suffix, 'scope' => 'write',
    ], $write);
    $writeTokenValue = (string) ($writeToken['token'] ?? '');
    [$writePostStatus, $writePost] = $http('token-write', 'POST', '/api.php?resource=rainfall', [
        'amount_mm' => 4.5, 'note' => 'api-write-' . $suffix,
    ], ['X-Farm-API-Token' => $writeTokenValue, 'X-Farm-Request' => '1']);
    [$tokenFarmGetStatus] = $http('token-write', 'GET', '/api.php?resource=farms', null, ['X-Farm-API-Token' => $writeTokenValue]);
    [$tokenFarmPatchStatus, $tokenFarmPatch] = $http('token-write', 'PATCH', '/api.php?resource=farms&farm=1', [
        'name' => 'Token farm change ' . $suffix,
    ], ['X-Farm-API-Token' => $writeTokenValue, 'X-Farm-Request' => '1']);
    $check(
        'a write token can read farms but cannot change them',
        $tokenFarmGetStatus === 200 && $tokenFarmPatchStatus === 403
            && ($tokenFarmPatch['code'] ?? '') === 'forbidden_role',
        "get {$tokenFarmGetStatus}, patch {$tokenFarmPatchStatus}, body " . json_encode($tokenFarmPatch),
    );
    $check(
        'a read token can read only and a write token can add a record',
        $readTokenStatus === 201 && $readTokenValue !== '' && ($readToken['scope'] ?? '') === 'read'
            && str_starts_with((string) ($readToken['expires_at'] ?? ''), $plus10)
            && $readGetStatus === 200 && is_array($readGetData)
            && $readWriteStatus === 403 && ($readWriteData['code'] ?? '') === 'forbidden_role'
            && $writeTokenStatus === 201 && ($writeToken['scope'] ?? '') === 'write'
            && $writePostStatus === 201 && ($writePost['note'] ?? '') === 'api-write-' . $suffix,
        "read {$readTokenStatus}, read GET {$readGetStatus}, read POST {$readWriteStatus}, write {$writeTokenStatus}, write POST {$writePostStatus}",
    );

    [$expTokenStatus, $expToken] = $http('manager', 'POST', '/api.php?resource=api-tokens&farm=1', [
        'label' => 'Expired token ' . $suffix, 'scope' => 'read', 'expires_at' => $tomorrow,
    ], $write);
    $expTokenValue = (string) ($expToken['token'] ?? '');
    $expTokenId = (int) ($expToken['id'] ?? 0);
    $expire = $pdo->prepare("UPDATE `{$prefix}api_tokens` SET expires_at = ? WHERE id = ? AND farm_id = 1");
    $expire->execute([$yesterday . ' 00:00:00', $expTokenId]);
    [$expiredGetStatus, $expiredGetData] = $http('token-expired', 'GET', '/api.php?resource=livestock', null, ['X-Farm-API-Token' => $expTokenValue]);
    [$tokenListStatus, $tokenList] = $http('manager', 'GET', '/api.php?resource=api-tokens&farm=1');
    $listedRead = $findBy($tokenList, 'id', $readTokenId);
    $listedExpired = $findBy($tokenList, 'id', $expTokenId);
    $check(
        'an expired token is rejected and the list shows scope, expiry and usage without the hash',
        $expTokenStatus === 201 && $expiredGetStatus === 401 && ($expiredGetData['code'] ?? '') === 'invalid_token'
            && $tokenListStatus === 200 && is_array($listedRead)
            && ($listedRead['scope'] ?? '') === 'read' && str_starts_with((string) ($listedRead['expires_at'] ?? ''), $plus10)
            && ($listedRead['expired'] ?? true) === false && ($listedRead['active'] ?? false) === true
            && str_starts_with((string) ($listedRead['last_used_at'] ?? ''), $today)
            && ($listedRead['last_used_ip'] ?? '') === '127.0.0.1'
            && !array_key_exists('token_hash', $listedRead)
            && is_array($listedExpired) && ($listedExpired['expired'] ?? false) === true
            && ($listedExpired['active'] ?? true) === false,
        "expired GET {$expiredGetStatus}, list {$tokenListStatus}, read " . json_encode($listedRead) . ', expired ' . json_encode($listedExpired),
    );

    [$badScopeStatus] = $http('manager', 'POST', '/api.php?resource=api-tokens&farm=1', [
        'label' => 'Bad scope', 'scope' => 'admin',
    ], $write);
    [$badDateStatus] = $http('manager', 'POST', '/api.php?resource=api-tokens&farm=1', [
        'label' => 'Bad date', 'scope' => 'read', 'expires_at' => '2026-13-40',
    ], $write);
    [$pastDateStatus] = $http('manager', 'POST', '/api.php?resource=api-tokens&farm=1', [
        'label' => 'Past date', 'scope' => 'read', 'expires_at' => $yesterday,
    ], $write);
    $check(
        'token creation rejects an unknown scope, a bad date and a past date',
        $badScopeStatus === 400 && $badDateStatus === 400 && $pastDateStatus === 400,
        "scope {$badScopeStatus}, date {$badDateStatus}, past {$pastDateStatus}",
    );

    /* ============= 5. Webhook secret rotation and signing ================ */
    $hookUrl = $hookBase . '/index.php';
    [$hookCreateStatus, $hookCreated] = $http('manager', 'POST', '/api.php?resource=webhooks&farm=1', [
        'label' => 'Rotate hook ' . $suffix, 'url' => $hookUrl,
    ], $write);
    $hookId = (int) ($hookCreated['id'] ?? 0);
    $oldSecret = (string) ($hookCreated['secret'] ?? '');
    [$rotateStatus, $rotated] = $http('manager', 'PATCH', '/api.php?resource=webhooks&farm=1&id=' . $hookId, [
        'rotate_secret' => true,
    ], $write);
    $newSecret = (string) ($rotated['secret'] ?? '');
    @unlink($hookLog);
    [$triggerStatus] = $http('manager', 'POST', '/api.php?resource=rainfall&farm=1', [
        'amount_mm' => 2.5, 'note' => 'wh-trigger-' . $suffix,
    ], $write);
    $lines = $hookLines();
    $lastLine = $lines ? json_decode((string) end($lines), true) : null;
    $sentBody = is_array($lastLine) ? (string) ($lastLine['body'] ?? '') : '';
    $sentSignature = is_array($lastLine) ? (string) ($lastLine['headers']['x-farm-signature'] ?? '') : '';
    $newExpected = 'sha256=' . hash_hmac('sha256', $sentBody, $newSecret);
    $oldExpected = 'sha256=' . hash_hmac('sha256', $sentBody, $oldSecret);
    $check(
        'rotating a webhook secret changes the signing key and marks the rotation time',
        $hookCreateStatus === 201 && $hookId > 0 && $oldSecret !== ''
            && $rotateStatus === 200 && $newSecret !== '' && $newSecret !== $oldSecret
            && ($rotated['secret_rotated_at'] ?? null) !== null
            && $triggerStatus === 201 && $sentSignature === $newExpected && $sentSignature !== $oldExpected,
        "create {$hookCreateStatus}, rotate {$rotateStatus}, trigger {$triggerStatus}, sig " . $sentSignature
            . ', expected ' . $newExpected . ', hook line ' . json_encode($lastLine),
    );
    [$hookOffStatus, $hookOff] = $http('manager', 'PATCH', '/api.php?resource=webhooks&farm=1&id=' . $hookId, [
        'active' => false,
    ], $write);
    $check('a webhook can be paused again', $hookOffStatus === 200 && ($hookOff['active'] ?? true) === false, "pause {$hookOffStatus}");

    /* ================== 6. Manager-only recovery and export =============== */
    [$editorWriteStatus] = $http('editor', 'POST', '/api.php?resource=rainfall&farm=1', [
        'amount_mm' => 3.5, 'note' => 'editor-rain-' . $suffix,
    ], $write);
    [$editorBackupReadStatus, $editorBackupRead] = $http('editor', 'GET', '/api.php?resource=backup&farm=1');
    [$editorPreviewStatus, $editorPreview] = $http('editor', 'POST', '/api.php?resource=backup&farm=1&preview=1', [
        'features' => [], 'animals' => [],
    ], $write);
    [$editorRestoreStatus, $editorRestore] = $http('editor', 'POST', '/api.php?resource=backup&farm=1', [
        'features' => [], 'animals' => [],
    ], $write);
    [$editorImportStatus, $editorImport] = $http('editor', 'POST', '/api.php?resource=import&farm=1', ['rows' => []], $write);
    [$editorExportStatus, $editorExport] = $http('editor', 'GET', '/api.php?resource=export&farm=1&type=records');
    [$editorFarmExportStatus, $editorFarmExport] = $http('editor', 'GET', '/api.php?resource=farms&farm=1&export=1&id=1');
    [$editorFarmDeleteStatus, $editorFarmDelete] = $http('editor', 'DELETE', '/api.php?resource=farms&farm=1&id=1', [
        'confirm_name' => 'x',
    ], $write);
    [$editorTokenStatus, $editorToken] = $http('editor', 'POST', '/api.php?resource=api-tokens&farm=1', ['label' => 'No'], $write);
    [$editorWebhookStatus, $editorWebhook] = $http('editor', 'POST', '/api.php?resource=webhooks&farm=1', [
        'label' => 'No', 'url' => $hookUrl,
    ], $write);
    [$editorNotifyStatus, $editorNotify] = $http('editor', 'POST', '/api.php?resource=notifications&farm=1', ['force' => true], $write);
    $editorBlocked = static fn (array $result): bool => $result[0] === 403 && ($result[1]['code'] ?? '') === 'forbidden_role';
    $check(
        'an editor can add daily records but cannot read, restore or export backups, delete a farm or manage access',
        $editorWriteStatus === 201 && $editorBackupReadStatus === 403 && ($editorBackupRead['code'] ?? '') === 'forbidden_role'
            && $editorPreviewStatus === 403 && $editorRestoreStatus === 403
            && $editorImportStatus === 403 && $editorExportStatus === 403 && $editorFarmExportStatus === 403
            && $editorFarmDeleteStatus === 403 && $editorTokenStatus === 403 && $editorWebhookStatus === 403
            && $editorNotifyStatus === 403,
        "write {$editorWriteStatus}, backup read {$editorBackupReadStatus}, preview {$editorPreviewStatus}, restore {$editorRestoreStatus}"
            . ", import {$editorImportStatus}, export {$editorExportStatus}, farm export {$editorFarmExportStatus}"
            . ", farm delete {$editorFarmDeleteStatus}, tokens {$editorTokenStatus}, webhooks {$editorWebhookStatus}, notify {$editorNotifyStatus}"
            . ', preview body ' . json_encode($editorPreview),
    );

    [$viewerReadStatus, $viewerRead] = $http('viewer', 'GET', '/api.php?resource=livestock&farm=1');
    [$viewerWriteStatus, $viewerWrite] = $http('viewer', 'POST', '/api.php?resource=rainfall&farm=1', [
        'amount_mm' => 1, 'note' => 'viewer try',
    ], $write);
    [$managerExportStatus, , $managerCsv] = $http('manager', 'GET', '/api.php?resource=export&farm=1&type=records');
    $archiveName = 'Archive Farm ' . $suffix;
    [$archiveFarmStatus, $archiveFarm] = $http('manager', 'POST', '/api.php?resource=farms&farm=1', [
        'name' => $archiveName,
    ], $write);
    $archiveFarmId = (int) ($archiveFarm['id'] ?? 0);
    [$archiveStatus, $archivedFarm] = $http('manager', 'PATCH', '/api.php?resource=farms&farm=1&id=' . $archiveFarmId, [
        'archived' => true, 'confirm_name' => $archiveName, 'base_version' => (int) ($archiveFarm['version'] ?? 1),
    ], $write);
    [$managerFarmExportStatus, $managerFarmExport] = $http('manager', 'GET', '/api.php?resource=farms&farm=1&export=1&id=' . $archiveFarmId);
    $check(
        'a viewer reads only and a manager can export records and archived farm data',
        $viewerReadStatus === 200 && is_array($viewerRead)
            && $viewerWriteStatus === 403 && ($viewerWrite['code'] ?? '') === 'forbidden_role'
            && $managerExportStatus === 200 && str_contains($managerCsv, "\n")
            && $archiveFarmStatus === 201 && $archiveStatus === 200 && ($archivedFarm['archived'] ?? false) === true
            && $managerFarmExportStatus === 200 && ($managerFarmExport['format'] ?? '') === 'farm-map-backup'
            && ($managerFarmExport['farm']['name'] ?? '') === $archiveName,
        "viewer read {$viewerReadStatus}, viewer write {$viewerWriteStatus}, manager export {$managerExportStatus}, archive {$archiveFarmStatus}/{$archiveStatus}, farm export {$managerFarmExportStatus}",
    );

    /* ==================== 7. Medicine use report ========================== */
    [$sheepStatus, $sheep] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => 'SHEEP-' . $suffix, 'name' => 'Report sheep', 'species' => 'Sheep',
    ], $write);
    $sheepId = (int) ($sheep['id'] ?? 0);
    $sheepMed = 'SheepMed ' . $suffix;
    [$sheepTreatStatus] = $http('manager', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => $sheepId, 'kind' => 'treatment', 'record_date' => $today,
        'medicine' => $sheepMed, 'dose' => '2 ml', 'meat_withdrawal_until' => $plus3, 'note' => 'sheep-note',
    ], $write);
    [$medStatus, $medReport] = $http('manager', 'GET', '/api.php?resource=medicine-report&farm=1&medicine=' . rawurlencode($withMed) . '&species=Cattle');
    $medGroup = is_array($medReport['groups'][0] ?? null) ? $medReport['groups'][0] : [];
    $medTreatments = $list($medGroup['treatments'] ?? []);
    $firstMedTreatment = is_array($medTreatments[0] ?? null) ? $medTreatments[0] : [];
    $treatmentKeysOk = array_key_exists('animal_id', $firstMedTreatment) && array_key_exists('animal_eid', $firstMedTreatment)
        && array_key_exists('record_date', $firstMedTreatment) && array_key_exists('meat_withdrawal_until', $firstMedTreatment)
        && array_key_exists('milk_withdrawal_until', $firstMedTreatment) && array_key_exists('withdrawal_until', $firstMedTreatment);
    $check(
        'the medicine report groups treatments with counts and withdrawal dates',
        $sheepStatus === 201 && $sheepTreatStatus === 201
            && $medStatus === 200 && ($medReport['total_treatments'] ?? 0) === 3 && count($list($medReport['groups'] ?? [])) === 1
            && ($medGroup['medicine'] ?? '') === $withMed && ($medGroup['species'] ?? '') === 'Cattle'
            && ($medGroup['treatment_count'] ?? 0) === 3 && ($medGroup['animals_treated'] ?? 0) === 3
            && ($medGroup['first_date'] ?? '') === $today && ($medGroup['last_date'] ?? '') === $today
            && ($medGroup['latest_meat_withdrawal'] ?? '') === $plus10
            && ($medGroup['latest_milk_withdrawal'] ?? '') === $plus6
            && ($medGroup['latest_withdrawal'] ?? '') === $plus10
            && count($medTreatments) === 3 && $treatmentKeysOk,
        "report {$medStatus}, body " . json_encode($medReport),
    );
    [$sheepReportStatus, $sheepReport] = $http('manager', 'GET', '/api.php?resource=medicine-report&farm=1&medicine=' . rawurlencode($sheepMed) . '&species=Sheep');
    [$wrongSpeciesStatus, $wrongSpecies] = $http('manager', 'GET', '/api.php?resource=medicine-report&farm=1&medicine=' . rawurlencode($withMed) . '&species=Sheep');
    [$futureReportStatus, $futureReport] = $http('manager', 'GET', '/api.php?resource=medicine-report&farm=1&from=' . $tomorrow . '&medicine=' . rawurlencode($withMed));
    [$pastReportStatus, $pastReport] = $http('manager', 'GET', '/api.php?resource=medicine-report&farm=1&to=' . $yesterday . '&medicine=' . rawurlencode($withMed));
    $check(
        'medicine report filters work by species, medicine text and date range',
        $sheepReportStatus === 200 && ($sheepReport['total_treatments'] ?? 0) === 1
            && ($sheepReport['groups'][0]['species'] ?? '') === 'Sheep'
            && $wrongSpeciesStatus === 200 && ($wrongSpecies['total_treatments'] ?? -1) === 0
            && $futureReportStatus === 200 && ($futureReport['total_treatments'] ?? -1) === 0
            && $pastReportStatus === 200 && ($pastReport['total_treatments'] ?? -1) === 0,
        "sheep {$sheepReportStatus}, wrong species {$wrongSpeciesStatus}, future {$futureReportStatus}, past {$pastReportStatus}",
    );
    [$viewerReportStatus] = $http('viewer', 'GET', '/api.php?resource=medicine-report&farm=1');
    [$editorReportStatus] = $http('editor', 'GET', '/api.php?resource=medicine-report&farm=1');
    [$shareStatus, $shareData] = $http('manager', 'POST', '/api.php?resource=share&farm=1', ['expires_days' => 0], $write);
    $shareToken = (string) ($shareData['token'] ?? '');
    [$shareReportStatus, $shareReport] = $http('shareguest', 'GET', '/api.php?resource=medicine-report&farm=1&share=' . rawurlencode($shareToken));
    $check(
        'viewers and editors can read the medicine report and share links cannot',
        $viewerReportStatus === 200 && $editorReportStatus === 200
            && $shareStatus === 201 && $shareToken !== ''
            && $shareReportStatus === 403 && ($shareReport['code'] ?? '') === 'forbidden_role',
        "viewer {$viewerReportStatus}, editor {$editorReportStatus}, share create {$shareStatus}, share report {$shareReportStatus}",
    );

    /* ========================= 8. Paged large lists ======================== */
    [$rainA1Status, $rainA1] = $http('manager', 'POST', '/api.php?resource=rainfall&farm=1', [
        'rain_date' => $today, 'amount_mm' => 6, 'area_id' => $areaAId, 'note' => 'page-rain-a1-' . $suffix,
    ], $write);
    [$rainA2Status] = $http('manager', 'POST', '/api.php?resource=rainfall&farm=1', [
        'rain_date' => $today, 'amount_mm' => 7, 'area_id' => $areaAId, 'note' => 'page-rain-a2-' . $suffix,
    ], $write);
    [$rainBStatus] = $http('manager', 'POST', '/api.php?resource=rainfall&farm=1', [
        'rain_date' => $today, 'amount_mm' => 8, 'area_id' => $areaBId, 'note' => 'page-rain-b-' . $suffix,
    ], $write);
    [, $livestockPage1] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1&page=1&per_page=2');
    [, $livestockPage2] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1&page=2&per_page=2');
    [, $livestockFull] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $page1Items = $list($livestockPage1['items'] ?? []);
    $page2Items = $list($livestockPage2['items'] ?? []);
    $page1Ids = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $page1Items);
    $page2Ids = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $page2Items);
    $fullIds = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $list($livestockFull));
    $check(
        'animal records load in pages and still return a plain list without page parameters',
        $isPaged($livestockPage1) && ($livestockPage1['page'] ?? 0) === 1 && ($livestockPage1['per_page'] ?? 0) === 2
            && count($page1Items) === 2 && count($page2Items) >= 1
            && ($livestockPage1['total'] ?? 0) === count($fullIds)
            && ($livestockPage1['pages'] ?? 0) === (int) ceil(count($fullIds) / 2)
            && !array_intersect($page1Ids, $page2Ids)
            && is_array($livestockFull) && array_is_list($livestockFull),
        'page1 ' . json_encode($livestockPage1['page'] ?? null) . ', total ' . json_encode($livestockPage1['total'] ?? null)
            . ', full ' . count($fullIds),
    );
    [$capStatus, $capped] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1&page=1&per_page=500');
    $check(
        'a page size above the limit is capped at 200',
        $capStatus === 200 && $isPaged($capped) && ($capped['per_page'] ?? 0) === 200,
        "status {$capStatus}, body " . json_encode($capped['per_page'] ?? null),
    );

    [, $rainFiltered] = $http('manager', 'GET', '/api.php?resource=rainfall&farm=1&area=' . $areaAId);
    $filteredCount = count($list($rainFiltered));
    [$rainPageStatus, $rainPage] = $http('manager', 'GET', '/api.php?resource=rainfall&farm=1&area=' . $areaAId . '&page=1&per_page=1');
    $rainPageItems = $list($rainPage['items'] ?? []);
    $rainItem = is_array($rainPageItems[0] ?? null) ? $rainPageItems[0] : [];
    $check(
        'rainfall pages keep the area filter and totals',
        $rainA1Status === 201 && $rainA2Status === 201 && $rainBStatus === 201
            && $rainPageStatus === 200 && $isPaged($rainPage) && count($rainPageItems) === 1
            && ($rainPage['total'] ?? -1) === $filteredCount && $filteredCount >= 2
            && in_array((int) ($rainItem['area_id'] ?? 0), [$areaAId, 0], true)
            && is_array($rainFiltered) && array_is_list($rainFiltered),
        "page {$rainPageStatus}, total " . json_encode($rainPage['total'] ?? null) . ", filtered {$filteredCount}",
    );

    [$rec1Status] = $http('manager', 'POST', '/api.php?resource=records&farm=1', [
        'feature_id' => $areaAId, 'kind' => 'grazing', 'record_date' => $today, 'note' => 'page-rec-1-' . $suffix,
    ], $write);
    [$rec2Status] = $http('manager', 'POST', '/api.php?resource=records&farm=1', [
        'feature_id' => $areaAId, 'kind' => 'grazing', 'record_date' => $today, 'note' => 'page-rec-2-' . $suffix,
    ], $write);
    [, $recPage1] = $http('manager', 'GET', '/api.php?resource=records&farm=1&feature=' . $areaAId . '&page=1&per_page=1');
    [, $recPage2] = $http('manager', 'GET', '/api.php?resource=records&farm=1&feature=' . $areaAId . '&page=2&per_page=1');
    [, $recFull] = $http('manager', 'GET', '/api.php?resource=records&farm=1&feature=' . $areaAId);
    $rec1 = $list($recPage1['items'] ?? []);
    $rec2 = $list($recPage2['items'] ?? []);
    $check(
        'area records page with the feature filter',
        $rec1Status === 201 && $rec2Status === 201 && $isPaged($recPage1) && ($recPage1['total'] ?? 0) === 2
            && ($recPage1['pages'] ?? 0) === 2 && count($rec1) === 1 && count($rec2) === 1
            && (int) ($rec1[0]['id'] ?? 0) !== (int) ($rec2[0]['id'] ?? 0)
            && count($list($recFull)) === 2,
        'page1 ' . json_encode($recPage1) . ', page2 ' . json_encode($recPage2),
    );

    [$pagePhotoStatus] = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'feature', 'entity_id' => $areaAId, 'caption' => 'paging-photo-' . $suffix,
        'data_url' => $pixelPng,
    ], $write);
    [$photoPageStatus, $photoPage] = $http('manager', 'GET', '/api.php?resource=photos&farm=1&all=1&page=1&per_page=1');
    [, $photoFull] = $http('manager', 'GET', '/api.php?resource=photos&farm=1&all=1');
    $check(
        'photos page through the farm photo list',
        $pagePhotoStatus === 201 && $photoPageStatus === 200 && $isPaged($photoPage)
            && count($list($photoPage['items'] ?? [])) === 1 && ($photoPage['total'] ?? 0) === count($list($photoFull))
            && ($photoPage['total'] ?? 0) >= 1 && is_array($photoFull) && array_is_list($photoFull),
        "photo create {$pagePhotoStatus}, page {$photoPageStatus}, body " . json_encode($photoPage),
    );

    $bulkPhotos = $pdo->prepare(
        "INSERT INTO `{$prefix}photos` (farm_id, entity_type, entity_id, caption, data_url, thumb_url, file_path) VALUES (1, 'feature', ?, ?, ?, '', '')"
    );
    for ($i = 1; $i <= 505; $i += 1) {
        $bulkPhotos->execute([$areaAId, 'bulk-photo-' . $i . '-' . $suffix, $pixelPng]);
    }
    [$bulkPhotoStatus, $bulkPhotoPage] = $http('manager', 'GET', '/api.php?resource=photos&farm=1&all=1&page=6&per_page=100');
    $bulkPhotoItems = $list($bulkPhotoPage['items'] ?? []);
    $bulkPhotoTotal = (int) ($bulkPhotoPage['total'] ?? 0);
    $check(
        'the farm photo list pages past 500 photos',
        $bulkPhotoStatus === 200 && $isPaged($bulkPhotoPage) && $bulkPhotoTotal >= 506
            && ($bulkPhotoPage['page'] ?? 0) === 6
            && ($bulkPhotoPage['pages'] ?? 0) === (int) ceil($bulkPhotoTotal / 100)
            && count($bulkPhotoItems) === min(100, $bulkPhotoTotal - 500),
        "status {$bulkPhotoStatus}, total {$bulkPhotoTotal}, items " . count($bulkPhotoItems) . ', body ' . json_encode($bulkPhotoPage['page'] ?? null),
    );

    [$historyPageStatus, $historyPage1] = $http('manager', 'GET', '/api.php?resource=history&farm=1&page=1&per_page=1');
    [, $historyPage2] = $http('manager', 'GET', '/api.php?resource=history&farm=1&page=2&per_page=1');
    [, $historyFull] = $http('manager', 'GET', '/api.php?resource=history&farm=1&limit=5');
    $h1 = $list($historyPage1['items'] ?? []);
    $h2 = $list($historyPage2['items'] ?? []);
    $check(
        'history pages show different entries and keep the old list shape without pages',
        $historyPageStatus === 200 && $isPaged($historyPage1) && ($historyPage1['total'] ?? 0) > 1
            && ($historyPage1['pages'] ?? 0) === ($historyPage1['total'] ?? 0)
            && count($h1) === 1 && count($h2) === 1
            && (int) ($h1[0]['id'] ?? 0) !== (int) ($h2[0]['id'] ?? 0)
            && is_array($historyFull) && array_is_list($historyFull),
        'page1 ' . json_encode($historyPage1) . ', page2 ' . json_encode($historyPage2),
    );

    [, $movePage] = $http('manager', 'GET', '/api.php?resource=animal-movements&farm=1&animal=' . $wa1Id . '&page=1&per_page=1');
    [, $animalRecPage] = $http('manager', 'GET', '/api.php?resource=animal-records&farm=1&page=1&per_page=1');
    [, $animalRecFull] = $http('manager', 'GET', '/api.php?resource=animal-records&farm=1');
    $check(
        'animal movements and animal records also page with totals',
        $isPaged($movePage) && ($movePage['total'] ?? 0) === 1
            && count($list($movePage['items'] ?? [])) === 1
            && $isPaged($animalRecPage) && ($animalRecPage['total'] ?? 0) === count($list($animalRecFull))
            && ($animalRecPage['total'] ?? 0) >= 4 && count($list($animalRecPage['items'] ?? [])) === 1
            && is_array($animalRecFull) && array_is_list($animalRecFull),
        'movements ' . json_encode($movePage) . ', animal records ' . json_encode($animalRecPage),
    );

    /* ============ 9. Alert per-channel status and retry =================== */
    [$notifyGetStatus, $notifyStatus] = $http('manager', 'GET', '/api.php?resource=notifications&farm=1');
    $statusChannels = is_array($notifyStatus['channels'] ?? null) ? $notifyStatus['channels'] : [];
    $check(
        'the alert status lists both channels before anything is sent',
        $notifyGetStatus === 200 && ($notifyStatus['configured'] ?? false) === true
            && ($notifyStatus['webhook'] ?? false) === true && ($notifyStatus['email'] ?? true) === false
            && array_key_exists('webhook', $statusChannels) && array_key_exists('email', $statusChannels),
        "status {$notifyGetStatus}, body " . json_encode($notifyStatus),
    );

    $setHookMode('200');
    [$notifySentStatus, $notifySent] = $http('manager', 'POST', '/api.php?resource=notifications&farm=1', ['force' => true], $write);
    $sentChannels = is_array($notifySent['channels'] ?? null) ? $notifySent['channels'] : [];
    [, $notifyAfterSent] = $http('manager', 'GET', '/api.php?resource=notifications&farm=1');
    $afterSentChannels = is_array($notifyAfterSent['channels'] ?? null) ? $notifyAfterSent['channels'] : [];
    $recentSent = $list($notifyAfterSent['recent_deliveries'] ?? []);
    $check(
        'a forced alert records a sent webhook and skips the missing email',
        $notifySentStatus === 200 && ($notifySent['sent'] ?? false) === true
            && ($sentChannels['webhook']['status'] ?? '') === 'sent'
            && ($sentChannels['email']['status'] ?? '') === 'skipped'
            && ($afterSentChannels['webhook']['status'] ?? '') === 'sent'
            && count($recentSent) >= 1 && ($recentSent[0]['channel'] ?? '') === 'webhook'
            && ($recentSent[0]['status'] ?? '') === 'sent',
        "send {$notifySentStatus}, body " . json_encode($notifySent) . ', status ' . json_encode($afterSentChannels),
    );

    $setHookMode('500');
    [$notifyFailStatus, $notifyFail] = $http('manager', 'POST', '/api.php?resource=notifications&farm=1', ['force' => true], $write);
    [, $notifyAfterFail] = $http('manager', 'GET', '/api.php?resource=notifications&farm=1');
    $afterFailChannels = is_array($notifyAfterFail['channels'] ?? null) ? $notifyAfterFail['channels'] : [];
    $recentFail = $list($notifyAfterFail['recent_deliveries'] ?? []);
    $check(
        'a failed alert returns an error, keeps the channel failure and logs it',
        $notifyFailStatus === 502 && ($notifyFail['code'] ?? '') === 'notify_failed'
            && ($notifyFail['channels']['webhook']['status'] ?? '') === 'failed'
            && ($notifyFail['channels']['webhook']['error'] ?? '') !== ''
            && ($afterFailChannels['webhook']['status'] ?? '') === 'failed'
            && ($afterFailChannels['webhook']['error'] ?? '') !== ''
            && ($notifyAfterFail['last_error'] ?? '') !== ''
            && count($recentFail) >= 1 && ($recentFail[0]['channel'] ?? '') === 'webhook'
            && ($recentFail[0]['status'] ?? '') === 'failed',
        "fail {$notifyFailStatus}, body " . json_encode($notifyFail) . ', status ' . json_encode($afterFailChannels),
    );

    $setHookMode('200');
    @unlink($hookLog);
    [$retryStatus, $retryData] = $http('manager', 'POST', '/api.php?resource=notifications&farm=1', ['retry_failed' => true], $write);
    $retryLines = $hookLines();
    $retryChannels = is_array($retryData['channels'] ?? null) ? $retryData['channels'] : [];
    [, $notifyAfterRetry] = $http('manager', 'GET', '/api.php?resource=notifications&farm=1');
    $afterRetryChannels = is_array($notifyAfterRetry['channels'] ?? null) ? $notifyAfterRetry['channels'] : [];
    $recentRetry = $list($notifyAfterRetry['recent_deliveries'] ?? []);
    $hasSentAndFailed = false;
    foreach ($recentRetry as $row) {
        if (($row['channel'] ?? '') === 'webhook' && ($row['status'] ?? '') === 'failed') {
            $hasSentAndFailed = true;
        }
    }
    $check(
        'retrying failed channels sends only the failed webhook and records the new result',
        $retryStatus === 200 && ($retryData['sent'] ?? false) === true
            && ($retryChannels['webhook']['status'] ?? '') === 'sent'
            && ($retryChannels['email']['status'] ?? '') === 'skipped'
            && count($retryLines) === 1
            && ($afterRetryChannels['webhook']['status'] ?? '') === 'sent'
            && count($recentRetry) >= 2 && ($recentRetry[0]['channel'] ?? '') === 'webhook'
            && ($recentRetry[0]['status'] ?? '') === 'sent'
            && $hasSentAndFailed,
        "retry {$retryStatus}, body " . json_encode($retryData) . ', hook requests ' . count($retryLines)
            . ', deliveries ' . json_encode($recentRetry),
    );
} catch (Throwable $error) {
    $check('the check completes', false, $error->getMessage());
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc, 15);
        @proc_close($proc);
    }
    if (is_resource($hookProc)) {
        @proc_terminate($hookProc, 15);
        @proc_close($hookProc);
    }
    if ($pdo instanceof PDO) {
        $pdo = null;
    }
    if (isset($server) && $server instanceof PDO && preg_match('/^pasture_allfollow_check_[a-f0-9]+$/', $tempDb)) {
        $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
    }
    $removeDir($tempRoot);
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'ALL FOLLOWUPS API CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
