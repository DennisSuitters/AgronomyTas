<?php
declare(strict_types=1);

/*
 * Real-server check for the remaining follow-up features.
 * Run: php tests/ten-followups-api-check.php
 *
 * It makes a temporary database, upload folder, backup folder and PHP server,
 * then removes everything it made. It never opens the farm database.
 * It checks automatic backup files and download data, share passcode limits
 * and edits, treatment fields, record edit conflicts, grazing rotation, the
 * herd report CSV, search data, unified Bin restore and farm archive.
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
$tempDb = 'pasture_extras_check_' . bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . '/farm-extras-check-' . bin2hex(random_bytes(4));
$uploadDir = $tempRoot . '/uploads';
$backupDir = $tempRoot . '/automatic-backups';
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
    foreach ([$tempRoot . '/lib', $uploadDir, $backupDir] as $folder) {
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
            'farms' => '*',
        ],
        'viewer' => [
            'name' => 'Viewer Four',
            'password_hash' => password_hash('viewer-pass', PASSWORD_DEFAULT),
            'role' => 'viewer',
            'farms' => '*',
        ],
        'plant-editor' => [
            'name' => 'Plant Editor',
            'password_hash' => password_hash('plant-editor-pass', PASSWORD_DEFAULT),
            'role' => 'editor',
            'farms' => '*',
            'can_manage_plants' => true,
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
    $env['FARM_SESSION_NAME'] = 'farm_ten_check_' . bin2hex(random_bytes(3));
    $env['FARM_AUTH_IDLE_TIMEOUT'] = '1800';
    $env['FARM_AUTH_ABSOLUTE_TIMEOUT'] = '86400';
    $env['FARM_AUTH_MAX_FAILED'] = '3';
    $env['FARM_AUTH_LOCKOUT_SECONDS'] = '60';
    $env['FARM_AUTH_IP_MAX_FAILED'] = '20';
    $env['FARM_AUTH_IP_LOCKOUT_SECONDS'] = '600';
    $env['FARM_PHOTO_QUOTA_BYTES'] = '52428800';
    $env['FARM_BACKUP_KEY'] = 'extras-check-key-123456';
    $env['FARM_NOTIFY_EMAIL'] = '';
    $env['FARM_NOTIFY_WEBHOOK'] = '';
    $env['FARM_WEBHOOK_ALLOW_PRIVATE'] = '1';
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
        return [$status, json_decode($responseBody, true), $responseBody, $responseHeaders];
    };
    $write = ['X-Farm-Request' => '1'];
    $login = static function (string $who, string $username, string $password) use ($http, $write): array {
        return $http($who, 'POST', '/api.php?resource=auth', ['username' => $username, 'password' => $password], $write);
    };


    $suffix = bin2hex(random_bytes(4));
    $today = gmdate('Y-m-d');
    $hasId = static function (mixed $list, int $id): bool {
        foreach (is_array($list) ? $list : [] as $row) {
            if ((int) ($row['id'] ?? 0) === $id) return true;
        }
        return false;
    };

    [$status] = $login('manager', 'manager', 'manager-pass');
    if ($status !== 200) {
        throw new RuntimeException('The manager could not sign in: ' . $status);
    }
    [$viewerLogin] = $login('viewer', 'viewer', 'viewer-pass');
    [$plantEditorLogin] = $login('plant-editor', 'plant-editor', 'plant-editor-pass');
    if ($viewerLogin !== 200 || $plantEditorLogin !== 200) {
        throw new RuntimeException('The plant access users could not sign in: ' . $viewerLogin . '/' . $plantEditorLogin);
    }

    /* ------------------------- treatment rules and animals ------------------ */
    [$ruleStatus, $rule] = $http('manager', 'POST', '/api.php?resource=treatment-rules&farm=1', [
        'species' => 'Cattle', 'medicine' => 'Oxytet ' . $suffix, 'meat_days' => 14, 'milk_days' => 7, 'note' => 'Check rule',
    ], $write);
    [$animalStatus, $animal] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => 'EXTRA-' . $suffix, 'name' => 'Extras cow', 'species' => 'Cattle', 'status' => 'active', 'status_note' => 'Bred',
    ], $write);
    $animalId = (int) ($animal['id'] ?? 0);
    [$parentStatus, $parentSaved] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => 'PARENT-' . $suffix, 'name' => 'Extras bull', 'species' => 'Cattle', 'sex' => 'male',
    ], $write);
    $parentId = (int) ($parentSaved['id'] ?? 0);
    $animalVersion = (int) ($animal['version'] ?? 1);
    if ($parentId > 0 && $animalId > 0) {
        [$linkStatus, $linked] = $http('manager', 'PATCH', '/api.php?resource=livestock&farm=1&id=' . $animalId, [
            'sire_id' => $parentId, 'base_version' => $animalVersion,
        ], $write);
        $animalVersion = (int) ($linked['version'] ?? $animalVersion + 1);
    } else {
        $linkStatus = 0; $linked = [];
    }
    [$treatStatus, $treatment] = $http('manager', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => $animalId, 'kind' => 'treatment', 'record_date' => $today,
        'medicine' => 'Oxytet ' . $suffix, 'dose' => '20 ml',
    ], $write);
    $expectMeat = gmdate('Y-m-d', strtotime($today . ' +14 days'));
    $expectMilk = gmdate('Y-m-d', strtotime($today . ' +7 days'));
    $check(
        'treatment rules fill meat and milk withdrawal dates',
        $ruleStatus === 201 && ($rule['id'] ?? 0) > 0
            && $treatStatus === 201 && ($treatment['meat_withdrawal_until'] ?? '') === $expectMeat
            && ($treatment['milk_withdrawal_until'] ?? '') === $expectMilk
            && ($treatment['withdrawal_until'] ?? '') === $expectMeat,
        "rule {$ruleStatus}, treatment {$treatStatus}, body " . json_encode($treatment),
    );
    $dueSource = gmdate('Y-m-d', strtotime('-10 days'));
    $dueDate = gmdate('Y-m-d', strtotime('+4 days'));
    [$dueTreatStatus, $dueTreatment] = $http('manager', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => $animalId, 'kind' => 'treatment', 'record_date' => $dueSource,
        'medicine' => 'Oxytet ' . $suffix, 'dose' => '5 ml',
    ], $write);
    [$digestStatus, $digest] = $http('manager', 'GET', '/api.php?resource=notifications&farm=1');
    $withdrawalItems = array_values(array_filter(
        is_array($digest['digest'] ?? null) ? $digest['digest'] : [],
        static fn (array $item): bool => ($item['kind'] ?? '') === 'withdrawal'
            && ($item['date'] ?? '') === $dueDate
            && str_contains((string) ($item['detail'] ?? ''), 'Oxytet ' . $suffix),
    ));
    $check(
        'the notification digest lists one withdrawal item per due date',
        $dueTreatStatus === 201 && ($dueTreatment['meat_withdrawal_until'] ?? '') === $dueDate
            && ($dueTreatment['withdrawal_until'] ?? '') === $dueDate
            && $digestStatus === 200 && count($withdrawalItems) === 1,
        "treatment {$dueTreatStatus}, digest {$digestStatus}, items " . json_encode($withdrawalItems),
    );
    $check(
        'an animal keeps its status, dam/sire links and lifecycle fields',
        $animalStatus === 201 && $parentStatus === 201
            && $linkStatus === 200 && (int) ($linked['sire_id'] ?? 0) === $parentId
            && ($linked['status'] ?? '') === 'active' && ($linked['status_note'] ?? '') === 'Bred',
        "animal {$animalStatus}, parent {$parentStatus}, link {$linkStatus}, body " . json_encode($linked),
    );
    [$paddockStatus, $paddock] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Extras move paddock ' . $suffix, 'category' => 'pasture',
        'points' => [[-37.615, 144.77], [-37.615, 144.771], [-37.616, 144.771], [-37.616, 144.77]],
    ], $write);
    $paddockId = (int) ($paddock['id'] ?? 0);
    $moveDate = gmdate('Y-m-d', strtotime('-1 day'));
    [$moveStatus, $movement] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $animalId, 'move_date' => $moveDate, 'kind' => 'move',
        'to_area_id' => $paddockId, 'note' => 'Rotate paddock',
    ], $write);
    [, $animalAfterMove] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $movedRow = null;
    foreach (is_array($animalAfterMove) ? $animalAfterMove : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $animalId) { $movedRow = $row; break; }
    }
    $check(
        'a move movement keeps its date and note and changes the animal area',
        $paddockStatus === 201 && $moveStatus === 201 && ($movement['kind'] ?? '') === 'move'
            && ($movement['move_date'] ?? '') === $moveDate && ($movement['note'] ?? '') === 'Rotate paddock'
            && ($movement['to_area_id'] ?? 0) === $paddockId
            && is_array($movedRow) && (int) ($movedRow['area_id'] ?? 0) === $paddockId
            && ($movedRow['area_since'] ?? '') === $moveDate,
        "paddock {$paddockStatus}, move {$moveStatus}, row " . json_encode($movedRow),
    );
    [$blockedSaleStatus, $blockedSale] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $animalId, 'move_date' => $today, 'kind' => 'sale', 'note' => 'Sold at market',
    ], $write);
    [$saleStatus, $movement] = $http('manager', 'POST', '/api.php?resource=animal-movements&farm=1', [
        'animal_id' => $animalId, 'move_date' => $today, 'kind' => 'sale', 'note' => 'Sold at market',
        'confirm_withdrawal' => true,
    ], $write);
    [, $animalAfterSale] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $soldRow = null;
    foreach (is_array($animalAfterSale) ? $animalAfterSale : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $animalId) { $soldRow = $row; break; }
    }
    [$moveListStatus, $moveList] = $http('manager', 'GET', '/api.php?resource=animal-movements&farm=1&animal=' . $animalId);
    $check(
        'a sale during a withdrawal is blocked until it is confirmed, then marks the animal as sold',
        $blockedSaleStatus === 409 && ($blockedSale['code'] ?? '') === 'withdrawal_active'
            && $saleStatus === 201 && ($movement['kind'] ?? '') === 'sale'
            && $moveListStatus === 200 && count(is_array($moveList) ? $moveList : []) >= 1
            && is_array($soldRow) && ($soldRow['status'] ?? '') === 'sold',
        "blocked {$blockedSaleStatus}, move {$saleStatus}, list {$moveListStatus}, animal " . json_encode($soldRow['status'] ?? null),
    );

    /* ------------------------------- rainfall ------------------------------- */
    [$rainStatus, $rain] = $http('manager', 'POST', '/api.php?resource=rainfall&farm=1', [
        'rain_date' => $today, 'amount_mm' => 12.5, 'note' => 'Check rain ' . $suffix,
    ], $write);
    [$rainListStatus, $rainList] = $http('manager', 'GET', '/api.php?resource=rainfall&farm=1');
    [$rainSummaryStatus, $rainSummary] = $http('manager', 'GET', '/api.php?resource=rainfall&farm=1&summary=1&since=' . $today);
    $check(
        'rainfall records save, list and sum for a period',
        $rainStatus === 201 && (float) ($rain['amount_mm'] ?? 0) === 12.5
            && $rainListStatus === 200 && count(is_array($rainList) ? $rainList : []) >= 1
            && $rainSummaryStatus === 200 && (float) ($rainSummary['mm'] ?? 0) >= 12.5 && (int) ($rainSummary['days'] ?? 0) >= 1,
        "create {$rainStatus}, list {$rainListStatus}, summary {$rainSummaryStatus} " . json_encode($rainSummary),
    );
    $rainId = (int) ($rain['id'] ?? 0);
    [$rainPatchStatus, $rainPatched] = $http('manager', 'PATCH', '/api.php?resource=rainfall&farm=1&id=' . $rainId, [
        'rain_date' => $today, 'amount_mm' => 18.5, 'note' => 'Edited rain ' . $suffix, 'base_version' => (int) ($rain['version'] ?? 1),
    ], $write);
    [$rainStaleStatus, $rainStale] = $http('manager', 'PATCH', '/api.php?resource=rainfall&farm=1&id=' . $rainId, [
        'amount_mm' => 20, 'base_version' => (int) ($rain['version'] ?? 1),
    ], $write);
    $check(
        'rainfall PATCH edits a record, bumps its version and rejects a stale version',
        $rainPatchStatus === 200 && (float) ($rainPatched['amount_mm'] ?? 0) === 18.5
            && ($rainPatched['note'] ?? '') === 'Edited rain ' . $suffix
            && (int) ($rainPatched['version'] ?? 0) === (int) ($rain['version'] ?? 1) + 1
            && $rainStaleStatus === 409 && ($rainStale['code'] ?? '') === 'stale_version',
        "patch {$rainPatchStatus}, stale {$rainStaleStatus} " . json_encode($rainStale),
    );
    $rainNoIdStatus = $http('manager', 'PATCH', '/api.php?resource=rainfall&farm=1', ['amount_mm' => 1], $write)[0];
    $rainMissingStatus = $http('manager', 'PATCH', '/api.php?resource=rainfall&farm=1&id=999999', ['amount_mm' => 1], $write)[0];
    $check(
        'rainfall PATCH needs an id that exists on the farm',
        $rainNoIdStatus === 400 && $rainMissingStatus === 404,
        "no id {$rainNoIdStatus}, missing {$rainMissingStatus}",
    );

    /* --------------------------- garden plantings --------------------------- */
    $harvestDay = gmdate('Y-m-d', strtotime('+30 days'));
    [$plantStatus, $plant] = $http('manager', 'POST', '/api.php?resource=garden-plantings&farm=1', [
        'feature_id' => $paddockId, 'crop_type' => 'Tomato', 'variety' => 'Roma', 'quantity' => 4,
        'planted_on' => $today, 'expected_harvest_on' => $harvestDay, 'spacing_cm' => 50, 'status' => 'planted',
        'harvest_interval_days' => 7,
    ], $write);
    $plantId = (int) ($plant['id'] ?? 0);
    [$plantListStatus, $plantList] = $http('manager', 'GET', '/api.php?resource=garden-plantings&farm=1&feature=' . $paddockId);
    $plantFound = false;
    foreach (is_array($plantList) ? $plantList : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $plantId) { $plantFound = true; break; }
    }
    $check(
        'a garden planting saves, lists for its area and returns its names',
        $plantStatus === 201 && $plantId > 0 && ($plant['crop_type'] ?? '') === 'Tomato'
            && ($plant['variety'] ?? '') === 'Roma' && (int) ($plant['quantity'] ?? 0) === 4
            && ($plant['feature_name'] ?? '') === 'Extras move paddock ' . $suffix
            && (int) ($plant['harvest_interval_days'] ?? 0) === 7
            && $plantListStatus === 200 && $plantFound,
        "create {$plantStatus}, list {$plantListStatus} " . json_encode($plant),
    );
    [$plantPatchStatus, $plantPatched] = $http('manager', 'PATCH', '/api.php?resource=garden-plantings&farm=1&id=' . $plantId, [
        'status' => 'harvested', 'harvested_on' => $today, 'harvest_interval_days' => 9,
        'base_version' => (int) ($plant['version'] ?? 1),
    ], $write);
    [$plantStaleStatus, $plantStale] = $http('manager', 'PATCH', '/api.php?resource=garden-plantings&farm=1&id=' . $plantId, [
        'status' => 'removed', 'base_version' => (int) ($plant['version'] ?? 1),
    ], $write);
    [$plantBadStatus] = $http('manager', 'POST', '/api.php?resource=garden-plantings&farm=1', [
        'feature_id' => $paddockId, 'crop_type' => '',
    ], $write);
    [$plantBadIntervalStatus] = $http('manager', 'POST', '/api.php?resource=garden-plantings&farm=1', [
        'feature_id' => $paddockId, 'crop_type' => 'Tomato', 'harvest_interval_days' => 0,
    ], $write);
    $check(
        'a planting PATCH updates its status and pick interval and rejects a stale version, a blank crop or a bad interval',
        $plantPatchStatus === 200 && ($plantPatched['status'] ?? '') === 'harvested'
            && ($plantPatched['harvested_on'] ?? '') === $today
            && (int) ($plantPatched['harvest_interval_days'] ?? 0) === 9
            && (int) ($plantPatched['version'] ?? 0) === (int) ($plant['version'] ?? 1) + 1
            && $plantStaleStatus === 409 && ($plantStale['code'] ?? '') === 'stale_version'
            && $plantBadStatus === 400 && $plantBadIntervalStatus === 400,
        "patch {$plantPatchStatus}, stale {$plantStaleStatus}, bad {$plantBadStatus}, interval {$plantBadIntervalStatus}",
    );
    [$harvestLogStatus, $harvestLog] = $http('manager', 'POST', '/api.php?resource=garden-harvests&farm=1', [
        'planting_id' => $plantId, 'harvested_on' => $today, 'quantity' => 3, 'weight_kg' => 1.25, 'notes' => 'First pick',
    ], $write);
    $harvestLogId = (int) ($harvestLog['id'] ?? 0);
    [$harvestLogListStatus, $harvestLogList] = $http('manager', 'GET', '/api.php?resource=garden-harvests&farm=1&planting=' . $plantId);
    $harvestLogFound = false;
    foreach (is_array($harvestLogList) ? $harvestLogList : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $harvestLogId) { $harvestLogFound = true; break; }
    }
    [$harvestLogBadStatus] = $http('manager', 'POST', '/api.php?resource=garden-harvests&farm=1', [
        'planting_id' => $plantId, 'harvested_on' => 'not-a-date',
    ], $write);
    [$harvestLogBadWeightStatus] = $http('manager', 'POST', '/api.php?resource=garden-harvests&farm=1', [
        'planting_id' => $plantId, 'harvested_on' => $today, 'weight_kg' => 0.001,
    ], $write);
    [$harvestLogPatchStatus, $harvestLogPatched] = $http('manager', 'PATCH', '/api.php?resource=garden-harvests&farm=1&id=' . $harvestLogId, [
        'weight_kg' => 2.5, 'base_version' => (int) ($harvestLog['version'] ?? 1),
    ], $write);
    $check(
        'a harvest log saves for its planting, lists and updates and rejects a bad date or weight',
        $harvestLogStatus === 201 && $harvestLogId > 0 && ($harvestLog['crop_type'] ?? '') === 'Tomato'
            && (int) ($harvestLog['feature_id'] ?? 0) === $paddockId && (int) ($harvestLog['quantity'] ?? 0) === 3
            && (float) ($harvestLog['weight_kg'] ?? 0) === 1.25 && ($harvestLog['notes'] ?? '') === 'First pick'
            && $harvestLogListStatus === 200 && $harvestLogFound && $harvestLogBadStatus === 400 && $harvestLogBadWeightStatus === 400
            && $harvestLogPatchStatus === 200 && (float) ($harvestLogPatched['weight_kg'] ?? 0) === 2.5
            && (int) ($harvestLogPatched['version'] ?? 0) === (int) ($harvestLog['version'] ?? 1) + 1,
        "create {$harvestLogStatus}, list {$harvestLogListStatus}, bad {$harvestLogBadStatus}, weight {$harvestLogBadWeightStatus}, patch {$harvestLogPatchStatus} " . json_encode($harvestLog),
    );
    [$harvestLogDeleteStatus] = $http('manager', 'DELETE', '/api.php?resource=garden-harvests&farm=1&id=' . $harvestLogId, null, $write);
    [, $harvestLogAfter] = $http('manager', 'GET', '/api.php?resource=garden-harvests&farm=1&planting=' . $plantId);
    $check(
        'a harvest log deletes and leaves the planting list empty',
        $harvestLogDeleteStatus === 204 && is_array($harvestLogAfter) && count($harvestLogAfter) === 0,
        "delete {$harvestLogDeleteStatus} " . json_encode($harvestLogAfter),
    );

    /* --------------------------- irrigation zones -------------------------- */
    [$zoneStatus, $zone] = $http('manager', 'POST', '/api.php?resource=irrigation-zones&farm=1', [
        'name' => 'Bed soak ' . $suffix, 'feature_id' => $paddockId, 'water_asset_id' => $paddockId,
        'irrigation_type' => 'Drip', 'emitter_rate_lph' => 2.5, 'run_minutes' => 30,
        'interval_days' => 2, 'start_time' => '06:30',
    ], $write);
    $zoneId = (int) ($zone['id'] ?? 0);
    [$zoneListStatus, $zoneList] = $http('manager', 'GET', '/api.php?resource=irrigation-zones&farm=1&feature=' . $paddockId);
    $zoneFound = false;
    foreach (is_array($zoneList) ? $zoneList : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $zoneId) { $zoneFound = true; break; }
    }
    $check(
        'an irrigation zone saves with its schedule, water asset and area',
        $zoneStatus === 201 && $zoneId > 0 && ($zone['name'] ?? '') === 'Bed soak ' . $suffix
            && (float) ($zone['emitter_rate_lph'] ?? 0) === 2.5 && (int) ($zone['run_minutes'] ?? 0) === 30
            && (int) ($zone['interval_days'] ?? 0) === 2 && ($zone['start_time'] ?? '') === '06:30'
            && ($zone['active'] ?? false) === true && ($zone['water_asset_name'] ?? '') === 'Extras move paddock ' . $suffix
            && $zoneListStatus === 200 && $zoneFound,
        "create {$zoneStatus}, list {$zoneListStatus} " . json_encode($zone),
    );
    [$zonePatchStatus, $zonePatched] = $http('manager', 'PATCH', '/api.php?resource=irrigation-zones&farm=1&id=' . $zoneId, [
        'active' => false, 'base_version' => (int) ($zone['version'] ?? 1),
    ], $write);
    [$zoneBadStatus] = $http('manager', 'POST', '/api.php?resource=irrigation-zones&farm=1', [
        'name' => 'Bad time', 'feature_id' => $paddockId, 'start_time' => '25:99',
    ], $write);
    $check(
        'an irrigation zone can be turned off and refuses a bad start time',
        $zonePatchStatus === 200 && ($zonePatched['active'] ?? true) === false
            && (int) ($zonePatched['version'] ?? 0) === (int) ($zone['version'] ?? 1) + 1
            && $zoneBadStatus === 400,
        "patch {$zonePatchStatus}, bad {$zoneBadStatus}",
    );
    [$plantDeleteStatus] = $http('manager', 'DELETE', '/api.php?resource=garden-plantings&farm=1&id=' . $plantId, null, $write);
    [$zoneDeleteStatus] = $http('manager', 'DELETE', '/api.php?resource=irrigation-zones&farm=1&id=' . $zoneId, null, $write);
    [, $plantAfter] = $http('manager', 'GET', '/api.php?resource=garden-plantings&farm=1&feature=' . $paddockId);
    [, $zoneAfter] = $http('manager', 'GET', '/api.php?resource=irrigation-zones&farm=1&feature=' . $paddockId);
    $check(
        'a planting and an irrigation zone delete and leave the area lists empty',
        $plantDeleteStatus === 204 && $zoneDeleteStatus === 204
            && is_array($plantAfter) && count($plantAfter) === 0
            && is_array($zoneAfter) && count($zoneAfter) === 0,
        "plant delete {$plantDeleteStatus}, zone delete {$zoneDeleteStatus} " . json_encode([$plantAfter, $zoneAfter]),
    );

    /* ------------------------- read-only token access ----------------------- */
    [$tokenStatus, $tokenData] = $http('manager', 'POST', '/api.php?resource=api-tokens&farm=1', ['label' => 'Extras check'], $write);
    $token = (string) ($tokenData['token'] ?? '');
    $tokenId = (int) ($tokenData['id'] ?? 0);
    $tokenHeaders = ['Authorization' => 'Bearer ' . $token, 'X-Farm-Request' => '1'];
    [$tokenReadStatus, $tokenRead] = $http('token', 'GET', '/api.php?resource=livestock&farm=1', null, $tokenHeaders);
    [$tokenWriteStatus] = $http('token', 'POST', '/api.php?resource=livestock&farm=1', ['eid' => 'NOPE-' . $suffix], $tokenHeaders);
    [$tokenDeniedStatus] = $http('token', 'GET', '/api.php?resource=api-tokens&farm=1', null, $tokenHeaders);
    $check(
        'an API token reads farm data and cannot write or read secrets',
        $tokenStatus === 201 && $token !== '' && $tokenId > 0
            && $tokenReadStatus === 200 && is_array($tokenRead)
            && $tokenWriteStatus === 403 && $tokenDeniedStatus === 403,
        "create {$tokenStatus}, read {$tokenReadStatus}, write {$tokenWriteStatus}, secrets {$tokenDeniedStatus}",
    );
    $revokeStatus = $http('manager', 'DELETE', '/api.php?resource=api-tokens&farm=1&id=' . $tokenId, null, $write)[0];
    [$tokenAfterRevoke] = $http('token', 'GET', '/api.php?resource=livestock&farm=1', null, $tokenHeaders);
    $check(
        'a revoked API token is refused',
        $revokeStatus === 204 && $tokenAfterRevoke === 401,
        "revoke {$revokeStatus}, after {$tokenAfterRevoke}",
    );

    /* ------------------------------ feed stock API -------------------------- */
    $feedCreateStatus = 0;
    $feedCreate = null;
    $feedValidation = [];
    $feedValidationErrors = [];
    foreach ([
        'name' => ['feed_type' => 'Pellets', 'quantity' => 2, 'unit' => 't'],
        'quantity' => ['name' => 'Bad feed ' . $suffix, 'quantity' => -1],
        'expiry_on' => ['name' => 'Bad feed ' . $suffix, 'expiry_on' => 'not-a-date'],
    ] as $case => $payload) {
        [$feedValidation[$case], $feedValidationErrors[$case]] = $http('manager', 'POST', '/api.php?resource=feed-stock&farm=1', $payload, $write);
    }
    $feedNoId = $http('manager', 'PATCH', '/api.php?resource=feed-stock&farm=1', ['quantity' => 3], $write);
    $feedMissingId = $http('manager', 'PATCH', '/api.php?resource=feed-stock&farm=1&id=999999', ['quantity' => 3], $write);
    $check(
        'feed stock validation rejects missing names, bad numbers, bad dates and missing ids',
        $feedValidation === ['name' => 400, 'quantity' => 400, 'expiry_on' => 400]
            && ($feedValidationErrors['name']['error'] ?? '') === 'Add a feed name.'
            && ($feedValidationErrors['quantity']['error'] ?? '') === 'Enter a number of 0 or more.'
            && ($feedValidationErrors['expiry_on']['error'] ?? '') === 'Use a valid best before date.'
            && $feedNoId[0] === 400 && ($feedNoId[1]['error'] ?? '') === 'Feed stock id is required.'
            && $feedMissingId[0] === 404 && ($feedMissingId[1]['error'] ?? '') === 'Feed stock not found.',
        json_encode([$feedValidation, $feedValidationErrors, $feedNoId, $feedMissingId], JSON_UNESCAPED_SLASHES),
    );
    [$feedCreateStatus, $feedCreate] = $http('manager', 'POST', '/api.php?resource=feed-stock&farm=1', [
        'name' => 'API feed ' . $suffix, 'feed_type' => 'Pellets', 'batch' => 'F1',
        'quantity' => 2, 'unit' => 't', 'low_level' => 1, 'expiry_on' => '2030-01-01', 'note' => 'First',
    ], $write);
    $feedId = (int) ($feedCreate['id'] ?? 0);
    $feedVersion = (int) ($feedCreate['version'] ?? 0);
    [$feedPatchStatus, $feedPatch] = $http('manager', 'PATCH', '/api.php?resource=feed-stock&farm=1&id=' . $feedId, [
        'quantity' => 6, 'note' => 'Changed', 'base_version' => $feedVersion,
    ], $write);
    $feedAfterPatchVersion = (int) ($feedPatch['version'] ?? 0);
    [$feedStaleStatus, $feedStale] = $http('manager', 'PATCH', '/api.php?resource=feed-stock&farm=1&id=' . $feedId, [
        'quantity' => 9, 'base_version' => $feedVersion,
    ], $write);
    [$feedAfterStaleStatus, $feedAfterStale] = $http('manager', 'GET', '/api.php?resource=feed-stock&farm=1');
    $feedAfterStaleRow = null;
    foreach (is_array($feedAfterStale) ? $feedAfterStale : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $feedId) { $feedAfterStaleRow = $row; break; }
    }
    $check(
        'feed stock PATCH needs the current base_version and rejects a stale version',
        $feedCreateStatus === 201 && $feedId > 0 && $feedVersion === 1
            && $feedPatchStatus === 200 && (float) ($feedPatch['quantity'] ?? 0) === 6.0
            && ($feedPatch['note'] ?? '') === 'Changed' && $feedAfterPatchVersion === $feedVersion + 1
            && $feedStaleStatus === 409 && ($feedStale['code'] ?? '') === 'stale_version'
            && (int) ($feedStale['current']['version'] ?? 0) === $feedAfterPatchVersion
            && $feedAfterStaleStatus === 200 && is_array($feedAfterStaleRow)
            && (float) ($feedAfterStaleRow['quantity'] ?? 0) === 6.0
            && ($feedAfterStaleRow['note'] ?? '') === 'Changed',
        "create {$feedCreateStatus}, patch {$feedPatchStatus}, stale {$feedStaleStatus} "
            . json_encode($feedStale, JSON_UNESCAPED_SLASHES) . ', row ' . json_encode($feedAfterStaleRow),
    );
    [$shareFeedStatus, $shareFeed] = $http('manager', 'POST', '/api.php?resource=share&farm=1', [
        'expires_days' => 30, 'label' => 'Feed share ' . $suffix,
    ], $write);
    $shareFeedToken = (string) ($shareFeed['token'] ?? '');
    $sharedFeedRead = $http('sharefeed', 'GET', '/api.php?resource=feed-stock&farm=1&share=' . rawurlencode($shareFeedToken));
    $sharedFeedWrite = $http('sharefeed', 'POST', '/api.php?resource=feed-stock&farm=1&share=' . rawurlencode($shareFeedToken), [
        'name' => 'Shared feed ' . $suffix,
    ], $write);
    $check(
        'share links cannot read or write feed stock',
        $shareFeedStatus === 201 && $shareFeedToken !== ''
            && $sharedFeedRead[0] === 403 && ($sharedFeedRead[1]['code'] ?? '') === 'forbidden_role'
            && $sharedFeedWrite[0] === 403,
        "share {$shareFeedStatus}, read {$sharedFeedRead[0]} " . json_encode($sharedFeedRead[1], JSON_UNESCAPED_SLASHES)
            . ", write {$sharedFeedWrite[0]} " . json_encode($sharedFeedWrite[1], JSON_UNESCAPED_SLASHES),
    );
    [$feedReadTokenStatus, $feedReadTokenData] = $http('manager', 'POST', '/api.php?resource=api-tokens&farm=1', [
        'label' => 'Feed read ' . $suffix, 'scope' => 'read',
    ], $write);
    [$feedWriteTokenStatus, $feedWriteTokenData] = $http('manager', 'POST', '/api.php?resource=api-tokens&farm=1', [
        'label' => 'Feed write ' . $suffix, 'scope' => 'write',
    ], $write);
    $feedReadHeaders = ['Authorization' => 'Bearer ' . (string) ($feedReadTokenData['token'] ?? ''), 'X-Farm-Request' => '1'];
    $feedWriteHeaders = ['Authorization' => 'Bearer ' . (string) ($feedWriteTokenData['token'] ?? ''), 'X-Farm-Request' => '1'];
    [$feedTokenReadStatus, $feedTokenRead] = $http('feedreadtoken', 'GET', '/api.php?resource=feed-stock&farm=1', null, $feedReadHeaders);
    [$feedTokenReadPost] = $http('feedreadtoken', 'POST', '/api.php?resource=feed-stock&farm=1', [
        'name' => 'Read token feed ' . $suffix,
    ], $feedReadHeaders);
    [$feedTokenReadPatch] = $http('feedreadtoken', 'PATCH', '/api.php?resource=feed-stock&farm=1&id=' . $feedId, [
        'quantity' => 9, 'base_version' => $feedAfterPatchVersion,
    ], $feedReadHeaders);
    [$feedTokenReadDelete] = $http('feedreadtoken', 'DELETE', '/api.php?resource=feed-stock&farm=1&id=' . $feedId, null, $feedReadHeaders);
    [$feedTokenWriteReadStatus] = $http('feedwritetoken', 'GET', '/api.php?resource=feed-stock&farm=1', null, $feedWriteHeaders);
    [$feedTokenWriteCreateStatus, $feedTokenWriteCreate] = $http('feedwritetoken', 'POST', '/api.php?resource=feed-stock&farm=1', [
        'name' => 'Write token feed ' . $suffix, 'feed_type' => 'Grain', 'quantity' => 4, 'unit' => 'kg',
    ], $feedWriteHeaders);
    $writeFeedId = (int) ($feedTokenWriteCreate['id'] ?? 0);
    $writeFeedVersion = (int) ($feedTokenWriteCreate['version'] ?? 0);
    [$feedTokenWritePatchStatus, $feedTokenWritePatch] = $http('feedwritetoken', 'PATCH', '/api.php?resource=feed-stock&farm=1&id=' . $writeFeedId, [
        'quantity' => 5, 'base_version' => $writeFeedVersion,
    ], $feedWriteHeaders);
    [$feedTokenWriteDeleteStatus] = $http('feedwritetoken', 'DELETE', '/api.php?resource=feed-stock&farm=1&id=' . $writeFeedId, null, $feedWriteHeaders);
    $check(
        'feed stock API tokens allow read only for a read token and read/write for a write token',
        $feedReadTokenStatus === 201 && $feedWriteTokenStatus === 201
            && $feedTokenReadStatus === 200 && is_array($feedTokenRead)
            && $feedTokenReadPost === 403 && $feedTokenReadPatch === 403 && $feedTokenReadDelete === 403
            && $feedTokenWriteReadStatus === 200
            && $feedTokenWriteCreateStatus === 201 && $writeFeedId > 0
            && $feedTokenWritePatchStatus === 200 && (float) ($feedTokenWritePatch['quantity'] ?? 0) === 5.0
            && $feedTokenWriteDeleteStatus === 204,
        "tokens {$feedReadTokenStatus}/{$feedWriteTokenStatus}, read {$feedTokenReadStatus}, "
            . "read writes {$feedTokenReadPost}/{$feedTokenReadPatch}/{$feedTokenReadDelete}, "
            . "write read/create/patch/delete {$feedTokenWriteReadStatus}/{$feedTokenWriteCreateStatus}/{$feedTokenWritePatchStatus}/{$feedTokenWriteDeleteStatus}",
    );
    $http('manager', 'DELETE', '/api.php?resource=api-tokens&farm=1&id=' . (int) ($feedReadTokenData['id'] ?? 0), null, $write);
    $http('manager', 'DELETE', '/api.php?resource=api-tokens&farm=1&id=' . (int) ($feedWriteTokenData['id'] ?? 0), null, $write);
    $http('manager', 'DELETE', '/api.php?resource=feed-stock&farm=1&id=' . $feedId, null, $write);

    /* ------------------------------- webhooks ------------------------------- */
    [$hookStatus, $hook] = $http('manager', 'POST', '/api.php?resource=webhooks&farm=1', [
        'label' => 'Extras hook', 'url' => 'http://127.0.0.1:9/hook',
    ], $write);
    $hookId = (int) ($hook['id'] ?? 0);
    [$hookPauseStatus, $hookPaused] = $http('manager', 'PATCH', '/api.php?resource=webhooks&farm=1&id=' . $hookId, ['active' => false], $write);
    [$hookListStatus, $hookList] = $http('manager', 'GET', '/api.php?resource=webhooks&farm=1');
    $hookDeleteStatus = $http('manager', 'DELETE', '/api.php?resource=webhooks&farm=1&id=' . $hookId, null, $write)[0];
    $check(
        'a webhook can be added, paused, listed and deleted',
        $hookStatus === 201 && $hookId > 0 && ($hook['secret'] ?? '') !== ''
            && $hookPauseStatus === 200 && ($hookPaused['active'] ?? true) === false
            && $hookListStatus === 200 && count(is_array($hookList) ? $hookList : []) >= 1
            && $hookDeleteStatus === 204,
        "create {$hookStatus}, pause {$hookPauseStatus}, list {$hookListStatus}, delete {$hookDeleteStatus}",
    );

    /* ---------------------- backup safety and notifications ----------------- */
    [$featureStatus] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Extras paddock ' . $suffix, 'category' => 'pasture',
        'points' => [[-37.62, 144.78], [-37.62, 144.781], [-37.621, 144.781], [-37.621, 144.78]],
    ], $write);
    $files = glob($backupDir . '/farm-1-*.json') ?: [];
    $newest = $files ? $files[count($files) - 1] : '';
    $rawBackup = $newest !== '' ? (string) file_get_contents($newest) : '';
    [$verifyStatus, $verify] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', ['verify' => true], $write);
    $check(
        'an automatic backup is encrypted and can be verified',
        $featureStatus === 201 && $rawBackup !== '' && str_starts_with($rawBackup, 'FARMENC1:')
            && $verifyStatus === 200 && ($verify['ok'] ?? false) === true
            && (int) ($verify['summary']['features'] ?? 0) >= 1,
        "feature {$featureStatus}, encrypted " . (str_starts_with($rawBackup, 'FARMENC1:') ? 'yes' : 'no') . ", verify " . json_encode($verify),
    );
    if (!is_dir($tempRoot . '/backups')) {
        mkdir($tempRoot . '/backups', 0777, true);
    }
    file_put_contents($tempRoot . '/backups/farm-legacy-' . $suffix . '.json', '{}');
    [$legacyListStatus, $legacyList] = $http('manager', 'GET', '/api.php?resource=backup&list=1&farm=1');
    [$legacyMoveStatus, $legacyMove] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', ['move_legacy' => true, 'confirm' => true], $write);
    $check(
        'old public backup files are reported and move to the private folder',
        $legacyListStatus === 200 && (int) ($legacyList['automatic']['legacy_files'] ?? 0) >= 1
            && $legacyMoveStatus === 200 && (int) ($legacyMove['moved'] ?? 0) >= 1
            && is_file($backupDir . '/legacy/farm-legacy-' . $suffix . '.json'),
        "list " . json_encode($legacyList['automatic'] ?? null) . ", move {$legacyMoveStatus} " . json_encode($legacyMove),
    );
    [$notifyStatus, $notify] = $http('manager', 'GET', '/api.php?resource=notifications&farm=1');
    [$notifySendStatus] = $http('manager', 'POST', '/api.php?resource=notifications&farm=1', ['force' => true], $write);
    $check(
        'notification status reports settings and a send needs a channel',
        $notifyStatus === 200 && ($notify['configured'] ?? true) === false && is_array($notify['digest'] ?? null)
            && $notifySendStatus === 400,
        "status {$notifyStatus}, body " . json_encode($notify) . ", send {$notifySendStatus}",
    );

    /* --------------------- archived farm export and delete ------------------ */
    $archiveName = 'Extras archive ' . $suffix;
    [$farmCreateStatus, $farmNew] = $http('manager', 'POST', '/api.php?resource=farms&farm=1', ['name' => $archiveName], $write);
    $farmNewId = (int) ($farmNew['id'] ?? 0);
    [, $farmArchived] = $http('manager', 'PATCH', '/api.php?resource=farms&farm=1&id=' . $farmNewId, [
        'archived' => true, 'confirm_name' => $archiveName, 'base_version' => (int) ($farmNew['version'] ?? 1),
    ], $write);
    [$exportStatus, $exportData] = $http('manager', 'GET', '/api.php?resource=farms&farm=1&export=1&id=' . $farmNewId);
    [$badDeleteStatus] = $http('manager', 'DELETE', '/api.php?resource=farms&farm=1&id=' . $farmNewId, ['confirm_name' => 'Wrong'], $write);
    [$deleteStatus] = $http('manager', 'DELETE', '/api.php?resource=farms&farm=1&id=' . $farmNewId, ['confirm_name' => $archiveName], $write);
    $check(
        'an archived farm exports as JSON and deletes only with its typed name',
        $farmCreateStatus === 201 && ($farmArchived['archived'] ?? false) === true
            && $exportStatus === 200 && ($exportData['format'] ?? '') === 'farm-map-backup'
            && ($exportData['farm']['name'] ?? '') === $archiveName
            && $badDeleteStatus === 400 && $deleteStatus === 200 && ($exportData['farm']['archived_at'] ?? null) !== null,
        "create {$farmCreateStatus}, archive " . json_encode($farmArchived['archived'] ?? null) . ", export {$exportStatus}, bad delete {$badDeleteStatus}, delete {$deleteStatus}",
    );

    /* ------------------------------- edit locks ------------------------------ */
    [$editorLogin] = $login('editor', 'editor', 'editor-pass');
    [$lockStatus, $lock] = $http('manager', 'POST', '/api.php?resource=edit-locks&farm=1', ['feature_id' => $paddockId], $write);
    [$lockedEditStatus, $lockedEdit] = $http('editor', 'PATCH', '/api.php?resource=features&farm=1&id=' . $paddockId, ['notes' => 'Locked edit'], $write);
    [$forcedUnlockStatus] = $http('editor', 'DELETE', '/api.php?resource=edit-locks&farm=1&id=' . $paddockId, ['feature_id' => $paddockId, 'force' => true], $write);
    [$otherUnlockStatus] = $http('editor', 'DELETE', '/api.php?resource=edit-locks&farm=1&id=' . $paddockId, ['feature_id' => $paddockId], $write);
    [$unlockStatus, $unlock] = $http('manager', 'DELETE', '/api.php?resource=edit-locks&farm=1&id=' . $paddockId, ['feature_id' => $paddockId], $write);
    [$editorLockStatus, $editorLock] = $http('editor', 'POST', '/api.php?resource=edit-locks&farm=1', ['feature_id' => $paddockId], $write);
    [$editorPadStatus, $editorPad] = $http('editor', 'PATCH', '/api.php?resource=features&farm=1&id=' . $paddockId, ['notes' => 'My locked edit'], $write);
    [$editorUnlockStatus] = $http('editor', 'DELETE', '/api.php?resource=edit-locks&farm=1&id=' . $paddockId, ['feature_id' => $paddockId], $write);
    $check(
        'an edit lock stops other users, allows its owner and unlocks by owner or manager',
        $editorLogin === 200 && $lockStatus === 201 && ($lock['mine'] ?? false) === true
            && $lockedEditStatus === 409 && ($lockedEdit['code'] ?? '') === 'edit_locked'
            && $forcedUnlockStatus === 403 && $otherUnlockStatus === 403
            && $unlockStatus === 200 && ($unlock['released'] ?? false) === true
            && $editorLockStatus === 201 && ($editorLock['mine'] ?? false) === true
            && $editorPadStatus === 200 && $editorUnlockStatus === 200,
        "lock {$lockStatus}, locked edit {$lockedEditStatus}, forced {$forcedUnlockStatus}, other {$otherUnlockStatus}, unlock {$unlockStatus}, editor lock {$editorLockStatus}, editor edit {$editorPadStatus}",
    );

    /* ------------------------------ plant settings --------------------------- */
    $plantName = 'Blueberry ' . $suffix;
    $plantImage = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
    [$plantCreateStatus, $plantCreated] = $http('manager', 'POST', '/api.php?resource=plant-types&farm=1', [
        'name' => $plantName, 'sub_species' => 'Bluecrop', 'group_name' => 'Fruit', 'growing_season' => 'Spring to summer',
        'regions' => 'Temperate, Cool, Tropical', 'soil_types' => 'Sandy loam, Peat',
        'soil_ph_min' => 4.5, 'soil_ph_max' => 5.5, 'water_needs' => 'Medium', 'sun_needs' => 'Full sun',
        'spacing_cm' => 120, 'row_spacing_cm' => 200, 'days_to_harvest' => 90,
        'cut_and_come_again' => true, 'harvest_interval_days' => 12,
        'companions' => 'Clover', 'avoid_plants' => 'Lawn grass', 'notes' => 'Needs acid soil',
        'mature_height_m' => 1.8, 'years_to_fruit' => 3, 'years_to_maturity' => 6, 'lifespan_years' => 30,
        'image_url' => $plantImage,
    ], $write);
    $plantId = (int) ($plantCreated['id'] ?? 0);
    [$plantListStatus, $plantList] = $http('manager', 'GET', '/api.php?resource=plant-types&farm=1');
    $foundPlant = null;
    foreach (is_array($plantList) ? $plantList : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $plantId) { $foundPlant = $row; break; }
    }
    [$plantDupStatus, $plantDup] = $http('manager', 'POST', '/api.php?resource=plant-types&farm=1', ['name' => strtoupper($plantName)], $write);
    [$plantPhStatus] = $http('manager', 'POST', '/api.php?resource=plant-types&farm=1', ['name' => 'Bad pH ' . $suffix, 'soil_ph_min' => 7, 'soil_ph_max' => 5], $write);
    [$plantSunStatus] = $http('manager', 'POST', '/api.php?resource=plant-types&farm=1', ['name' => 'Bad sun ' . $suffix, 'sun_needs' => 'Moonlight'], $write);
    [$plantImageStatus] = $http('manager', 'POST', '/api.php?resource=plant-types&farm=1', ['name' => 'Bad image ' . $suffix, 'image_url' => 'not-an-image'], $write);
    [$plantHeightStatus] = $http('manager', 'POST', '/api.php?resource=plant-types&farm=1', ['name' => 'Bad height ' . $suffix, 'mature_height_m' => 200], $write);
    [$plantIntervalStatus] = $http('manager', 'POST', '/api.php?resource=plant-types&farm=1', ['name' => 'Bad pick days ' . $suffix, 'harvest_interval_days' => 400], $write);
    [$plantCutDaysStatus] = $http('manager', 'POST', '/api.php?resource=plant-types&farm=1', ['name' => 'Bad cut days ' . $suffix, 'cut_and_come_again' => true], $write);
    $check(
        'plant settings add and validate a plant with sub species, season, regions, soil pH, water, shade, spacing, tree size and image',
        $plantCreateStatus === 201 && is_array($foundPlant)
            && str_starts_with((string) ($foundPlant['image_url'] ?? ''), 'data:image/jpeg;base64,')
            && $plantImageStatus === 400
            && ($foundPlant['sub_species'] ?? '') === 'Bluecrop'
            && ($foundPlant['regions'] ?? '') === 'Temperate, Cool, Tropical'
            && (float) ($foundPlant['soil_ph_min'] ?? 0) === 4.5 && (float) ($foundPlant['soil_ph_max'] ?? 0) === 5.5
            && ($foundPlant['water_needs'] ?? '') === 'Medium' && ($foundPlant['sun_needs'] ?? '') === 'Full sun'
            && (int) ($foundPlant['spacing_cm'] ?? 0) === 120 && (int) ($foundPlant['row_spacing_cm'] ?? 0) === 200
            && (float) ($foundPlant['mature_height_m'] ?? 0) === 1.8 && (int) ($foundPlant['years_to_fruit'] ?? 0) === 3
            && (int) ($foundPlant['years_to_maturity'] ?? 0) === 6 && (int) ($foundPlant['lifespan_years'] ?? 0) === 30
            && ($foundPlant['cut_and_come_again'] ?? null) === true
            && (int) ($foundPlant['harvest_interval_days'] ?? 0) === 12
            && $plantHeightStatus === 400 && $plantIntervalStatus === 400 && $plantCutDaysStatus === 400
            && ($foundPlant['companions'] ?? '') === 'Clover' && $plantListStatus === 200
            && $plantDupStatus === 400 && $plantPhStatus === 400 && $plantSunStatus === 400,
        "create {$plantCreateStatus}, list {$plantListStatus}, dup {$plantDupStatus}, pH {$plantPhStatus}, sun {$plantSunStatus}, image {$plantImageStatus}, height {$plantHeightStatus}, pick days {$plantIntervalStatus}, cut days {$plantCutDaysStatus}",
    );
    [$plantPatchStatus, $plantPatched] = $http('manager', 'PATCH', '/api.php?resource=plant-types&farm=1&id=' . $plantId, [
        'sub_species' => 'Bluecrop Improved', 'companions' => 'clover, Basil, clover', 'water_needs' => 'High', 'spacing_cm' => 100,
        'years_to_fruit' => 2, 'lifespan_years' => 35,
        'cut_and_come_again' => false, 'harvest_interval_days' => 20,
        'base_version' => (int) ($plantCreated['version'] ?? 1),
    ], $write);
    [$plantCopyStatus, $plantCopy] = $http('manager', 'POST', '/api.php?resource=plant-types&farm=1', [
        'name' => $plantName . ' copy', 'sub_species' => $plantPatched['sub_species'] ?? '',
        'group_name' => $plantPatched['group_name'] ?? 'Fruit', 'companions' => $plantPatched['companions'] ?? '',
    ], $write);
    [$plantStaleStatus, $plantStale] = $http('manager', 'PATCH', '/api.php?resource=plant-types&farm=1&id=' . $plantId, [
        'notes' => 'Stale edit', 'base_version' => 1,
    ], $write);
    $check(
        'plant settings edit sub species manually, copy a plant and reject a stale version',
        $plantPatchStatus === 200 && ($plantPatched['sub_species'] ?? '') === 'Bluecrop Improved'
            && ($plantPatched['companions'] ?? '') === 'clover, Basil'
            && $plantCopyStatus === 201 && ($plantCopy['name'] ?? '') === $plantName . ' copy'
            && ($plantCopy['sub_species'] ?? '') === 'Bluecrop Improved'
            && ($plantPatched['water_needs'] ?? '') === 'High' && (int) ($plantPatched['spacing_cm'] ?? 0) === 100
            && (int) ($plantPatched['years_to_fruit'] ?? 0) === 2 && (int) ($plantPatched['lifespan_years'] ?? 0) === 35
            && ($plantPatched['cut_and_come_again'] ?? null) === false
            && (int) ($plantPatched['harvest_interval_days'] ?? 0) === 20
            && (int) ($plantPatched['version'] ?? 0) === 2
            && $plantStaleStatus === 409 && ($plantStale['code'] ?? '') === 'stale_version',
        "patch {$plantPatchStatus}, stale {$plantStaleStatus}",
    );

    /* --------------------------- plant groups -------------------------------- */
    $groupName = 'Berry group ' . $suffix;
    $renamedGroup = 'Small fruit ' . $suffix;
    [$groupCreateStatus, $groupCreated] = $http('manager', 'POST', '/api.php?resource=plant-groups&farm=1', [
        'name' => $groupName,
    ], $write);
    $groupId = (int) ($groupCreated['id'] ?? 0);
    [$groupDupStatus] = $http('manager', 'POST', '/api.php?resource=plant-groups&farm=1', ['name' => strtoupper($groupName)], $write);
    [$groupAssignStatus, $groupAssignedPlant] = $http('manager', 'PATCH', '/api.php?resource=plant-types&farm=1&id=' . $plantId, [
        'group_name' => $groupName, 'base_version' => (int) ($plantPatched['version'] ?? 2),
    ], $write);
    [$groupRenameStatus, $groupRenamed] = $http('manager', 'PATCH', '/api.php?resource=plant-groups&farm=1&id=' . $groupId, [
        'name' => $renamedGroup, 'base_version' => 1,
    ], $write);
    [, $plantsAfterGroupRename] = $http('manager', 'GET', '/api.php?resource=plant-types&farm=1');
    $plantAfterGroupRename = null;
    foreach (is_array($plantsAfterGroupRename) ? $plantsAfterGroupRename : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $plantId) { $plantAfterGroupRename = $row; break; }
    }
    [$groupDeleteStatus] = $http('manager', 'DELETE', '/api.php?resource=plant-groups&farm=1&id=' . $groupId, [], $write);
    [, $groupsAfterDelete] = $http('manager', 'GET', '/api.php?resource=plant-groups&farm=1');
    $groupStillThere = false;
    foreach (is_array($groupsAfterDelete) ? $groupsAfterDelete : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $groupId) { $groupStillThere = true; break; }
    }
    [, $plantsAfterGroupDelete] = $http('manager', 'GET', '/api.php?resource=plant-types&farm=1');
    $plantAfterGroupDelete = null;
    foreach (is_array($plantsAfterGroupDelete) ? $plantsAfterGroupDelete : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $plantId) { $plantAfterGroupDelete = $row; break; }
    }
    $check(
        'plant groups can be added, renamed and deleted, and a group rename moves its plants',
        $groupCreateStatus === 201 && $groupId > 0 && ($groupCreated['name'] ?? '') === $groupName
            && $groupDupStatus === 400
            && $groupAssignStatus === 200 && ($groupAssignedPlant['group_name'] ?? '') === $groupName
            && $groupRenameStatus === 200 && ($groupRenamed['name'] ?? '') === $renamedGroup
            && is_array($plantAfterGroupRename) && ($plantAfterGroupRename['group_name'] ?? '') === $renamedGroup
            && $groupDeleteStatus === 204 && !$groupStillThere
            && is_array($plantAfterGroupDelete) && ($plantAfterGroupDelete['group_name'] ?? '') === 'Other',
        "create {$groupCreateStatus}, dup {$groupDupStatus}, assign {$groupAssignStatus}, rename {$groupRenameStatus}, delete {$groupDeleteStatus}, plant " . json_encode($plantAfterGroupDelete),
    );
    $backupGroupName = 'Backup group ' . $suffix;
    [$backupGroupCreateStatus, $backupGroupCreated] = $http('manager', 'POST', '/api.php?resource=plant-groups&farm=1', [
        'name' => $backupGroupName,
    ], $write);
    $backupGroupId = (int) ($backupGroupCreated['id'] ?? 0);

    /* ------------------- plant access and manager approval ------------------ */
    $plantReaders = [];
    foreach (['manager', 'editor', 'viewer', 'plant-editor'] as $who) {
        [$readerStatus, $readerRows] = $http($who, 'GET', '/api.php?resource=plant-types&farm=1');
        $plantReaders[$who] = $readerStatus === 200 && is_array($readerRows);
    }
    [$editorPlantWriteStatus, $editorPlantWrite] = $http('editor', 'POST', '/api.php?resource=plant-types&farm=1', [
        'name' => 'Editor no plant ' . $suffix,
    ], $write);
    [, $groupReaderRows] = $http('viewer', 'GET', '/api.php?resource=plant-groups&farm=1');
    [$editorGroupWriteStatus] = $http('editor', 'POST', '/api.php?resource=plant-groups&farm=1', ['name' => 'No access ' . $suffix], $write);
    [$pendingGroupStatus, $pendingGroup] = $http('plant-editor', 'POST', '/api.php?resource=plant-groups&farm=1', [
        'name' => 'Pending group ' . $suffix,
    ], $write);
    $pendingGroupChangeId = (int) ($pendingGroup['change']['id'] ?? 0);
    [$pendingGroupApproveStatus, $pendingGroupApproved] = $http('manager', 'POST', '/api.php?resource=plant-type-changes&farm=1&id=' . $pendingGroupChangeId, [
        'decision' => 'approve',
    ], $write);
    $pendingGroupId = (int) ($pendingGroupApproved['group']['id'] ?? 0);
    [$pendingGroupDeleteStatus, $pendingGroupDelete] = $http('plant-editor', 'DELETE', '/api.php?resource=plant-groups&farm=1&id=' . $pendingGroupId, [], $write);
    [$pendingGroupDeleteApproveStatus] = $http('manager', 'POST', '/api.php?resource=plant-type-changes&farm=1&id=' . (int) ($pendingGroupDelete['change']['id'] ?? 0), [
        'decision' => 'approve',
    ], $write);
    [, $groupsAfterPendingApprove] = $http('manager', 'GET', '/api.php?resource=plant-groups&farm=1');
    $pendingGroupGone = true;
    foreach (is_array($groupsAfterPendingApprove) ? $groupsAfterPendingApprove : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $pendingGroupId) { $pendingGroupGone = false; break; }
    }
    [, , , $plantEditorAuthHeaders] = $http('plant-editor', 'GET', '/api.php?resource=auth&farm=1');
    [, , , $editorAuthHeaders] = $http('editor', 'GET', '/api.php?resource=auth&farm=1');
    $check(
        'all signed-in roles read plant information and groups, and a user without the plant option cannot write',
        $plantReaders === ['manager' => true, 'editor' => true, 'viewer' => true, 'plant-editor' => true]
            && is_array($groupReaderRows) && $groupReaderRows !== []
            && $editorPlantWriteStatus === 403 && $editorGroupWriteStatus === 403
            && $pendingGroupStatus === 202 && ($pendingGroup['change']['action'] ?? '') === 'group-create'
            && $pendingGroupApproveStatus === 200 && $pendingGroupId > 0
            && $pendingGroupDeleteStatus === 202 && ($pendingGroupDelete['change']['action'] ?? '') === 'group-delete'
            && $pendingGroupDeleteApproveStatus === 200 && $pendingGroupGone
            && preg_match('/^X-Farm-User-Plants:\s*1\s*$/mi', $plantEditorAuthHeaders) === 1
            && preg_match('/^X-Farm-User-Plants:\s*0\s*$/mi', $editorAuthHeaders) === 1,
        'readers ' . json_encode($plantReaders) . ", editor write {$editorPlantWriteStatus} " . json_encode($editorPlantWrite),
    );
    $pendingName = 'Pending herb ' . $suffix;
    [$pendingCreateStatus, $pendingCreate] = $http('plant-editor', 'POST', '/api.php?resource=plant-types&farm=1', [
        'name' => $pendingName, 'group_name' => 'Herbs', 'water_needs' => 'Medium', 'sun_needs' => 'Part shade',
    ], $write);
    $pendingCreateId = (int) ($pendingCreate['change']['id'] ?? 0);
    $pendingCreateInList = false;
    [, $plantsWhilePending] = $http('manager', 'GET', '/api.php?resource=plant-types&farm=1');
    foreach (is_array($plantsWhilePending) ? $plantsWhilePending : [] as $row) {
        if (($row['name'] ?? '') === $pendingName) { $pendingCreateInList = true; break; }
    }
    [$changeListStatus, $changeList] = $http('manager', 'GET', '/api.php?resource=plant-type-changes&farm=1');
    $pendingListed = false;
    foreach (is_array($changeList) ? $changeList : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $pendingCreateId) { $pendingListed = true; break; }
    }
    [$changeDeniedStatus] = $http('plant-editor', 'GET', '/api.php?resource=plant-type-changes&farm=1');
    [$pendingCreateApproveStatus, $pendingCreateApproved] = $http('manager', 'POST', '/api.php?resource=plant-type-changes&farm=1&id=' . $pendingCreateId, [
        'decision' => 'approve',
    ], $write);
    [, $plantsAfterApprove] = $http('manager', 'GET', '/api.php?resource=plant-types&farm=1');
    $approvedPlant = null;
    foreach (is_array($plantsAfterApprove) ? $plantsAfterApprove : [] as $row) {
        if (($row['name'] ?? '') === $pendingName) { $approvedPlant = $row; break; }
    }
    $check(
        'a non-manager with the plant option sends a change that waits for manager approval, then applies',
        $pendingCreateStatus === 202 && ($pendingCreate['pending'] ?? false) === true
            && $pendingCreateId > 0 && ($pendingCreate['change']['submitted_by'] ?? '') === 'Plant Editor'
            && ($pendingCreate['change']['action'] ?? '') === 'create'
            && !$pendingCreateInList && $changeListStatus === 200 && $pendingListed
            && $changeDeniedStatus === 403
            && $pendingCreateApproveStatus === 200 && ($pendingCreateApproved['approved'] ?? false) === true
            && is_array($approvedPlant) && ($approvedPlant['group_name'] ?? '') === 'Herbs'
            && (int) ($approvedPlant['version'] ?? 0) === 1,
        "create {$pendingCreateStatus}, list {$changeListStatus}, listed " . ($pendingListed ? 'yes' : 'no')
            . ", denied {$changeDeniedStatus}, approve {$pendingCreateApproveStatus}, plant " . json_encode($approvedPlant),
    );
    $pendingPlantId = (int) ($approvedPlant['id'] ?? 0);
    [$pendingPatchStatus, $pendingPatch] = $http('plant-editor', 'PATCH', '/api.php?resource=plant-types&farm=1&id=' . $pendingPlantId, [
        'notes' => 'Pending note', 'water_needs' => 'High', 'base_version' => 1,
    ], $write);
    $pendingPatchId = (int) ($pendingPatch['change']['id'] ?? 0);
    [$pendingStaleStatus, $pendingStale] = $http('plant-editor', 'PATCH', '/api.php?resource=plant-types&farm=1&id=' . $pendingPlantId, [
        'notes' => 'Stale pending note', 'base_version' => 99,
    ], $write);
    [$pendingRejectStatus, $pendingRejected] = $http('manager', 'POST', '/api.php?resource=plant-type-changes&farm=1&id=' . $pendingPatchId, [
        'decision' => 'reject',
    ], $write);
    [, $plantAfterRejectList] = $http('manager', 'GET', '/api.php?resource=plant-types&farm=1');
    $plantAfterReject = null;
    foreach (is_array($plantAfterRejectList) ? $plantAfterRejectList : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $pendingPlantId) { $plantAfterReject = $row; break; }
    }
    $check(
        'a pending plant edit can be rejected and a stale pending edit is refused',
        $pendingPatchStatus === 202 && $pendingPatchId > 0 && ($pendingPatch['change']['action'] ?? '') === 'update'
            && ($pendingPatch['change']['base_version'] ?? 0) === 1
            && $pendingStaleStatus === 409 && ($pendingStale['code'] ?? '') === 'stale_version'
            && $pendingRejectStatus === 200 && ($pendingRejected['rejected'] ?? false) === true
            && is_array($plantAfterReject) && ($plantAfterReject['notes'] ?? '') === ''
            && ($plantAfterReject['water_needs'] ?? '') === 'Medium' && (int) ($plantAfterReject['version'] ?? 0) === 1,
        "patch {$pendingPatchStatus}, stale {$pendingStaleStatus}, reject {$pendingRejectStatus}, plant " . json_encode($plantAfterReject),
    );
    [$pendingDeleteStatus, $pendingDelete] = $http('plant-editor', 'DELETE', '/api.php?resource=plant-types&farm=1&id=' . $pendingPlantId, [], $write);
    $pendingDeleteId = (int) ($pendingDelete['change']['id'] ?? 0);
    [$pendingDeleteApproveStatus, $pendingDeleteApproved] = $http('manager', 'POST', '/api.php?resource=plant-type-changes&farm=1&id=' . $pendingDeleteId, [
        'decision' => 'approve',
    ], $write);
    [, $plantsAfterDeleteApprove] = $http('manager', 'GET', '/api.php?resource=plant-types&farm=1');
    $deletedPlantStillThere = false;
    foreach (is_array($plantsAfterDeleteApprove) ? $plantsAfterDeleteApprove : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $pendingPlantId) { $deletedPlantStillThere = true; break; }
    }
    [, $changesAfterApprove] = $http('manager', 'GET', '/api.php?resource=plant-type-changes&farm=1');
    $check(
        'a pending plant delete applies after manager approval and leaves the queue empty',
        $pendingDeleteStatus === 202 && ($pendingDelete['change']['action'] ?? '') === 'delete'
            && $pendingDeleteApproveStatus === 200 && ($pendingDeleteApproved['approved'] ?? false) === true
            && !$deletedPlantStillThere && is_array($changesAfterApprove) && count($changesAfterApprove) === 0,
        "delete {$pendingDeleteStatus}, approve {$pendingDeleteApproveStatus}, still there " . ($deletedPlantStillThere ? 'yes' : 'no')
            . ', queue ' . json_encode($changesAfterApprove),
    );

    /* ------------------- edit lock guards divide and merge ------------------- */
    [, $mergePartner] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Merge lock partner ' . $suffix, 'category' => 'pasture',
        'points' => [[-37.617, 144.77], [-37.617, 144.771], [-37.618, 144.771], [-37.618, 144.77]],
    ], $write);
    $mergePartnerId = (int) ($mergePartner['id'] ?? 0);
    [$editorLock2Status, $editorLock2] = $http('editor', 'POST', '/api.php?resource=edit-locks&farm=1', ['feature_id' => $paddockId], $write);
    [$divideLockedStatus, $divideLocked] = $http('manager', 'POST', '/api.php?resource=divide&farm=1', [
        'feature_id' => $paddockId,
        'pieces' => [['name' => 'Part A', 'category' => 'pasture'], ['name' => 'Part B', 'category' => 'pasture']],
    ], $write);
    [$mergeLockedStatus, $mergeLocked] = $http('manager', 'POST', '/api.php?resource=merge&farm=1', [
        'feature_ids' => [$paddockId, $mergePartnerId], 'name' => 'Locked merge',
    ], $write);
    [$editorUnlock2Status] = $http('editor', 'DELETE', '/api.php?resource=edit-locks&farm=1&id=' . $paddockId, ['feature_id' => $paddockId], $write);
    $check(
        'an edit lock blocks divide and merge by another user before shape work starts',
        $editorLock2Status === 201 && ($editorLock2['mine'] ?? false) === true
            && $divideLockedStatus === 409 && ($divideLocked['code'] ?? '') === 'edit_locked'
            && $mergeLockedStatus === 409 && ($mergeLocked['code'] ?? '') === 'edit_locked'
            && $editorUnlock2Status === 200,
        "lock {$editorLock2Status}, divide {$divideLockedStatus} " . ($divideLocked['code'] ?? '') . ", merge {$mergeLockedStatus} " . ($mergeLocked['code'] ?? '') . ", unlock {$editorUnlock2Status}",
    );

    /* -------------------- stale edit locks leave meta ----------------------- */
    $lockMetaKey = 'edit_locks:1';
    $staleLock = json_encode([[
        'feature_id' => $paddockId, 'owner' => 'Ghost User', 'name' => 'Extras move paddock ' . $suffix,
        'locked_at' => time() - 200, 'expires_at' => time() - 60,
    ]], JSON_UNESCAPED_SLASHES);
    $setLockMeta = $pdo->prepare("INSERT INTO `{$prefix}meta` (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
    $getLockMeta = $pdo->prepare("SELECT value FROM `{$prefix}meta` WHERE name = ?");
    $setLockMeta->execute([$lockMetaKey, $staleLock]);
    [$staleListStatus, $staleList] = $http('manager', 'GET', '/api.php?resource=edit-locks&farm=1');
    $getLockMeta->execute([$lockMetaKey]);
    $lockMetaAfterRead = $getLockMeta->fetchColumn();
    $staleInList = false;
    foreach (is_array($staleList) ? $staleList : [] as $row) {
        if ((int) ($row['feature_id'] ?? 0) === $paddockId) { $staleInList = true; break; }
    }
    $setLockMeta->execute([$lockMetaKey, $staleLock]);
    [$staleSaveStatus, $staleSaved] = $http('manager', 'PATCH', '/api.php?resource=features&farm=1&id=' . $paddockId, ['notes' => 'Saved past an expired lock'], $write);
    $getLockMeta->execute([$lockMetaKey]);
    $lockMetaAfterSave = $getLockMeta->fetchColumn();
    $check(
        'expired edit locks are deleted from meta and do not block a save',
        $staleListStatus === 200 && !$staleInList && $lockMetaAfterRead === false
            && $staleSaveStatus === 200 && ($staleSaved['notes'] ?? '') === 'Saved past an expired lock'
            && $lockMetaAfterSave === false,
        "list {$staleListStatus}, in list " . ($staleInList ? 'yes' : 'no') . ", meta after read " . json_encode($lockMetaAfterRead)
            . ", save {$staleSaveStatus}, meta after save " . json_encode($lockMetaAfterSave),
    );

    /* -------------------- backup restore keeps parent links ----------------- */
    [$bPlantStatus, $bPlant] = $http('manager', 'POST', '/api.php?resource=garden-plantings&farm=1', [
        'feature_id' => $paddockId, 'crop_type' => 'Basil', 'variety' => 'Genovese', 'quantity' => 3,
        'planted_on' => $today, 'status' => 'planted',
    ], $write);
    [$bZoneStatus, $bZone] = $http('manager', 'POST', '/api.php?resource=irrigation-zones&farm=1', [
        'name' => 'Backup soak ' . $suffix, 'feature_id' => $paddockId, 'water_asset_id' => $paddockId,
        'irrigation_type' => 'Drip', 'emitter_rate_lph' => 2, 'run_minutes' => 20, 'interval_days' => 3, 'start_time' => '07:00',
    ], $write);
    [$queuedForRestoreStatus] = $http('plant-editor', 'PATCH', '/api.php?resource=plant-types&farm=1&id=' . $plantId, [
        'notes' => 'Pending before restore', 'base_version' => (int) ($plantAfterGroupDelete['version'] ?? 2),
    ], $write);
    [$bHarvestStatus, $bHarvest] = $http('manager', 'POST', '/api.php?resource=garden-harvests&farm=1', [
        'planting_id' => (int) ($bPlant['id'] ?? 0), 'harvested_on' => $today, 'quantity' => 2, 'weight_kg' => 0.75, 'notes' => 'Backup pick',
    ], $write);
    [, $backupData] = $http('manager', 'GET', '/api.php?resource=backup&farm=1');
    $backupPlantings = is_array($backupData['garden_plantings'] ?? null) ? $backupData['garden_plantings'] : [];
    $backupHarvests = is_array($backupData['garden_harvests'] ?? null) ? $backupData['garden_harvests'] : [];
    $backupZones = is_array($backupData['irrigation_zones'] ?? null) ? $backupData['irrigation_zones'] : [];
    $backupPlantTypes = is_array($backupData['plant_types'] ?? null) ? $backupData['plant_types'] : [];
    $backupPlantGroups = is_array($backupData['plant_groups'] ?? null) ? $backupData['plant_groups'] : [];
    $plantGroupInBackup = false;
    foreach ($backupPlantGroups as $row) {
        if ((int) ($row['id'] ?? 0) === $backupGroupId && ($row['name'] ?? '') === $backupGroupName) { $plantGroupInBackup = true; break; }
    }
    $plantInBackup = false;
    foreach ($backupPlantings as $row) {
        if ((int) ($row['id'] ?? 0) === (int) ($bPlant['id'] ?? 0)) { $plantInBackup = true; break; }
    }
    $zoneInBackup = false;
    foreach ($backupZones as $row) {
        if ((int) ($row['id'] ?? 0) === (int) ($bZone['id'] ?? 0)) { $zoneInBackup = true; break; }
    }
    $plantTypeInBackup = false;
    foreach ($backupPlantTypes as $row) {
        if (($row['name'] ?? '') === $plantName && ($row['companions'] ?? '') === 'clover, Basil') { $plantTypeInBackup = true; break; }
    }
    $harvestInBackup = false;
    foreach ($backupHarvests as $row) {
        if (($row['notes'] ?? '') === 'Backup pick' && (int) ($row['planting_id'] ?? 0) === (int) ($bPlant['id'] ?? 0)) { $harvestInBackup = true; break; }
    }
    $check(
        'the backup export includes garden plantings, harvest logs, irrigation zones, plants and plant groups',
        $bPlantStatus === 201 && $bHarvestStatus === 201 && $bZoneStatus === 201 && $plantInBackup && $harvestInBackup
            && $zoneInBackup && $plantTypeInBackup && $plantGroupInBackup && $backupGroupCreateStatus === 201,
        "plant {$bPlantStatus}, harvest {$bHarvestStatus}, zone {$bZoneStatus}, backup plantings " . count($backupPlantings)
            . ', harvests ' . count($backupHarvests) . ', zones ' . count($backupZones) . ', plant types ' . count($backupPlantTypes),
    );
    [$restoreStatus, $restored] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', is_array($backupData) ? $backupData : [], $write);
    [, $restoredPlantings] = $http('manager', 'GET', '/api.php?resource=garden-plantings&farm=1');
    [, $restoredZones] = $http('manager', 'GET', '/api.php?resource=irrigation-zones&farm=1');
    $restoredPlanting = null;
    foreach (is_array($restoredPlantings) ? $restoredPlantings : [] as $row) {
        if (($row['crop_type'] ?? '') === 'Basil' && ($row['variety'] ?? '') === 'Genovese') { $restoredPlanting = $row; break; }
    }
    $restoredZone = null;
    foreach (is_array($restoredZones) ? $restoredZones : [] as $row) {
        if (($row['name'] ?? '') === 'Backup soak ' . $suffix) { $restoredZone = $row; break; }
    }
    $restoredHarvest = null;
    if (is_array($restoredPlanting)) {
        [, $restoredHarvests] = $http('manager', 'GET', '/api.php?resource=garden-harvests&farm=1&planting=' . (int) ($restoredPlanting['id'] ?? 0));
        foreach (is_array($restoredHarvests) ? $restoredHarvests : [] as $row) {
            if (($row['notes'] ?? '') === 'Backup pick') { $restoredHarvest = $row; break; }
        }
    }
    [, $restoredPlantGroups] = $http('manager', 'GET', '/api.php?resource=plant-groups&farm=1');
    $restoredPlantGroup = null;
    foreach (is_array($restoredPlantGroups) ? $restoredPlantGroups : [] as $row) {
        if (($row['name'] ?? '') === $backupGroupName) { $restoredPlantGroup = $row; break; }
    }
    [, $restoredPlantTypes] = $http('manager', 'GET', '/api.php?resource=plant-types&farm=1');
    $restoredPlantType = null;
    foreach (is_array($restoredPlantTypes) ? $restoredPlantTypes : [] as $row) {
        if (($row['name'] ?? '') === $plantName) { $restoredPlantType = $row; break; }
    }
    $paddockName = 'Extras move paddock ' . $suffix;
    $check(
        'a backup restore keeps plantings, harvest logs and irrigation zones linked to their area and restores plant groups',
        $restoreStatus === 200 && is_array($restoredPlanting) && is_array($restoredZone) && is_array($restoredPlantGroup)
            && is_array($restoredHarvest) && (float) ($restoredHarvest['weight_kg'] ?? 0) === 0.75
            && (int) ($restoredHarvest['feature_id'] ?? 0) === (int) ($restoredPlanting['feature_id'] ?? -1)
            && (int) ($restoredPlanting['quantity'] ?? 0) === 3
            && ($restoredPlanting['feature_name'] ?? '') === $paddockName
            && (int) ($restoredZone['run_minutes'] ?? 0) === 20
            && ($restoredZone['feature_name'] ?? '') === $paddockName
            && ($restoredZone['water_asset_name'] ?? '') === $paddockName,
        "restore {$restoreStatus}, planting " . json_encode($restoredPlanting) . ', zone ' . json_encode($restoredZone),
    );
    [, $changesAfterRestore] = $http('manager', 'GET', '/api.php?resource=plant-type-changes&farm=1');
    $check(
        'a backup restore keeps plant settings and clears waiting plant changes',
        $restoreStatus === 200 && is_array($restoredPlantType)
            && str_starts_with((string) ($restoredPlantType['image_url'] ?? ''), 'data:image/jpeg;base64,')
            && ($restoredPlantType['regions'] ?? '') === 'Temperate, Cool, Tropical'
            && ($restoredPlantType['companions'] ?? '') === 'clover, Basil'
            && (float) ($restoredPlantType['soil_ph_min'] ?? 0) === 4.5
            && $queuedForRestoreStatus === 202
            && is_array($changesAfterRestore) && count($changesAfterRestore) === 0,
        "restore {$restoreStatus}, plant type " . json_encode($restoredPlantType)
            . ", queued {$queuedForRestoreStatus}, changes " . json_encode($changesAfterRestore),
    );
    [$plantDeleteStatus] = $http('manager', 'DELETE', '/api.php?resource=plant-types&farm=1&id=' . (int) ($restoredPlantType['id'] ?? 0), [], $write);
    [, $afterPlantDelete] = $http('manager', 'GET', '/api.php?resource=plant-types&farm=1');
    $stillThere = false;
    foreach (is_array($afterPlantDelete) ? $afterPlantDelete : [] as $row) {
        if (($row['name'] ?? '') === $plantName) { $stillThere = true; break; }
    }
    $check(
        'plant settings delete a plant',
        $plantDeleteStatus === 204 && !$stillThere,
        "delete {$plantDeleteStatus}, still there " . ($stillThere ? 'yes' : 'no'),
    );

    /* -------------------- tree or shrub map area -------------------- */
    $treePoints = [];
    for ($i = 0; $i < 24; $i++) {
        $angle = ($i / 24) * M_PI * 2;
        $treePoints[] = [-37.630 + cos($angle) * (1.5 / 110574), 144.760 + sin($angle) * (1.5 / (111320 * cos(deg2rad(-37.630))))];
    }
    [$treeCreateStatus, $treeCreated] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Garden rose ' . $suffix, 'category' => 'tree', 'crop_type' => 'Roses', 'points' => $treePoints,
        'planted_on' => '2020-04-12', 'harvest_on' => '2020-05-01',
    ], $write);
    $treeId = (int) ($treeCreated['id'] ?? 0);
    $largerTreePoints = [];
    for ($i = 0; $i < 24; $i++) {
        $angle = ($i / 24) * M_PI * 2;
        $largerTreePoints[] = [-37.630 + cos($angle) * (3.5 / 110574), 144.760 + sin($angle) * (3.5 / (111320 * cos(deg2rad(-37.630))))];
    }
    [$treePatchStatus, $treePatched] = $http('manager', 'PATCH', '/api.php?resource=features&farm=1&id=' . $treeId, [
        'crop_type' => 'Tulips', 'points' => $largerTreePoints, 'base_version' => 1,
    ], $write);
    $check(
        'a tree or shrub area saves its type, planted date and resized round canopy but clears its harvest date',
        $treeCreateStatus === 201 && ($treeCreated['category'] ?? '') === 'tree'
            && ($treeCreated['crop_type'] ?? '') === 'Roses' && count($treeCreated['points'] ?? []) === 24
            && ($treeCreated['planted_on'] ?? '') === '2020-04-12' && ($treeCreated['harvest_on'] ?? '') === ''
            && abs((float) ($treeCreated['area_sqm'] ?? 0) - M_PI * 1.5 * 1.5) < 1.0
            && $treePatchStatus === 200 && ($treePatched['crop_type'] ?? '') === 'Tulips'
            && ($treePatched['planted_on'] ?? '') === '2020-04-12'
            && abs((float) ($treePatched['area_sqm'] ?? 0) - M_PI * 3.5 * 3.5) < 5.0,
        "create {$treeCreateStatus}, patch {$treePatchStatus}, planted " . ($treeCreated['planted_on'] ?? '?') . ', harvest ' . ($treeCreated['harvest_on'] ?? '?') . ', area ' . ($treeCreated['area_sqm'] ?? '?') . ' to ' . ($treePatched['area_sqm'] ?? '?'),
    );

    /* ------------- permanently deleting an area clears its lock ------------- */
    [$purgeFeatureStatus, $purgeFeature] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Purge lock area ' . $suffix, 'category' => 'pasture',
        'points' => [[-37.62, 144.77], [-37.62, 144.771], [-37.621, 144.771], [-37.621, 144.77]],
    ], $write);
    $purgeFeatureId = (int) ($purgeFeature['id'] ?? 0);
    [$purgeLockStatus] = $http('manager', 'POST', '/api.php?resource=edit-locks&farm=1', ['feature_id' => $purgeFeatureId], $write);
    [$purgeDeleteStatus] = $http('manager', 'DELETE', '/api.php?resource=features&farm=1&id=' . $purgeFeatureId . '&purge=1', [], $write);
    [, $locksAfterPurge] = $http('manager', 'GET', '/api.php?resource=edit-locks&farm=1');
    $purgeLockGone = true;
    foreach (is_array($locksAfterPurge) ? $locksAfterPurge : [] as $row) {
        if ((int) ($row['feature_id'] ?? 0) === $purgeFeatureId) { $purgeLockGone = false; break; }
    }
    $getLockMeta->execute([$lockMetaKey]);
    $lockMetaAfterPurge = $getLockMeta->fetchColumn();
    $check(
        'permanently deleting an area clears its edit lock from meta',
        $purgeFeatureStatus === 201 && $purgeLockStatus === 201 && $purgeDeleteStatus === 204
            && $purgeLockGone && $lockMetaAfterPurge === false,
        "feature {$purgeFeatureStatus}, lock {$purgeLockStatus}, purge {$purgeDeleteStatus}, lock gone "
            . ($purgeLockGone ? 'yes' : 'no') . ', meta ' . json_encode($lockMetaAfterPurge),
    );
    $restoredAnimal = null;
    $restoredParent = null;
    foreach (is_array($restored['animals'] ?? null) ? $restored['animals'] : [] as $row) {
        if (($row['eid'] ?? '') === 'EXTRA-' . $suffix) { $restoredAnimal = $row; }
        if (($row['eid'] ?? '') === 'PARENT-' . $suffix) { $restoredParent = $row; }
    }
    $check(
        'restoring a backup keeps dam and sire links',
        $restoreStatus === 200 && is_array($restoredAnimal) && is_array($restoredParent)
            && (int) ($restoredParent['id'] ?? 0) > 0
            && (int) ($restoredAnimal['sire_id'] ?? 0) === (int) $restoredParent['id'],
        "restore {$restoreStatus}, animal " . json_encode($restoredAnimal) . ", parent " . json_encode($restoredParent),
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
    if (isset($server) && $server instanceof PDO && preg_match('/^pasture_extras_check_[a-f0-9]+$/', $tempDb)) {
        $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
    }
    $removeDir($tempRoot);
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'EXTRAS API CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
