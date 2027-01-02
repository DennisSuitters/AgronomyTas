<?php
declare(strict_types=1);

/*
 * Focused real-API check for equipment, equipment service, equipment history
 * and fuel stock.
 * Run: php tests/equipment-api-check.php
 *
 * It starts its own temporary database and PHP server with manager, editor,
 * worker and viewer users. It checks CRUD, validation, CSRF, role permissions,
 * share-link restrictions and cascade delete, then removes everything it made.
 * It never opens the farm database.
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
$tempDb = 'pasture_equipment_api_check_' . bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . '/farm-equipment-api-check-' . bin2hex(random_bytes(4));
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
    $check('the temporary database is not the farm database', $tempDb !== $farmDb && $farmDb !== '', $farmDb);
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
    foreach ([$tempRoot . '/lib', $tempRoot . '/core', $uploadDir, $backupDir] as $folder) {
        if (!mkdir($folder, 0777, true) && !is_dir($folder)) {
            throw new RuntimeException('Could not make the temporary folder ' . $folder);
        }
    }
    $setup = new FarmStore($pdo, $prefix, $config);
    $setup->ensureSchema();
    $setup->seedIfEmpty();

    foreach (['core/api.php', 'core/config.php'] as $file) {
        if (!copy($root . '/' . $file, $tempRoot . '/' . $file)) {
            throw new RuntimeException('Could not copy ' . $file);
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
        'worker' => [
            'name' => 'Worker Three',
            'password_hash' => password_hash('worker-pass', PASSWORD_DEFAULT),
            'role' => 'worker',
            'farms' => '*',
        ],
        'viewer' => [
            'name' => 'Viewer Four',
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
    $env['FARM_SESSION_NAME'] = 'farm_equipment_api_check_' . bin2hex(random_bytes(3));
    $env['FARM_AUTH_IDLE_TIMEOUT'] = '1800';
    $env['FARM_AUTH_ABSOLUTE_TIMEOUT'] = '86400';
    $env['FARM_AUTH_MAX_FAILED'] = '3';
    $env['FARM_AUTH_LOCKOUT_SECONDS'] = '60';
    $env['FARM_AUTH_IP_MAX_FAILED'] = '20';
    $env['FARM_AUTH_IP_LOCKOUT_SECONDS'] = '600';
    $env['FARM_PHOTO_QUOTA_BYTES'] = '52428800';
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
            if ($value !== null) {
                $headerList[] = $key . ': ' . $value;
            }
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
        return [$status, json_decode($responseBody, true), $responseBody];
    };
    $write = ['X-Farm-Request' => '1'];
    foreach ([['manager', 'manager', 'manager-pass'], ['editor', 'editor', 'editor-pass'], ['worker', 'worker', 'worker-pass'], ['viewer', 'viewer', 'viewer-pass']] as [$who, $username, $password]) {
        [$loginStatus] = $http($who, 'POST', '/api.php?resource=auth', ['username' => $username, 'password' => $password], $write);
        if ($loginStatus !== 200) {
            throw new RuntimeException('Could not sign in as ' . $who . ': ' . $loginStatus);
        }
    }

    $farm = 1;
    $suffix = bin2hex(random_bytes(4));
    $api = '/api.php?resource=';
    [, $featureList] = $http('manager', 'GET', $api . 'features&farm=' . $farm);
    $areaId = 0;
    $areaName = '';
    foreach (is_array($featureList) ? $featureList : [] as $featureRow) {
        if ((int) ($featureRow['id'] ?? 0) > 0) {
            $areaId = (int) $featureRow['id'];
            $areaName = (string) ($featureRow['name'] ?? '');
            break;
        }
    }

    /* --------------------------- equipment validation ----------------------- */
    [$noIdPatchStatus, $noIdPatch] = $http('manager', 'PATCH', $api . 'equipment&farm=' . $farm, ['name' => 'No id'], $write);
    [$missingPatchStatus, $missingPatch] = $http('manager', 'PATCH', $api . 'equipment&farm=' . $farm . '&id=999999', ['name' => 'Missing'], $write);
    [$noIdDeleteStatus, $noIdDelete] = $http('manager', 'DELETE', $api . 'equipment&farm=' . $farm, null, $write);
    [$missingDeleteStatus, $missingDelete] = $http('manager', 'DELETE', $api . 'equipment&farm=' . $farm . '&id=999999', null, $write);
    $badEquipmentStatuses = [];
    $badEquipmentErrors = [];
    foreach ([
        'name' => ['equipment_type' => 'tractor'],
        'type' => ['name' => 'Bad type ' . $suffix, 'equipment_type' => 'spaceship'],
        'lat' => ['name' => 'Bad lat ' . $suffix, 'lat' => 91, 'lng' => 144.75],
        'lat_text' => ['name' => 'Bad lat text ' . $suffix, 'lat' => 'north', 'lng' => 144.75],
        'lng' => ['name' => 'Bad lng ' . $suffix, 'lat' => -37.65, 'lng' => 181],
        'meter_reading' => ['name' => 'Bad meter ' . $suffix, 'meter_reading' => -1],
        'year' => ['name' => 'Bad year ' . $suffix, 'year' => 1800],
        'next_service_on' => ['name' => 'Bad date ' . $suffix, 'next_service_on' => '2026-13-40'],
        'date_type' => ['name' => 'Bad date type ' . $suffix, 'next_service_on' => 20260101],
        'size' => ['name' => 'Bad size ' . $suffix, 'width_m' => 0],
        'rotation' => ['name' => 'Bad rotation ' . $suffix, 'rotation_deg' => 'spin'],
        'area' => ['name' => 'Bad area ' . $suffix, 'assigned_area_id' => 999999],
    ] as $case => $payload) {
        [$badEquipmentStatuses[$case], $badEquipmentErrors[$case]] = $http('manager', 'POST', $api . 'equipment&farm=' . $farm, $payload, $write);
    }
    $check(
        'equipment validation rejects a missing name, bad coordinates, meter, year, date and missing ids',
        $badEquipmentStatuses === [
            'name' => 400, 'type' => 400, 'lat' => 400, 'lat_text' => 400, 'lng' => 400,
            'meter_reading' => 400, 'year' => 400, 'next_service_on' => 400,
            'date_type' => 400, 'size' => 400, 'rotation' => 400, 'area' => 400,
        ]
            && ($badEquipmentErrors['name']['error'] ?? '') === 'Add an equipment name.'
            && ($badEquipmentErrors['type']['error'] ?? '') === 'Choose a valid equipment type.'
            && ($badEquipmentErrors['lat']['error'] ?? '') === 'Latitude must be between -90 and 90.'
            && ($badEquipmentErrors['lat_text']['error'] ?? '') === 'Latitude must be between -90 and 90.'
            && ($badEquipmentErrors['lng']['error'] ?? '') === 'Longitude must be between -180 and 180.'
            && ($badEquipmentErrors['meter_reading']['error'] ?? '') === 'Enter a meter reading of 0 or more.'
            && ($badEquipmentErrors['year']['error'] ?? '') === 'Enter a valid year.'
            && ($badEquipmentErrors['next_service_on']['error'] ?? '') === 'Use a valid next service date.'
            && ($badEquipmentErrors['date_type']['error'] ?? '') === 'Use a valid next service date.'
            && ($badEquipmentErrors['size']['error'] ?? '') === 'Enter a size of 0.5 to 500 metres.'
            && ($badEquipmentErrors['rotation']['error'] ?? '') === 'Enter a valid rotation.'
            && ($badEquipmentErrors['area']['error'] ?? '') === 'Choose a valid area.'
            && $noIdPatchStatus === 400 && ($noIdPatch['error'] ?? '') === 'Equipment id is required.'
            && $missingPatchStatus === 404 && ($missingPatch['error'] ?? '') === 'Equipment not found.'
            && $noIdDeleteStatus === 400 && ($noIdDelete['error'] ?? '') === 'Equipment id is required.'
            && $missingDeleteStatus === 404 && ($missingDelete['error'] ?? '') === 'Equipment not found.',
        json_encode([$badEquipmentStatuses, $badEquipmentErrors, $noIdPatch, $missingPatch, $noIdDelete, $missingDelete], JSON_UNESCAPED_SLASHES),
    );

    /* ------------------------------ equipment CRUD -------------------------- */
    [$equipmentStatus, $equipment, $rawEquipment] = $http('manager', 'POST', $api . 'equipment&farm=' . $farm, [
        'name' => 'API tractor ' . $suffix, 'equipment_type' => 'tractor', 'brand' => 'John Deere',
        'model' => '6120M', 'serial_number' => 'JD-' . $suffix, 'registration' => 'T12', 'year' => 2022,
        'status' => 'active', 'ownership' => 'owned', 'meter_type' => 'hours', 'meter_reading' => 1250,
        'fuel_type' => 'diesel', 'tank_capacity' => 180, 'service_interval_hours' => 500,
        'service_interval_days' => 365, 'last_service_on' => '2026-01-10', 'last_service_hours' => 1000,
        'next_service_on' => '2027-01-10', 'next_service_hours' => 1500, 'purchase_on' => '2022-03-01',
        'purchase_price' => 120000, 'warranty_until' => '2025-03-01', 'insurance_policy' => 'POL-1',
        'insurance_until' => '2027-03-01', 'lat' => -37.65, 'lng' => 144.75,
        'assigned_area_id' => $areaId, 'width_m' => 6.5, 'height_m' => 3, 'rotation_deg' => 30,
        'notes' => 'API check machine',
    ], $write);
    $equipmentId = (int) ($equipment['id'] ?? 0);
    $check(
        'the API creates equipment with brand, model, service fields, map size and rotation',
        $equipmentStatus === 201 && $equipmentId > 0
            && ($equipment['name'] ?? '') === 'API tractor ' . $suffix
            && ($equipment['equipment_type'] ?? '') === 'tractor'
            && ($equipment['brand'] ?? '') === 'John Deere' && ($equipment['model'] ?? '') === '6120M'
            && ($equipment['serial_number'] ?? '') === 'JD-' . $suffix && (int) ($equipment['year'] ?? 0) === 2022
            && (float) ($equipment['meter_reading'] ?? 0) === 1250.0
            && (float) ($equipment['tank_capacity'] ?? 0) === 180.0
            && (int) ($equipment['service_interval_hours'] ?? 0) === 500
            && (int) ($equipment['service_interval_days'] ?? 0) === 365
            && ($equipment['next_service_on'] ?? '') === '2027-01-10'
            && abs((float) ($equipment['lat'] ?? 0) + 37.65) < 0.0001
            && abs((float) ($equipment['lng'] ?? 0) - 144.75) < 0.0001
            && (float) ($equipment['width_m'] ?? 0) === 6.5 && (float) ($equipment['height_m'] ?? 0) === 3.0
            && (float) ($equipment['rotation_deg'] ?? 0) === 30.0
            && (int) ($equipment['assigned_area_id'] ?? 0) === $areaId
            && (int) ($equipment['version'] ?? 0) === 1,
        "status {$equipmentStatus}, body {$rawEquipment}",
    );
    [$createdHistoryStatus, $createdHistory] = $http('manager', 'GET', $api . 'equipment-history&farm=' . $farm . '&equipment=' . $equipmentId);
    $createdEntries = is_array($createdHistory) ? $createdHistory : [];
    $hasCreatedEntry = false;
    foreach ($createdEntries as $row) {
        if (($row['action'] ?? '') === 'created' && (int) ($row['equipment_id'] ?? 0) === $equipmentId) {
            $hasCreatedEntry = true;
            break;
        }
    }
    $check(
        'creating equipment writes a created history entry and history filters by equipment',
        $createdHistoryStatus === 200 && count($createdEntries) === 1 && $hasCreatedEntry,
        "status {$createdHistoryStatus}, body " . json_encode($createdHistory, JSON_UNESCAPED_SLASHES),
    );

    [$patchStatus, $patched, $rawPatched] = $http('manager', 'PATCH', $api . 'equipment&farm=' . $farm . '&id=' . $equipmentId, [
        'brand' => 'Fendt', 'model' => '724', 'status' => 'maintenance', 'meter_reading' => 1300,
        'width_m' => 8, 'height_m' => 4, 'rotation_deg' => -45, 'lat' => -37.651, 'lng' => 144.752,
        'next_service_on' => '2026-12-01', 'notes' => 'Moved to the shed', 'base_version' => 1,
    ], $write);
    $equipmentVersion = (int) ($patched['version'] ?? 0);
    $check(
        'the API updates equipment size, rotation, map point, status and service date',
        $patchStatus === 200 && $equipmentVersion === 2
            && ($patched['brand'] ?? '') === 'Fendt' && ($patched['model'] ?? '') === '724'
            && ($patched['status'] ?? '') === 'maintenance'
            && (float) ($patched['meter_reading'] ?? 0) === 1300.0
            && (float) ($patched['width_m'] ?? 0) === 8.0 && (float) ($patched['height_m'] ?? 0) === 4.0
            && (float) ($patched['rotation_deg'] ?? 0) === -45.0
            && abs((float) ($patched['lat'] ?? 0) + 37.651) < 0.0001
            && abs((float) ($patched['lng'] ?? 0) - 144.752) < 0.0001
            && ($patched['next_service_on'] ?? '') === '2026-12-01',
        "status {$patchStatus}, body {$rawPatched}",
    );
    [$staleStatus, $stale, $rawStale] = $http('manager', 'PATCH', $api . 'equipment&farm=' . $farm . '&id=' . $equipmentId, [
        'width_m' => 10, 'base_version' => 1,
    ], $write);
    [, $equipmentListAfterStale] = $http('manager', 'GET', $api . 'equipment&farm=' . $farm);
    $rowAfterStale = null;
    foreach (is_array($equipmentListAfterStale) ? $equipmentListAfterStale : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $equipmentId) {
            $rowAfterStale = $row;
            break;
        }
    }
    $check(
        'a stale equipment edit is refused with a version conflict and the saved row stays unchanged',
        $staleStatus === 409 && ($stale['code'] ?? '') === 'stale_version'
            && (int) ($stale['current']['version'] ?? 0) === $equipmentVersion
            && is_array($rowAfterStale) && (float) ($rowAfterStale['width_m'] ?? 0) === 8.0,
        "status {$staleStatus}, body {$rawStale}, row " . json_encode($rowAfterStale, JSON_UNESCAPED_SLASHES),
    );

    /* ---------------------------- CSRF and permissions ---------------------- */
    $csrfStatuses = [];
    foreach ([
        'equipment' => ['equipment' => ['name' => 'No CSRF ' . $suffix], 'path' => $api . 'equipment&farm=' . $farm],
        'equipment-service' => ['equipment' => ['equipment_id' => $equipmentId, 'service_on' => '2026-06-01', 'description' => 'No CSRF'], 'path' => $api . 'equipment-service&farm=' . $farm],
        'equipment-history' => ['equipment' => ['equipment_id' => $equipmentId, 'event_on' => '2026-06-01', 'notes' => 'No CSRF'], 'path' => $api . 'equipment-history&farm=' . $farm],
        'fuel-stock' => ['equipment' => ['name' => 'No CSRF fuel ' . $suffix, 'quantity' => 1], 'path' => $api . 'fuel-stock&farm=' . $farm],
    ] as $case => $entry) {
        [$csrfStatuses[$case], $csrfBody] = $http('manager', 'POST', $entry['path'], $entry['equipment'], ['X-Farm-Request' => '1', 'X-Farm-CSRF' => null]);
        if (($csrfBody['code'] ?? '') !== 'csrf_failed') {
            $csrfStatuses[$case] = -1;
        }
    }
    $check(
        'writes without a CSRF token are refused for equipment, service, history and fuel stock',
        $csrfStatuses === ['equipment' => 403, 'equipment-service' => 403, 'equipment-history' => 403, 'fuel-stock' => 403],
        json_encode($csrfStatuses),
    );

    [$viewerReadStatus, $viewerEquipment] = $http('viewer', 'GET', $api . 'equipment&farm=' . $farm);
    [$viewerPostStatus, $viewerPost] = $http('viewer', 'POST', $api . 'equipment&farm=' . $farm, [
        'name' => 'Viewer tractor ' . $suffix,
    ], $write);
    [$viewerPatchStatus, $viewerPatch] = $http('viewer', 'PATCH', $api . 'equipment&farm=' . $farm . '&id=' . $equipmentId, [
        'width_m' => 12,
    ], $write);
    [$viewerDeleteStatus, $viewerDelete] = $http('viewer', 'DELETE', $api . 'equipment&farm=' . $farm . '&id=' . $equipmentId, null, $write);
    $viewerSeesRow = false;
    foreach (is_array($viewerEquipment) ? $viewerEquipment : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $equipmentId) {
            $viewerSeesRow = true;
            break;
        }
    }
    $check(
        'a viewer can read equipment but cannot add, edit or delete it',
        $viewerReadStatus === 200 && $viewerSeesRow
            && $viewerPostStatus === 403 && ($viewerPost['code'] ?? '') === 'forbidden_role'
            && $viewerPatchStatus === 403 && ($viewerPatch['code'] ?? '') === 'forbidden_role'
            && $viewerDeleteStatus === 403 && ($viewerDelete['code'] ?? '') === 'forbidden_role',
        "read {$viewerReadStatus}, post {$viewerPostStatus}, patch {$viewerPatchStatus}, delete {$viewerDeleteStatus}",
    );

    [$workerReadStatus, $workerEquipmentList] = $http('worker', 'GET', $api . 'equipment&farm=' . $farm);
    $workerSeesRow = false;
    foreach (is_array($workerEquipmentList) ? $workerEquipmentList : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $equipmentId) {
            $workerSeesRow = true;
            break;
        }
    }
    [$workerCreateStatus, $workerCreate] = $http('worker', 'POST', $api . 'equipment&farm=' . $farm, [
        'name' => 'Worker implement ' . $suffix, 'equipment_type' => 'implement',
    ], $write);
    [$workerPatchStatus, $workerPatch] = $http('worker', 'PATCH', $api . 'equipment&farm=' . $farm . '&id=' . $equipmentId, [
        'width_m' => 99,
    ], $write);
    [$workerDeleteStatus, $workerDelete] = $http('worker', 'DELETE', $api . 'equipment&farm=' . $farm . '&id=' . $equipmentId, null, $write);
    $check(
        'a worker can read equipment but cannot add, edit or delete it',
        $workerReadStatus === 200 && $workerSeesRow
            && $workerCreateStatus === 403 && ($workerCreate['code'] ?? '') === 'forbidden_role'
            && $workerPatchStatus === 403 && ($workerPatch['code'] ?? '') === 'forbidden_role'
            && $workerDeleteStatus === 403 && ($workerDelete['code'] ?? '') === 'forbidden_role',
        "read {$workerReadStatus}, create {$workerCreateStatus}, patch {$workerPatchStatus}, delete {$workerDeleteStatus}",
    );

    [$editorCreateStatus, $editorEquipment, $rawEditorEquipment] = $http('editor', 'POST', $api . 'equipment&farm=' . $farm, [
        'name' => 'Editor implement ' . $suffix, 'equipment_type' => 'implement', 'width_m' => 4, 'height_m' => 2.5,
    ], $write);
    $editorEquipmentId = (int) ($editorEquipment['id'] ?? 0);
    [$editorPatchStatus, $editorPatched, $rawEditorPatched] = $http('editor', 'PATCH', $api . 'equipment&farm=' . $farm . '&id=' . $editorEquipmentId, [
        'status' => 'out_of_service', 'base_version' => (int) ($editorEquipment['version'] ?? 0),
    ], $write);
    [$editorDeleteStatus, $editorDelete] = $http('editor', 'DELETE', $api . 'equipment&farm=' . $farm . '&id=' . $editorEquipmentId, null, $write);
    [$managerDeleteStatus] = $http('manager', 'DELETE', $api . 'equipment&farm=' . $farm . '&id=' . $editorEquipmentId, null, $write);
    [, $equipmentAfterEditorDelete] = $http('manager', 'GET', $api . 'equipment&farm=' . $farm);
    $editorRowRemains = false;
    foreach (is_array($equipmentAfterEditorDelete) ? $equipmentAfterEditorDelete : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $editorEquipmentId) {
            $editorRowRemains = true;
            break;
        }
    }
    $check(
        'an editor can add and edit equipment but cannot delete it, and a manager can delete it',
        $editorCreateStatus === 201 && $editorEquipmentId > 0
            && $editorPatchStatus === 200 && ($editorPatched['status'] ?? '') === 'out_of_service'
            && $editorDeleteStatus === 403 && ($editorDelete['code'] ?? '') === 'forbidden_role'
            && $managerDeleteStatus === 204 && !$editorRowRemains,
        "create {$editorCreateStatus} {$rawEditorEquipment}, edit {$editorPatchStatus} {$rawEditorPatched}, editor delete {$editorDeleteStatus}, manager delete {$managerDeleteStatus}",
    );

    /* --------------------------- equipment service API ---------------------- */
    [$noServiceIdStatus, $noServiceId] = $http('manager', 'PATCH', $api . 'equipment-service&farm=' . $farm, ['description' => 'No id'], $write);
    [$missingServiceStatus, $missingService] = $http('manager', 'PATCH', $api . 'equipment-service&farm=' . $farm . '&id=999999', ['description' => 'Missing'], $write);
    [$missingServiceDeleteStatus] = $http('manager', 'DELETE', $api . 'equipment-service&farm=' . $farm . '&id=999999', null, $write);
    $badServiceStatuses = [];
    $badServiceErrors = [];
    foreach ([
        'service_on' => ['equipment_id' => $equipmentId, 'description' => 'No date'],
        'bad_date' => ['equipment_id' => $equipmentId, 'service_on' => 'not-a-date'],
        'meter' => ['equipment_id' => $equipmentId, 'service_on' => '2026-06-01', 'meter_reading' => -1],
        'parts' => ['equipment_id' => $equipmentId, 'service_on' => '2026-06-01', 'parts_cost' => -2],
        'next_due' => ['equipment_id' => $equipmentId, 'service_on' => '2026-06-01', 'next_due_on' => '2026-02-30'],
        'equipment' => ['equipment_id' => 999999, 'service_on' => '2026-06-01'],
    ] as $case => $payload) {
        [$badServiceStatuses[$case], $badServiceErrors[$case]] = $http('manager', 'POST', $api . 'equipment-service&farm=' . $farm, $payload, $write);
    }
    $check(
        'service validation rejects bad dates, negative numbers, missing equipment and missing ids',
        $badServiceStatuses === [
            'service_on' => 400, 'bad_date' => 400, 'meter' => 400,
            'parts' => 400, 'next_due' => 400, 'equipment' => 404,
        ]
            && ($badServiceErrors['service_on']['error'] ?? '') === 'Add a service date.'
            && ($badServiceErrors['bad_date']['error'] ?? '') === 'Use a valid service date.'
            && ($badServiceErrors['meter']['error'] ?? '') === 'Enter a meter reading of 0 or more.'
            && ($badServiceErrors['parts']['error'] ?? '') === 'Enter a cost of 0 or more.'
            && ($badServiceErrors['next_due']['error'] ?? '') === 'Use a valid next due date.'
            && ($badServiceErrors['equipment']['error'] ?? '') === 'Equipment not found.'
            && $noServiceIdStatus === 400 && ($noServiceId['error'] ?? '') === 'Service record id is required.'
            && $missingServiceStatus === 404 && ($missingService['error'] ?? '') === 'Service record not found.'
            && $missingServiceDeleteStatus === 404,
        json_encode([$badServiceStatuses, $badServiceErrors, $noServiceId, $missingService, $missingServiceDeleteStatus], JSON_UNESCAPED_SLASHES),
    );

    [$serviceStatus, $service, $rawService] = $http('editor', 'POST', $api . 'equipment-service&farm=' . $farm, [
        'equipment_id' => $equipmentId, 'service_on' => '2026-06-01', 'service_type' => 'service',
        'meter_reading' => 1400, 'description' => 'Engine oil and filters', 'parts_cost' => 120,
        'labour_cost' => 80, 'mechanic' => 'Agri Mech', 'next_due_hours' => 1900,
        'next_due_on' => '2026-12-01', 'notes' => 'Routine service',
    ], $write);
    $serviceId = (int) ($service['id'] ?? 0);
    [, $equipmentAfterService] = $http('manager', 'GET', $api . 'equipment&farm=' . $farm);
    $machineAfterService = null;
    foreach (is_array($equipmentAfterService) ? $equipmentAfterService : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $equipmentId) {
            $machineAfterService = $row;
            break;
        }
    }
    [$serviceListStatus, $serviceList] = $http('manager', 'GET', $api . 'equipment-service&farm=' . $farm . '&equipment=' . $equipmentId);
    $serviceRows = is_array($serviceList) ? $serviceList : [];
    $serviceListed = false;
    foreach ($serviceRows as $row) {
        if ((int) ($row['id'] ?? 0) === $serviceId) {
            $serviceListed = true;
            break;
        }
    }
    [, $serviceOther] = $http('manager', 'GET', $api . 'equipment-service&farm=' . $farm . '&equipment=999999');
    $check(
        'a service record saves its fields, updates the machine service due values and filters by equipment',
        $serviceStatus === 201 && $serviceId > 0
            && ($service['service_on'] ?? '') === '2026-06-01' && ($service['service_type'] ?? '') === 'service'
            && (float) ($service['meter_reading'] ?? 0) === 1400.0
            && ($service['description'] ?? '') === 'Engine oil and filters'
            && (float) ($service['parts_cost'] ?? 0) === 120.0 && (float) ($service['labour_cost'] ?? 0) === 80.0
            && ($service['mechanic'] ?? '') === 'Agri Mech' && (float) ($service['next_due_hours'] ?? 0) === 1900.0
            && ($service['next_due_on'] ?? '') === '2026-12-01'
            && is_array($machineAfterService)
            && ($machineAfterService['last_service_on'] ?? '') === '2026-06-01'
            && (float) ($machineAfterService['last_service_hours'] ?? 0) === 1400.0
            && (float) ($machineAfterService['next_service_hours'] ?? 0) === 1900.0
            && ($machineAfterService['next_service_on'] ?? '') === '2026-12-01'
            && (float) ($machineAfterService['meter_reading'] ?? 0) === 1400.0
            && $serviceListStatus === 200 && count($serviceRows) === 1 && $serviceListed
            && is_array($serviceOther) && count($serviceOther) === 0,
        "status {$serviceStatus}, body {$rawService}, machine " . json_encode($machineAfterService, JSON_UNESCAPED_SLASHES),
    );

    [$serviceHistoryStatus, $serviceHistory] = $http('manager', 'GET', $api . 'equipment-history&farm=' . $farm . '&equipment=' . $equipmentId);
    $hasServiceHistory = false;
    foreach (is_array($serviceHistory) ? $serviceHistory : [] as $row) {
        if (($row['action'] ?? '') === 'service' && ($row['notes'] ?? '') === 'Engine oil and filters'
            && ($row['event_on'] ?? '') === '2026-06-01' && (int) ($row['equipment_id'] ?? 0) === $equipmentId) {
            $hasServiceHistory = true;
            break;
        }
    }
    $check(
        'a service record adds a service history entry for the machine',
        $serviceHistoryStatus === 200 && $hasServiceHistory,
        "status {$serviceHistoryStatus}, body " . json_encode($serviceHistory, JSON_UNESCAPED_SLASHES),
    );

    [$servicePatchStatus, $servicePatched, $rawServicePatched] = $http('editor', 'PATCH', $api . 'equipment-service&farm=' . $farm . '&id=' . $serviceId, [
        'description' => 'Chain and bearings', 'parts_cost' => 200,
    ], $write);
    $check(
        'a partial service PATCH changes the request fields and keeps the rest',
        $servicePatchStatus === 200 && ($servicePatched['service_on'] ?? '') === '2026-06-01'
            && ($servicePatched['service_type'] ?? '') === 'service'
            && ($servicePatched['description'] ?? '') === 'Chain and bearings'
            && (float) ($servicePatched['parts_cost'] ?? 0) === 200.0
            && (float) ($servicePatched['labour_cost'] ?? 0) === 80.0
            && ($servicePatched['mechanic'] ?? '') === 'Agri Mech'
            && ($servicePatched['next_due_on'] ?? '') === '2026-12-01'
            && ($servicePatched['notes'] ?? '') === 'Routine service',
        "status {$servicePatchStatus}, body {$rawServicePatched}",
    );
    [$serviceDateStatus, $serviceDatePatched, $rawServiceDatePatched] = $http('editor', 'PATCH', $api . 'equipment-service&farm=' . $farm . '&id=' . $serviceId, [
        'service_on' => '2026-06-03',
    ], $write);
    [, $equipmentAfterServiceDate] = $http('manager', 'GET', $api . 'equipment&farm=' . $farm);
    $machineAfterServiceDate = null;
    foreach (is_array($equipmentAfterServiceDate) ? $equipmentAfterServiceDate : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $equipmentId) { $machineAfterServiceDate = $row; break; }
    }
    $check(
        'a service date PATCH keeps the other fields and resyncs the machine service due values',
        $serviceDateStatus === 200 && ($serviceDatePatched['service_on'] ?? '') === '2026-06-03'
            && ($serviceDatePatched['description'] ?? '') === 'Chain and bearings'
            && (float) ($serviceDatePatched['labour_cost'] ?? 0) === 80.0
            && ($serviceDatePatched['next_due_on'] ?? '') === '2026-12-01'
            && is_array($machineAfterServiceDate)
            && ($machineAfterServiceDate['last_service_on'] ?? '') === '2026-06-03'
            && (float) ($machineAfterServiceDate['last_service_hours'] ?? 0) === 1400.0
            && (float) ($machineAfterServiceDate['next_service_hours'] ?? 0) === 1900.0
            && ($machineAfterServiceDate['next_service_on'] ?? '') === '2026-12-01',
        "status {$serviceDateStatus}, body {$rawServiceDatePatched}, machine " . json_encode($machineAfterServiceDate, JSON_UNESCAPED_SLASHES),
    );

    [$service2Status, $service2, $rawService2] = $http('editor', 'POST', $api . 'equipment-service&farm=' . $farm, [
        'equipment_id' => $equipmentId, 'service_on' => '2026-07-01', 'meter_reading' => 1500,
        'description' => 'Second service',
    ], $write);
    $service2Id = (int) ($service2['id'] ?? 0);
    [, $equipmentAfterService2] = $http('manager', 'GET', $api . 'equipment&farm=' . $farm);
    $machineAfterService2 = null;
    foreach (is_array($equipmentAfterService2) ? $equipmentAfterService2 : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $equipmentId) {
            $machineAfterService2 = $row;
            break;
        }
    }
    $check(
        'an editor can add a service record and the next due values come from the service intervals',
        $service2Status === 201 && $service2Id > 0 && is_array($machineAfterService2)
            && (float) ($machineAfterService2['next_service_hours'] ?? 0) === 2000.0
            && ($machineAfterService2['next_service_on'] ?? '') === '2027-07-01'
            && ($machineAfterService2['last_service_on'] ?? '') === '2026-07-01',
        "status {$service2Status}, body {$rawService2}, machine " . json_encode($machineAfterService2, JSON_UNESCAPED_SLASHES),
    );

    [$viewerServiceStatus, $viewerService] = $http('viewer', 'POST', $api . 'equipment-service&farm=' . $farm, [
        'equipment_id' => $equipmentId, 'service_on' => '2026-08-01',
    ], $write);
    [$workerServiceStatus, $workerService] = $http('worker', 'POST', $api . 'equipment-service&farm=' . $farm, [
        'equipment_id' => $equipmentId, 'service_on' => '2026-08-01',
    ], $write);
    [$editorServiceDeleteStatus, $editorServiceDelete] = $http('editor', 'DELETE', $api . 'equipment-service&farm=' . $farm . '&id=' . $service2Id, null, $write);
    [$managerServiceDeleteStatus] = $http('manager', 'DELETE', $api . 'equipment-service&farm=' . $farm . '&id=' . $service2Id, null, $write);
    [, $servicesAfterDelete] = $http('manager', 'GET', $api . 'equipment-service&farm=' . $farm . '&equipment=' . $equipmentId);
    $serviceIdsAfterDelete = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), is_array($servicesAfterDelete) ? $servicesAfterDelete : []);
    $check(
        'viewers and workers cannot add service records, an editor cannot delete one and a manager can',
        $viewerServiceStatus === 403 && ($viewerService['code'] ?? '') === 'forbidden_role'
            && $workerServiceStatus === 403 && ($workerService['code'] ?? '') === 'forbidden_role'
            && $editorServiceDeleteStatus === 403 && ($editorServiceDelete['code'] ?? '') === 'forbidden_role'
            && $managerServiceDeleteStatus === 204
            && !in_array($service2Id, $serviceIdsAfterDelete, true)
            && in_array($serviceId, $serviceIdsAfterDelete, true),
        "viewer {$viewerServiceStatus}, worker {$workerServiceStatus}, editor delete {$editorServiceDeleteStatus}, manager delete {$managerServiceDeleteStatus}",
    );
    [, $equipmentAfterServiceDelete] = $http('manager', 'GET', $api . 'equipment&farm=' . $farm);
    $machineAfterServiceDelete = null;
    foreach (is_array($equipmentAfterServiceDelete) ? $equipmentAfterServiceDelete : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $equipmentId) { $machineAfterServiceDelete = $row; break; }
    }
    $check(
        'deleting the latest service record restores the machine fields from the remaining service',
        is_array($machineAfterServiceDelete)
            && ($machineAfterServiceDelete['last_service_on'] ?? '') === '2026-06-03'
            && (float) ($machineAfterServiceDelete['last_service_hours'] ?? 0) === 1400.0
            && (float) ($machineAfterServiceDelete['next_service_hours'] ?? 0) === 1900.0
            && ($machineAfterServiceDelete['next_service_on'] ?? '') === '2026-12-01',
        'machine ' . json_encode($machineAfterServiceDelete, JSON_UNESCAPED_SLASHES),
    );

    /* --------------------------- equipment history API ---------------------- */
    $badHistoryStatuses = [];
    $badHistoryErrors = [];
    foreach ([
        'equipment' => ['equipment_id' => 999999],
        'date' => ['equipment_id' => $equipmentId, 'event_on' => '2026-13-40'],
        'meter' => ['equipment_id' => $equipmentId, 'meter_reading' => -1],
    ] as $case => $payload) {
        [$badHistoryStatuses[$case], $badHistoryErrors[$case]] = $http('manager', 'POST', $api . 'equipment-history&farm=' . $farm, $payload, $write);
    }
    $check(
        'history validation rejects missing equipment, bad dates and negative meter values',
        $badHistoryStatuses === ['equipment' => 404, 'date' => 400, 'meter' => 400]
            && ($badHistoryErrors['equipment']['error'] ?? '') === 'Equipment not found.'
            && ($badHistoryErrors['date']['error'] ?? '') === 'Use a valid history date.'
            && ($badHistoryErrors['meter']['error'] ?? '') === 'Enter a meter reading of 0 or more.',
        json_encode([$badHistoryStatuses, $badHistoryErrors], JSON_UNESCAPED_SLASHES),
    );

    [$historyStatus, $history, $rawHistory] = $http('editor', 'POST', $api . 'equipment-history&farm=' . $farm, [
        'equipment_id' => $equipmentId, 'event_on' => '2026-08-01', 'action' => 'use',
        'meter_reading' => 1600, 'notes' => 'Baled south block',
    ], $write);
    $historyId = (int) ($history['id'] ?? 0);
    [$historyListStatus, $historyList] = $http('manager', 'GET', $api . 'equipment-history&farm=' . $farm . '&equipment=' . $equipmentId);
    $historyListed = false;
    foreach (is_array($historyList) ? $historyList : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $historyId) {
            $historyListed = true;
            break;
        }
    }
    $check(
        'an editor can add a history entry and history filters by equipment',
        $historyStatus === 201 && $historyId > 0
            && ($history['event_on'] ?? '') === '2026-08-01' && ($history['action'] ?? '') === 'use'
            && (float) ($history['meter_reading'] ?? 0) === 1600.0 && ($history['notes'] ?? '') === 'Baled south block'
            && $historyListStatus === 200 && $historyListed,
        "status {$historyStatus}, body {$rawHistory}",
    );

    [$historyPatchStatus] = $http('manager', 'PATCH', $api . 'equipment-history&farm=' . $farm . '&id=' . $historyId, ['notes' => 'No patch'], $write);
    [$viewerHistoryStatus, $viewerHistory] = $http('viewer', 'POST', $api . 'equipment-history&farm=' . $farm, [
        'equipment_id' => $equipmentId, 'notes' => 'Viewer note',
    ], $write);
    [$workerHistoryStatus, $workerHistory] = $http('worker', 'POST', $api . 'equipment-history&farm=' . $farm, [
        'equipment_id' => $equipmentId, 'notes' => 'Worker note',
    ], $write);
    [$editorHistoryDeleteStatus, $editorHistoryDelete] = $http('editor', 'DELETE', $api . 'equipment-history&farm=' . $farm . '&id=' . $historyId, null, $write);
    [$managerHistoryDeleteStatus] = $http('manager', 'DELETE', $api . 'equipment-history&farm=' . $farm . '&id=' . $historyId, null, $write);
    [, $historyAfterDelete] = $http('manager', 'GET', $api . 'equipment-history&farm=' . $farm . '&equipment=' . $equipmentId);
    $historyIdsAfterDelete = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), is_array($historyAfterDelete) ? $historyAfterDelete : []);
    $check(
        'history has no edit route, viewers and workers cannot add one, an editor cannot delete one and a manager can',
        $historyPatchStatus === 405
            && $viewerHistoryStatus === 403 && ($viewerHistory['code'] ?? '') === 'forbidden_role'
            && $workerHistoryStatus === 403 && ($workerHistory['code'] ?? '') === 'forbidden_role'
            && $editorHistoryDeleteStatus === 403 && ($editorHistoryDelete['code'] ?? '') === 'forbidden_role'
            && $managerHistoryDeleteStatus === 204 && !in_array($historyId, $historyIdsAfterDelete, true),
        "patch {$historyPatchStatus}, viewer {$viewerHistoryStatus}, worker {$workerHistoryStatus}, editor delete {$editorHistoryDeleteStatus}, manager delete {$managerHistoryDeleteStatus}",
    );

    /* ------------------------------ fuel stock API -------------------------- */
    [$noFuelPatchStatus, $noFuelPatch] = $http('manager', 'PATCH', $api . 'fuel-stock&farm=' . $farm, ['quantity' => 5], $write);
    [$missingFuelPatchStatus, $missingFuelPatch] = $http('manager', 'PATCH', $api . 'fuel-stock&farm=' . $farm . '&id=999999', ['quantity' => 5], $write);
    [$missingFuelDeleteStatus] = $http('manager', 'DELETE', $api . 'fuel-stock&farm=' . $farm . '&id=999999', null, $write);
    $badFuelStatuses = [];
    $badFuelErrors = [];
    foreach ([
        'name' => ['fuel_type' => 'diesel', 'quantity' => 5],
        'quantity' => ['name' => 'Bad fuel ' . $suffix, 'quantity' => -1],
        'capacity' => ['name' => 'Bad fuel ' . $suffix, 'capacity' => -5],
        'low_level' => ['name' => 'Bad fuel ' . $suffix, 'low_level' => -1],
        'price' => ['name' => 'Bad fuel ' . $suffix, 'unit_price' => -0.5],
        'delivery' => ['name' => 'Bad fuel ' . $suffix, 'last_delivery_on' => '2026-02-30'],
    ] as $case => $payload) {
        [$badFuelStatuses[$case], $badFuelErrors[$case]] = $http('manager', 'POST', $api . 'fuel-stock&farm=' . $farm, $payload, $write);
    }
    $check(
        'fuel stock validation rejects a missing name, negative values, a bad date and missing ids',
        $badFuelStatuses === [
            'name' => 400, 'quantity' => 400, 'capacity' => 400,
            'low_level' => 400, 'price' => 400, 'delivery' => 400,
        ]
            && ($badFuelErrors['name']['error'] ?? '') === 'Add a fuel stock name.'
            && ($badFuelErrors['quantity']['error'] ?? '') === 'Enter a quantity of 0 or more.'
            && ($badFuelErrors['capacity']['error'] ?? '') === 'Enter a capacity of 0 or more.'
            && ($badFuelErrors['low_level']['error'] ?? '') === 'Enter a low level of 0 or more.'
            && ($badFuelErrors['price']['error'] ?? '') === 'Enter a price of 0 or more.'
            && ($badFuelErrors['delivery']['error'] ?? '') === 'Use a valid delivery date.'
            && $noFuelPatchStatus === 400 && ($noFuelPatch['error'] ?? '') === 'Fuel stock id is required.'
            && $missingFuelPatchStatus === 404 && ($missingFuelPatch['error'] ?? '') === 'Fuel stock not found.'
            && $missingFuelDeleteStatus === 404,
        json_encode([$badFuelStatuses, $badFuelErrors, $noFuelPatch, $missingFuelPatch, $missingFuelDeleteStatus], JSON_UNESCAPED_SLASHES),
    );

    [$fuelStatus, $fuel, $rawFuel] = $http('editor', 'POST', $api . 'fuel-stock&farm=' . $farm, [
        'name' => 'Main diesel tank ' . $suffix, 'fuel_type' => 'diesel', 'quantity' => 300, 'unit' => 'L',
        'capacity' => 5000, 'low_level' => 500, 'supplier' => 'Tas Fuel', 'last_delivery_on' => '2026-03-01',
        'unit_price' => 1.95, 'notes' => 'Bulk farm tank',
    ], $write);
    $fuelId = (int) ($fuel['id'] ?? 0);
    $fuelVersion = (int) ($fuel['version'] ?? 0);
    $check(
        'the API creates fuel stock with fuel type, quantity, capacity and low stock level',
        $fuelStatus === 201 && $fuelId > 0 && $fuelVersion === 1
            && ($fuel['name'] ?? '') === 'Main diesel tank ' . $suffix
            && ($fuel['fuel_type'] ?? '') === 'diesel' && (float) ($fuel['quantity'] ?? 0) === 300.0
            && ($fuel['unit'] ?? '') === 'L' && (float) ($fuel['capacity'] ?? 0) === 5000.0
            && (float) ($fuel['low_level'] ?? 0) === 500.0 && ($fuel['supplier'] ?? '') === 'Tas Fuel'
            && ($fuel['last_delivery_on'] ?? '') === '2026-03-01' && (float) ($fuel['unit_price'] ?? 0) === 1.95,
        "status {$fuelStatus}, body {$rawFuel}",
    );
    [$fuelPatchStatus, $fuelPatched, $rawFuelPatched] = $http('editor', 'PATCH', $api . 'fuel-stock&farm=' . $farm . '&id=' . $fuelId, [
        'quantity' => 250, 'low_level' => 300, 'base_version' => $fuelVersion,
    ], $write);
    $fuelPatchedVersion = (int) ($fuelPatched['version'] ?? 0);
    [$fuelStaleStatus, $fuelStale, $rawFuelStale] = $http('editor', 'PATCH', $api . 'fuel-stock&farm=' . $farm . '&id=' . $fuelId, [
        'quantity' => 999, 'base_version' => $fuelVersion,
    ], $write);
    [, $fuelListAfterStale] = $http('manager', 'GET', $api . 'fuel-stock&farm=' . $farm);
    $fuelAfterStale = null;
    foreach (is_array($fuelListAfterStale) ? $fuelListAfterStale : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $fuelId) {
            $fuelAfterStale = $row;
            break;
        }
    }
    $check(
        'fuel stock PATCH updates quantity, needs the current version and rejects a stale edit',
        $fuelPatchStatus === 200 && $fuelPatchedVersion === $fuelVersion + 1
            && (float) ($fuelPatched['quantity'] ?? 0) === 250.0 && (float) ($fuelPatched['low_level'] ?? 0) === 300.0
            && $fuelStaleStatus === 409 && ($fuelStale['code'] ?? '') === 'stale_version'
            && (int) ($fuelStale['current']['version'] ?? 0) === $fuelPatchedVersion
            && is_array($fuelAfterStale) && (float) ($fuelAfterStale['quantity'] ?? 0) === 250.0,
        "patch {$fuelPatchStatus} {$rawFuelPatched}, stale {$fuelStaleStatus} {$rawFuelStale}, row " . json_encode($fuelAfterStale, JSON_UNESCAPED_SLASHES),
    );

    [$viewerFuelStatus, $viewerFuel] = $http('viewer', 'POST', $api . 'fuel-stock&farm=' . $farm, [
        'name' => 'Viewer fuel ' . $suffix, 'quantity' => 10,
    ], $write);
    [$workerFuelStatus, $workerFuel] = $http('worker', 'POST', $api . 'fuel-stock&farm=' . $farm, [
        'name' => 'Worker fuel ' . $suffix, 'quantity' => 10,
    ], $write);
    [$editorFuelDeleteStatus, $editorFuelDelete] = $http('editor', 'DELETE', $api . 'fuel-stock&farm=' . $farm . '&id=' . $fuelId, null, $write);
    [$managerFuelDeleteStatus] = $http('manager', 'DELETE', $api . 'fuel-stock&farm=' . $farm . '&id=' . $fuelId, null, $write);
    [, $fuelAfterDelete] = $http('manager', 'GET', $api . 'fuel-stock&farm=' . $farm);
    $fuelIdsAfterDelete = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), is_array($fuelAfterDelete) ? $fuelAfterDelete : []);
    $check(
        'viewers and workers cannot add fuel stock, an editor cannot delete it and a manager can',
        $viewerFuelStatus === 403 && ($viewerFuel['code'] ?? '') === 'forbidden_role'
            && $workerFuelStatus === 403 && ($workerFuel['code'] ?? '') === 'forbidden_role'
            && $editorFuelDeleteStatus === 403 && ($editorFuelDelete['code'] ?? '') === 'forbidden_role'
            && $managerFuelDeleteStatus === 204 && !in_array($fuelId, $fuelIdsAfterDelete, true),
        "viewer {$viewerFuelStatus}, worker {$workerFuelStatus}, editor delete {$editorFuelDeleteStatus}, manager delete {$managerFuelDeleteStatus}",
    );

    /* ------------------------------ share links ----------------------------- */
    [$shareStatus, $share] = $http('manager', 'POST', $api . 'share&farm=' . $farm, [
        'expires_days' => 0, 'label' => 'Equipment share ' . $suffix,
    ], $write);
    $shareToken = (string) ($share['token'] ?? '');
    $shareReadStatuses = [];
    $shareWriteStatuses = [];
    foreach ([
        'equipment' => ['GET', $api . 'equipment&farm=' . $farm, ['name' => 'Shared machine ' . $suffix]],
        'equipment-service' => ['GET', $api . 'equipment-service&farm=' . $farm, ['equipment_id' => $equipmentId, 'service_on' => '2026-09-01']],
        'equipment-history' => ['GET', $api . 'equipment-history&farm=' . $farm, ['equipment_id' => $equipmentId, 'notes' => 'Shared note']],
        'fuel-stock' => ['GET', $api . 'fuel-stock&farm=' . $farm, ['name' => 'Shared fuel ' . $suffix, 'quantity' => 5]],
    ] as $case => $entry) {
        [, $read] = $http('shareguest', 'GET', $entry[1] . '&share=' . rawurlencode($shareToken));
        [, $writeAttempt] = $http('shareguest', 'POST', $entry[1] . '&share=' . rawurlencode($shareToken), $entry[2], $write);
        $shareReadStatuses[$case] = [$read['code'] ?? '', $read['error'] ?? ''];
        $shareWriteStatuses[$case] = [$writeAttempt['code'] ?? '', $writeAttempt['error'] ?? ''];
    }
    $shareReadsBlocked = true;
    $shareWritesBlocked = true;
    foreach (['equipment', 'equipment-service', 'equipment-history', 'fuel-stock'] as $case) {
        if (($shareReadStatuses[$case][0] ?? '') !== 'forbidden_role') {
            $shareReadsBlocked = false;
        }
        if (($shareWriteStatuses[$case][0] ?? '') !== 'share_read_only') {
            $shareWritesBlocked = false;
        }
    }
    $check(
        'share links cannot read or write equipment, service, history or fuel stock',
        $shareStatus === 201 && $shareToken !== '' && $shareReadsBlocked && $shareWritesBlocked,
        "share {$shareStatus}, reads " . json_encode($shareReadStatuses, JSON_UNESCAPED_SLASHES)
            . ', writes ' . json_encode($shareWriteStatuses, JSON_UNESCAPED_SLASHES),
    );

    /* ---------------- fuel ledger, meter, alerts, report, records, CSV ------- */
    $ledgerName = 'Ledger tractor ' . $suffix;
    [$ledgerMachineStatus, $ledgerMachine] = $http('manager', 'POST', $api . 'equipment&farm=' . $farm, [
        'name' => $ledgerName, 'equipment_type' => 'tractor', 'meter_reading' => 1200,
        'next_service_on' => gmdate('Y-m-d', strtotime('+5 days')), 'warranty_until' => gmdate('Y-m-d', strtotime('+10 days')),
        'next_service_hours' => 1220, 'registration_until' => gmdate('Y-m-d', strtotime('+20 days')),
    ], $write);
    $ledgerMachineId = (int) ($ledgerMachine['id'] ?? 0);
    [$ledgerFuelStatus, $ledgerFuel, $rawLedgerFuel] = $http('manager', 'POST', $api . 'fuel-stock&farm=' . $farm, [
        'name' => 'Ledger diesel ' . $suffix, 'fuel_type' => 'diesel', 'quantity' => 50, 'unit' => 'L',
        'capacity' => 100, 'low_level' => 80, 'unit_price' => 2,
    ], $write);
    $ledgerFuelId = (int) ($ledgerFuel['id'] ?? 0);
    [$deliveryStatus, $delivery, $rawDelivery] = $http('manager', 'POST', $api . 'fuel-records&farm=' . $farm, [
        'fuel_stock_id' => $ledgerFuelId, 'record_type' => 'delivery', 'occurred_on' => '2026-12-01',
        'quantity' => 30, 'unit_price' => 2, 'reference' => 'INV-1',
    ], $write);
    $deliveryId = (int) ($delivery['id'] ?? 0);
    [$useStatus, $useRecord, $rawUse] = $http('manager', 'POST', $api . 'fuel-records&farm=' . $farm, [
        'fuel_stock_id' => $ledgerFuelId, 'record_type' => 'use', 'occurred_on' => '2026-12-02',
        'quantity' => 10, 'equipment_id' => $ledgerMachineId, 'meter_reading' => 1300, 'reference' => 'Field 4',
    ], $write);
    $useId = (int) ($useRecord['id'] ?? 0);
    [, $stockAfterLedger] = $http('manager', 'GET', $api . 'fuel-stock&farm=' . $farm);
    $ledgerStockQty = null;
    foreach (is_array($stockAfterLedger) ? $stockAfterLedger : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $ledgerFuelId) { $ledgerStockQty = (float) ($row['quantity'] ?? -1); break; }
    }
    [$ledgerMachineAfterFuel] = (static function () use ($http, $api, $farm, $ledgerMachineId): array {
        [$status, $rows] = $http('manager', 'GET', $api . 'equipment&farm=' . $farm);
        foreach (is_array($rows) ? $rows : [] as $row) {
            if ((int) ($row['id'] ?? 0) === $ledgerMachineId) return [$row];
        }
        return [null];
    })();
    [$overUseStatus, $overUse] = $http('manager', 'POST', $api . 'fuel-records&farm=' . $farm, [
        'fuel_stock_id' => $ledgerFuelId, 'record_type' => 'use', 'quantity' => 500, 'equipment_id' => $ledgerMachineId,
    ], $write);
    [$overCapacityStatus, $overCapacity] = $http('manager', 'POST', $api . 'fuel-records&farm=' . $farm, [
        'fuel_stock_id' => $ledgerFuelId, 'record_type' => 'delivery', 'quantity' => 100,
    ], $write);
    [$ledgerListStatus, $ledgerList] = $http('manager', 'GET', $api . 'fuel-records&farm=' . $farm . '&equipment=' . $ledgerMachineId);
    $check(
        'fuel records add and subtract stock, link machines, update meters and reject over-use or over-capacity',
        $ledgerMachineStatus === 201 && $ledgerFuelStatus === 201 && $deliveryStatus === 201 && $deliveryId > 0
            && (float) ($delivery['total_cost'] ?? 0) === 60.0
            && $useStatus === 201 && $useId > 0 && (float) ($useRecord['total_cost'] ?? 0) === 20.0
            && $ledgerStockQty === 70.0
            && is_array($ledgerMachineAfterFuel) && (float) ($ledgerMachineAfterFuel['meter_reading'] ?? 0) === 1300.0
            && $overUseStatus === 400 && $overCapacityStatus === 400
            && $ledgerListStatus === 200 && is_array($ledgerList) && count($ledgerList) === 1,
        "machine {$ledgerMachineStatus}, fuel {$ledgerFuelStatus} {$rawLedgerFuel}, delivery {$deliveryStatus} {$rawDelivery}, use {$useStatus} {$rawUse}, stock " . json_encode($ledgerStockQty) . ', machine ' . json_encode($ledgerMachineAfterFuel, JSON_UNESCAPED_SLASHES) . ', list ' . json_encode($ledgerList, JSON_UNESCAPED_SLASHES) . ", overuse {$overUseStatus}, overcapacity {$overCapacityStatus}, list {$ledgerListStatus}",
    );

    [$meterStatus, $meterResult, $rawMeter] = $http('manager', 'POST', $api . 'equipment-meter&farm=' . $farm, [
        'equipment_id' => $ledgerMachineId, 'meter_reading' => 1310, 'event_on' => '2026-12-03', 'notes' => 'Quick check',
    ], $write);
    [$meterLowerStatus, $meterLower] = $http('manager', 'POST', $api . 'equipment-meter&farm=' . $farm, [
        'equipment_id' => $ledgerMachineId, 'meter_reading' => 900,
    ], $write);
    [$meterHistoryStatus, $meterHistory] = $http('manager', 'GET', $api . 'equipment-meter&farm=' . $farm . '&equipment=' . $ledgerMachineId);
    $meterActions = array_map(static fn (array $row): string => (string) ($row['action'] ?? ''), is_array($meterHistory) ? $meterHistory : []);
    $check(
        'quick meter readings update the machine and add meter history, and reject a lower reading',
        $meterStatus === 201 && (float) ($meterResult['equipment']['meter_reading'] ?? 0) === 1310.0
            && ($meterResult['history']['action'] ?? '') === 'meter'
            && $meterLowerStatus === 400 && $meterHistoryStatus === 200
            && in_array('meter', $meterActions, true),
        "meter {$meterStatus} {$rawMeter}, lower {$meterLowerStatus}, history {$meterHistoryStatus} " . json_encode($meterActions),
    );

    [$alertsStatus, $alerts] = $http('manager', 'GET', $api . 'equipment-alerts&farm=' . $farm . '&today=' . gmdate('Y-m-d'));
    $alertText = json_encode($alerts, JSON_UNESCAPED_SLASHES);
    $check(
        'equipment alerts include service, expiry and fuel warnings',
        $alertsStatus === 200 && is_array($alerts)
            && str_contains($alertText, $ledgerName) && str_contains($alertText, 'warranty')
            && str_contains($alertText, 'registration') && str_contains($alertText, 'fuel'),
        "alerts {$alertsStatus} " . substr($alertText, 0, 500),
    );

    $linkedRecordDate = '2026-12-04';
    [$linkedRecordStatus, $linkedRecord, $rawLinkedRecord] = $http('manager', 'POST', $api . 'records&farm=' . $farm, [
        'feature_id' => $areaId, 'kind' => 'other', 'record_date' => $linkedRecordDate, 'note' => 'Ledger work',
        'equipment_id' => $ledgerMachineId, 'operator' => 'Sam', 'hours_used' => 2.5,
    ], $write);
    [$linkedRecordPatchStatus, $linkedRecordPatched] = $http('manager', 'PATCH', $api . 'records&farm=' . $farm . '&id=' . (int) ($linkedRecord['id'] ?? 0), [
        'operator' => 'Alex', 'hours_used' => 3.5, 'base_version' => (int) ($linkedRecord['version'] ?? 0),
    ], $write);
    [$badRecordStatus] = $http('manager', 'POST', $api . 'records&farm=' . $farm, [
        'feature_id' => $areaId, 'kind' => 'other', 'record_date' => $linkedRecordDate, 'note' => 'Bad link', 'equipment_id' => 999999,
    ], $write);
    $check(
        'area records link to equipment with operator and hours used, and reject a missing machine',
        $linkedRecordStatus === 201 && (int) ($linkedRecord['equipment_id'] ?? 0) === $ledgerMachineId
            && ($linkedRecord['operator'] ?? '') === 'Sam' && (float) ($linkedRecord['hours_used'] ?? 0) === 2.5
            && $linkedRecordPatchStatus === 200 && ($linkedRecordPatched['operator'] ?? '') === 'Alex'
            && (float) ($linkedRecordPatched['hours_used'] ?? 0) === 3.5 && $badRecordStatus === 400,
        "create {$linkedRecordStatus} {$rawLinkedRecord}, patch {$linkedRecordPatchStatus}, bad {$badRecordStatus}",
    );

    [$reportStatus, $report, $rawReport] = $http('manager', 'GET', $api . 'equipment-report&farm=' . $farm . '&from=2026-01-01&to=2026-12-31');
    $reportItem = null;
    foreach (is_array($report['items'] ?? null) ? $report['items'] : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $ledgerMachineId) { $reportItem = $row; break; }
    }
    $check(
        'equipment report totals service cost, fuel cost, record hours and cost per unit',
        $reportStatus === 200 && is_array($reportItem)
            && (float) ($reportItem['fuel_quantity'] ?? 0) === 10.0 && (float) ($reportItem['fuel_cost'] ?? 0) === 20.0
            && (float) ($reportItem['hours_used'] ?? 0) === 3.5 && (float) ($reportItem['total_cost'] ?? 0) === 20.0
            && (float) ($reportItem['usage_units'] ?? 0) === 3.5 && (float) ($reportItem['cost_per_unit'] ?? 0) === 5.71,
        "report {$reportStatus} item " . json_encode($reportItem, JSON_UNESCAPED_SLASHES) . ' raw ' . substr($rawReport, 0, 300),
    );

    [$deleteUseStatus] = $http('manager', 'DELETE', $api . 'fuel-records&farm=' . $farm . '&id=' . $useId, null, $write);
    [, $stockAfterDelete] = $http('manager', 'GET', $api . 'fuel-stock&farm=' . $farm);
    $ledgerStockAfterDelete = null;
    foreach (is_array($stockAfterDelete) ? $stockAfterDelete : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $ledgerFuelId) { $ledgerStockAfterDelete = (float) ($row['quantity'] ?? -1); break; }
    }
    $check(
        'deleting a fuel use record puts the fuel back into stock',
        $deleteUseStatus === 204 && $ledgerStockAfterDelete === 80.0,
        "delete {$deleteUseStatus}, stock " . json_encode($ledgerStockAfterDelete),
    );

    $csvStatuses = [];
    foreach (['equipment', 'equipment-service', 'fuel-stock', 'fuel-records', 'records'] as $csvType) {
        [$status, , $rawCsv] = $http('manager', 'GET', $api . 'export&farm=' . $farm . '&type=' . $csvType);
        $csvStatuses[$csvType] = [$status, str_contains((string) $rawCsv, $csvType === 'records' ? 'equipment_name' : ($csvType === 'equipment-service' ? 'equipment_name' : ($csvType === 'fuel-records' ? 'fuel_stock_name' : 'name')))];
    }
    [$importStatus, $importResult, $rawImport] = $http('manager', 'POST', $api . 'import&farm=' . $farm, [
        'equipment' => [[
            'name' => 'CSV machine ' . $suffix, 'equipment_type' => 'vehicle', 'registration_until' => '2027-06-01',
        ]],
        'equipment_service' => [[
            'equipment_name' => 'CSV machine ' . $suffix, 'service_on' => '2026-11-01', 'description' => 'CSV service',
            'parts_cost' => 12, 'labour_cost' => 8, 'next_due_on' => '2027-05-01',
        ]],
        'fuel_stock' => [[
            'name' => 'CSV fuel ' . $suffix, 'fuel_type' => 'oil', 'quantity' => 40, 'unit' => 'L', 'capacity' => 200, 'low_level' => 10,
        ]],
    ], $write);
    [, $equipmentAfterCsv] = $http('manager', 'GET', $api . 'equipment&farm=' . $farm);
    $csvMachineFound = false;
    foreach (is_array($equipmentAfterCsv) ? $equipmentAfterCsv : [] as $row) {
        if (($row['name'] ?? '') === 'CSV machine ' . $suffix && ($row['registration_until'] ?? '') === '2027-06-01') { $csvMachineFound = true; break; }
    }
    $check(
        'CSV export covers equipment, service, fuel stock, fuel records and linked records; CSV import adds equipment, service and fuel stock',
        $csvStatuses === [
            'equipment' => [200, true], 'equipment-service' => [200, true], 'fuel-stock' => [200, true],
            'fuel-records' => [200, true], 'records' => [200, true],
        ]
            && $importStatus === 200 && (int) ($importResult['equipment'] ?? 0) === 1
            && (int) ($importResult['equipment_service'] ?? 0) === 1 && (int) ($importResult['fuel_stock'] ?? 0) === 1
            && ($importResult['errors'] ?? null) === [] && $csvMachineFound,
        'csv ' . json_encode($csvStatuses) . ", import {$importStatus} {$rawImport}",
    );

    /* --------------------------- equipment cascade delete ------------------- */
    [$cascadeStatus, $cascadeEquipment, $rawCascade] = $http('manager', 'POST', $api . 'equipment&farm=' . $farm, [
        'name' => 'Cascade machine ' . $suffix, 'equipment_type' => 'other',
    ], $write);
    $cascadeId = (int) ($cascadeEquipment['id'] ?? 0);
    [$cascadeServiceStatus, $cascadeService] = $http('manager', 'POST', $api . 'equipment-service&farm=' . $farm, [
        'equipment_id' => $cascadeId, 'service_on' => '2026-10-01', 'description' => 'Cascade service',
    ], $write);
    [$cascadeHistoryStatus, $cascadeHistory] = $http('manager', 'POST', $api . 'equipment-history&farm=' . $farm, [
        'equipment_id' => $cascadeId, 'event_on' => '2026-10-02', 'notes' => 'Cascade history',
    ], $write);
    [$cascadeDeleteStatus] = $http('manager', 'DELETE', $api . 'equipment&farm=' . $farm . '&id=' . $cascadeId, null, $write);
    [, $equipmentAfterCascade] = $http('manager', 'GET', $api . 'equipment&farm=' . $farm);
    [, $serviceAfterCascade] = $http('manager', 'GET', $api . 'equipment-service&farm=' . $farm . '&equipment=' . $cascadeId);
    [, $historyAfterCascade] = $http('manager', 'GET', $api . 'equipment-history&farm=' . $farm . '&equipment=' . $cascadeId);
    $cascadeEquipmentRemains = false;
    foreach (is_array($equipmentAfterCascade) ? $equipmentAfterCascade : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $cascadeId) {
            $cascadeEquipmentRemains = true;
            break;
        }
    }
    $check(
        'deleting equipment removes its service records and history entries',
        $cascadeStatus === 201 && $cascadeId > 0
            && $cascadeServiceStatus === 201 && (int) ($cascadeService['id'] ?? 0) > 0
            && $cascadeHistoryStatus === 201 && (int) ($cascadeHistory['id'] ?? 0) > 0
            && $cascadeDeleteStatus === 204 && !$cascadeEquipmentRemains
            && is_array($serviceAfterCascade) && count($serviceAfterCascade) === 0
            && is_array($historyAfterCascade) && count($historyAfterCascade) === 0,
        "create {$cascadeStatus} {$rawCascade}, service {$cascadeServiceStatus}, history {$cascadeHistoryStatus}, delete {$cascadeDeleteStatus}",
    );

    /* -------------------- backup restore keeps equipment records -------------------- */
    $backupName = 'Backup machine ' . $suffix;
    [$bfMachineStatus, $bfMachine, $rawBfMachine] = $http('manager', 'POST', $api . 'equipment&farm=' . $farm, [
        'name' => $backupName, 'equipment_type' => 'harvester', 'service_interval_hours' => 500,
        'service_interval_days' => 365, 'meter_reading' => 100,
    ], $write);
    $bfMachineId = (int) ($bfMachine['id'] ?? 0);
    [$bfService1Status] = $http('manager', 'POST', $api . 'equipment-service&farm=' . $farm, [
        'equipment_id' => $bfMachineId, 'service_on' => '2025-06-01', 'meter_reading' => 900,
        'description' => 'Older backup service', 'next_due_hours' => 1400, 'next_due_on' => '2026-06-01',
    ], $write);
    [$bfService2Status] = $http('manager', 'POST', $api . 'equipment-service&farm=' . $farm, [
        'equipment_id' => $bfMachineId, 'service_on' => '2026-01-15', 'meter_reading' => 1200,
        'description' => 'Newer backup service', 'next_due_hours' => 1700, 'next_due_on' => '2026-07-01',
    ], $write);
    [$bfHistoryStatus] = $http('manager', 'POST', $api . 'equipment-history&farm=' . $farm, [
        'equipment_id' => $bfMachineId, 'event_on' => '2026-02-01', 'action' => 'use',
        'meter_reading' => 1250, 'notes' => 'Backup field use',
    ], $write);
    $backupFuelName = 'Backup fuel ' . $suffix;
    [$bfFuelStatus] = $http('manager', 'POST', $api . 'fuel-stock&farm=' . $farm, [
        'name' => $backupFuelName, 'fuel_type' => 'oil', 'quantity' => 77, 'unit' => 'L',
        'capacity' => 200, 'low_level' => 20,
    ], $write);
    [$backupStatus, $backupData] = $http('manager', 'GET', $api . 'backup&farm=' . $farm);
    $backupEquipmentRows = is_array($backupData['equipment'] ?? null) ? $backupData['equipment'] : [];
    $backupServiceRows = is_array($backupData['equipment_service'] ?? null) ? $backupData['equipment_service'] : [];
    $backupHistoryRows = is_array($backupData['equipment_history'] ?? null) ? $backupData['equipment_history'] : [];
    $preServiceCount = 0;
    foreach ($backupServiceRows as $row) {
        if ((int) ($row['equipment_id'] ?? 0) === $bfMachineId) $preServiceCount++;
    }
    $preHistoryCount = 0;
    foreach ($backupHistoryRows as $row) {
        if ((int) ($row['equipment_id'] ?? 0) === $bfMachineId) $preHistoryCount++;
    }
    [$restoreStatus, $restored] = $http('manager', 'POST', $api . 'backup&farm=' . $farm, is_array($backupData) ? $backupData : [], $write);
    [, $restoredEquipment] = $http('manager', 'GET', $api . 'equipment&farm=' . $farm);
    $restoredBackupMachine = null;
    $restoredMainMachine = null;
    foreach (is_array($restoredEquipment) ? $restoredEquipment : [] as $row) {
        if (($row['name'] ?? '') === $backupName) $restoredBackupMachine = $row;
        if (($row['name'] ?? '') === 'API tractor ' . $suffix) $restoredMainMachine = $row;
    }
    $restoredBmId = (int) ($restoredBackupMachine['id'] ?? 0);
    [, $restoredServices] = $http('manager', 'GET', $api . 'equipment-service&farm=' . $farm . '&equipment=' . $restoredBmId);
    [, $restoredHistory] = $http('manager', 'GET', $api . 'equipment-history&farm=' . $farm . '&equipment=' . $restoredBmId);
    $restoredActions = array_map(static fn (array $row): string => (string) ($row['action'] ?? ''), is_array($restoredHistory) ? $restoredHistory : []);
    sort($restoredActions);
    [, $restoredFuelRows] = $http('manager', 'GET', $api . 'fuel-stock&farm=' . $farm);
    $restoredFuel = null;
    foreach (is_array($restoredFuelRows) ? $restoredFuelRows : [] as $row) {
        if (($row['name'] ?? '') === $backupFuelName) { $restoredFuel = $row; break; }
    }
    [, $restoredFeatures] = $http('manager', 'GET', $api . 'features&farm=' . $farm);
    $restoredAreaId = 0;
    foreach (is_array($restoredFeatures) ? $restoredFeatures : [] as $row) {
        if (($row['name'] ?? '') === $areaName) { $restoredAreaId = (int) ($row['id'] ?? 0); break; }
    }
    $check(
        'backup restore keeps machine service fields, history actions, service counts, fuel and area links without duplicates',
        $bfMachineStatus === 201 && $bfMachineId > 0 && $bfService1Status === 201 && $bfService2Status === 201
            && $bfHistoryStatus === 201 && $bfFuelStatus === 201
            && $backupStatus === 200 && count($backupEquipmentRows) >= 2
            && $preServiceCount === 2 && $preHistoryCount === 4
            && $restoreStatus === 200 && is_array($restoredBackupMachine) && $restoredBmId > 0
            && ($restoredBackupMachine['last_service_on'] ?? '') === '2026-01-15'
            && (float) ($restoredBackupMachine['last_service_hours'] ?? 0) === 1200.0
            && (float) ($restoredBackupMachine['meter_reading'] ?? 0) === 1200.0
            && (float) ($restoredBackupMachine['next_service_hours'] ?? 0) === 1700.0
            && ($restoredBackupMachine['next_service_on'] ?? '') === '2026-07-01'
            && is_array($restoredServices) && count($restoredServices) === 2
            && $restoredActions === ['created', 'service', 'service', 'use']
            && is_array($restoredFuel) && (float) ($restoredFuel['quantity'] ?? 0) === 77.0
            && (float) ($restoredFuel['capacity'] ?? 0) === 200.0 && (float) ($restoredFuel['low_level'] ?? 0) === 20.0
            && $restoredAreaId > 0 && is_array($restoredMainMachine)
            && (int) ($restoredMainMachine['assigned_area_id'] ?? 0) === $restoredAreaId,
        "machine {$bfMachineStatus} {$rawBfMachine}, backup {$backupStatus}, pre service {$preServiceCount}, pre history {$preHistoryCount}, restore {$restoreStatus}, restored machine " . json_encode($restoredBackupMachine, JSON_UNESCAPED_SLASHES)
            . ', services ' . json_encode($restoredServices, JSON_UNESCAPED_SLASHES)
            . ', actions ' . json_encode($restoredActions)
            . ', fuel ' . json_encode($restoredFuel, JSON_UNESCAPED_SLASHES)
            . ', area ' . $restoredAreaId . ', main ' . json_encode($restoredMainMachine, JSON_UNESCAPED_SLASHES),
    );
} catch (Throwable $error) {
    $check('API check ran without an error', false, get_class($error) . ': ' . $error->getMessage());
} finally {
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
    $pdo = null;
    try {
        $server = new PDO($serverDsn, $config['user'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
    } catch (Throwable) {
    }
    $removeDir($tempRoot);
}

$failures = 0;
foreach ($checks as $line) {
    echo $line . "\n";
    if (str_starts_with($line, 'FAIL ')) {
        $failures++;
    }
}
if ($failures > 0) {
    echo "{$failures} check(s) failed.\n";
    exit(1);
}
echo 'All ' . count($checks) . " equipment API checks passed.\n";
