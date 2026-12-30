<?php
declare(strict_types=1);

/*
 * Focused real-API check for sensor devices, single and batch readings,
 * reading history, alert thresholds, alerts, API tokens, share restrictions,
 * cascade delete and backup restore.
 * Run: php tests/sensor-api-check.php
 *
 * It starts its own temporary database and PHP server with manager, editor,
 * worker and viewer users, then removes everything it made. It never opens
 * the farm database.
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
$tempDb = 'pasture_sensor_api_check_' . bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . '/farm-sensor-api-check-' . bin2hex(random_bytes(4));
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
    $env['FARM_SESSION_NAME'] = 'farm_sensor_api_check_' . bin2hex(random_bytes(3));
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

    /* --------------------- permissions and sensor validation ----------------- */
    [$viewerSensorPostStatus, $viewerSensorPost] = $http('viewer', 'POST', $api . 'sensors&farm=' . $farm, ['device_id' => 'viewer-' . $suffix], $write);
    [$workerSensorPostStatus, $workerSensorPost] = $http('worker', 'POST', $api . 'sensors&farm=' . $farm, ['device_id' => 'worker-' . $suffix], $write);
    [$viewerSensorGetStatus, $viewerSensorGet] = $http('viewer', 'GET', $api . 'sensors&farm=' . $farm);
    [$missingDeviceStatus, $missingDevice] = $http('manager', 'POST', $api . 'sensors&farm=' . $farm, ['name' => 'No device'], $write);
    [$badDeviceStatus, $badDevice] = $http('manager', 'POST', $api . 'sensors&farm=' . $farm, ['device_id' => 'bad device!'], $write);
    [$badFeatureStatus, $badFeature] = $http('manager', 'POST', $api . 'sensors&farm=' . $farm, ['device_id' => 'feature-' . $suffix, 'feature_id' => 999999], $write);
    [$badUnitsStatus, $badUnits] = $http('manager', 'POST', $api . 'sensors&farm=' . $farm, ['device_id' => 'units-' . $suffix, 'units' => ['mm']], $write);
    $check(
        'viewers and workers cannot add sensors and sensor input is validated',
        $viewerSensorPostStatus === 403 && ($viewerSensorPost['code'] ?? '') === 'forbidden_role'
            && $workerSensorPostStatus === 403 && ($workerSensorPost['code'] ?? '') === 'forbidden_role'
            && $viewerSensorGetStatus === 200 && is_array($viewerSensorGet)
            && $missingDeviceStatus === 400 && $badDeviceStatus === 400 && $badFeatureStatus === 400 && $badUnitsStatus === 400,
        "viewer post {$viewerSensorPostStatus}, worker post {$workerSensorPostStatus}, get {$viewerSensorGetStatus}, missing {$missingDeviceStatus} {$missingDevice['error']}, bad device {$badDeviceStatus}, bad feature {$badFeatureStatus}, bad units {$badUnitsStatus}",
    );

    /* --------------------------- sensor registration ------------------------- */
    $device = 'weather-01-' . $suffix;
    [$sensorStatus, $sensor, $rawSensor] = $http('manager', 'POST', $api . 'sensors&farm=' . $farm, [
        'device_id' => $device,
        'name' => 'Weather station ' . $suffix,
        'sensor_type' => 'weather',
        'location' => 'North paddock',
        'units' => ['soil_moisture_pct' => '%', 'soil_temp_c' => 'C', 'rain_mm' => 'mm'],
        'notes' => 'Field station',
    ], $write);
    $sensorId = (int) ($sensor['id'] ?? 0);
    $sensorVersion = (int) ($sensor['version'] ?? 0);
    [$dupStatus, $dup] = $http('manager', 'POST', $api . 'sensors&farm=' . $farm, ['device_id' => $device], $write);
    [, $sensorList] = $http('manager', 'GET', $api . 'sensors&farm=' . $farm);
    $listedSensor = null;
    foreach (is_array($sensorList) ? $sensorList : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $sensorId) {
            $listedSensor = $row;
            break;
        }
    }
    $check(
        'a manager registers a sensor with units and the list shows it before any reading',
        $sensorStatus === 201 && $sensorId > 0 && $sensorVersion === 1
            && ($sensor['device_id'] ?? '') === $device && ($sensor['sensor_type'] ?? '') === 'weather'
            && is_array($sensor['units'] ?? null) && ($sensor['units']['soil_moisture_pct'] ?? '') === '%'
            && ($sensor['latest'] ?? null) === null && ($sensor['last_seen_at'] ?? null) === null
            && $dupStatus === 409 && ($dup['code'] ?? '') === 'device_exists'
            && is_array($listedSensor) && ($listedSensor['name'] ?? '') === 'Weather station ' . $suffix,
        "create {$sensorStatus} {$rawSensor}, duplicate {$dupStatus}, listed " . json_encode($listedSensor, JSON_UNESCAPED_SLASHES),
    );

    [$patchStatus, $patched, $rawPatched] = $http('editor', 'PATCH', $api . 'sensors&farm=' . $farm . '&id=' . $sensorId, [
        'name' => 'North weather station ' . $suffix, 'location' => 'North block', 'base_version' => $sensorVersion,
    ], $write);
    $patchedVersion = (int) ($patched['version'] ?? 0);
    [$staleStatus, $stale] = $http('editor', 'PATCH', $api . 'sensors&farm=' . $farm . '&id=' . $sensorId, [
        'name' => 'Stale name', 'base_version' => $sensorVersion,
    ], $write);
    [$editorSensorDeleteStatus, $editorSensorDelete] = $http('editor', 'DELETE', $api . 'sensors&farm=' . $farm . '&id=' . $sensorId, null, $write);
    $check(
        'editing a sensor keeps its units and version, rejects stale edits and editors cannot delete',
        $patchStatus === 200 && $patchedVersion === $sensorVersion + 1
            && ($patched['device_id'] ?? '') === $device && ($patched['location'] ?? '') === 'North block'
            && ($patched['units']['soil_temp_c'] ?? '') === 'C'
            && $staleStatus === 409 && ($stale['code'] ?? '') === 'stale_version'
            && (int) ($stale['current']['version'] ?? 0) === $patchedVersion
            && $editorSensorDeleteStatus === 403 && ($editorSensorDelete['code'] ?? '') === 'forbidden_role',
        "patch {$patchStatus} {$rawPatched}, stale {$staleStatus}, delete {$editorSensorDeleteStatus}",
    );

    /* ------------------------- reading input validation ---------------------- */
    $badReadings = [
        'no sensor' => [['recorded_at' => '2026-12-29T02:30:00Z', 'values' => ['soil_moisture_pct' => 20]], 400],
        'unknown sensor' => [['sensor_id' => 999999, 'recorded_at' => '2026-12-29T02:30:00Z', 'values' => ['soil_moisture_pct' => 20]], 404],
        'unknown device' => [['device_id' => 'missing-' . $suffix, 'recorded_at' => '2026-12-29T02:30:00Z', 'values' => ['soil_moisture_pct' => 20]], 404],
        'missing time' => [['sensor_id' => $sensorId, 'values' => ['soil_moisture_pct' => 20]], 400],
        'bad date' => [['sensor_id' => $sensorId, 'recorded_at' => '2026-02-30T10:00:00Z', 'values' => ['soil_moisture_pct' => 20]], 400],
        'missing values' => [['sensor_id' => $sensorId, 'recorded_at' => '2026-12-29T02:30:00Z'], 400],
        'empty values' => [['sensor_id' => $sensorId, 'recorded_at' => '2026-12-29T02:30:00Z', 'values' => []], 400],
        'text value' => [['sensor_id' => $sensorId, 'recorded_at' => '2026-12-29T02:30:00Z', 'values' => ['soil_moisture_pct' => 'wet']], 400],
        'battery high' => [['sensor_id' => $sensorId, 'recorded_at' => '2026-12-29T02:30:00Z', 'values' => ['soil_moisture_pct' => 20], 'battery_pct' => 150], 400],
    ];
    $validationFails = [];
    foreach ($badReadings as $label => [$payload, $expected]) {
        [$status, $data] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, $payload, $write);
        if ($status !== $expected || !is_array($data) || !isset($data['error'])) {
            $validationFails[$label] = [$status, $data];
        }
    }
    [$viewerReadingStatus] = $http('viewer', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'sensor_id' => $sensorId, 'recorded_at' => '2026-12-29T02:30:00Z', 'values' => ['soil_moisture_pct' => 20],
    ], $write);
    [$workerReadingStatus] = $http('worker', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'sensor_id' => $sensorId, 'recorded_at' => '2026-12-29T02:30:00Z', 'values' => ['soil_moisture_pct' => 20],
    ], $write);
    $check(
        'single readings require a known sensor, ISO UTC time and numeric named values; viewers and workers cannot post',
        $validationFails === [] && $viewerReadingStatus === 403 && $workerReadingStatus === 403,
        json_encode($validationFails, JSON_UNESCAPED_SLASHES) . ", viewer {$viewerReadingStatus}, worker {$workerReadingStatus}",
    );

    /* ------------------------- single reading and latest --------------------- */
    [$readStatus, $reading, $rawReading] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'sensor_id' => $sensorId,
        'recorded_at' => '2026-12-29T02:30:00Z',
        'values' => ['soil_moisture_pct' => 20.5, 'soil_temp_c' => 18.6],
        'battery_pct' => 87,
        'signal' => -72,
    ], $write);
    $readingId = (int) ($reading['id'] ?? 0);
    [, $sensorAfterReading] = $http('manager', 'GET', $api . 'sensors&farm=' . $farm);
    $sensorLatest = null;
    foreach (is_array($sensorAfterReading) ? $sensorAfterReading : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $sensorId) {
            $sensorLatest = $row;
            break;
        }
    }
    $check(
        'a single reading is stored in UTC and becomes the sensor latest value',
        $readStatus === 201 && $readingId > 0
            && ($reading['recorded_at'] ?? '') === '2026-12-29T02:30:00Z'
            && (float) ($reading['values']['soil_moisture_pct'] ?? 0) === 20.5
            && (float) ($reading['values']['soil_temp_c'] ?? 0) === 18.6
            && (float) ($reading['battery_pct'] ?? 0) === 87.0 && (float) ($reading['signal'] ?? 0) === -72.0
            && (int) ($reading['alerts_created'] ?? -1) === 0
            && is_array($sensorLatest) && ($sensorLatest['last_seen_at'] ?? null) !== null
            && ($sensorLatest['last_reading_at'] ?? '') === '2026-12-29T02:30:00Z'
            && (float) ($sensorLatest['latest']['values']['soil_moisture_pct'] ?? 0) === 20.5,
        "read {$readStatus} {$rawReading}, sensor " . json_encode($sensorLatest, JSON_UNESCAPED_SLASHES),
    );

    $singleKey = 'single-' . $suffix;
    [$idem1Status, $idem1, $rawIdem1] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'sensor_id' => $sensorId, 'recorded_at' => '2026-12-29T02:45:00Z', 'values' => ['soil_moisture_pct' => 22],
    ], $write + ['Idempotency-Key' => $singleKey]);
    [$idem2Status, $idem2, $rawIdem2] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'sensor_id' => $sensorId, 'recorded_at' => '2026-12-29T02:45:00Z', 'values' => ['soil_moisture_pct' => 22],
    ], $write + ['Idempotency-Key' => $singleKey]);
    [, $historyAfterSingle] = $http('manager', 'GET', $api . 'sensor-readings&farm=' . $farm . '&sensor=' . $sensorId);
    $check(
        'a repeated single reading with the same Idempotency-Key returns the first result without a new row',
        $idem1Status === 201 && ($idem1['id'] ?? 0) === $idem2['id']
            && $idem2Status === 200 && ($idem2['duplicate'] ?? false) === true
            && is_array($historyAfterSingle) && count($historyAfterSingle) === 2
            && ($historyAfterSingle[0]['recorded_at'] ?? '') === '2026-12-29T02:45:00Z',
        "first {$idem1Status} {$rawIdem1}, repeat {$idem2Status} {$rawIdem2}, history " . count(is_array($historyAfterSingle) ? $historyAfterSingle : []),
    );

    /* ---------------------------- API tokens and batch ----------------------- */
    [$readTokenStatus, $readToken] = $http('manager', 'POST', $api . 'api-tokens&farm=' . $farm, [
        'label' => 'Sensor read ' . $suffix, 'scope' => 'read',
    ], $write);
    [$writeTokenStatus, $writeToken] = $http('manager', 'POST', $api . 'api-tokens&farm=' . $farm, [
        'label' => 'Sensor write ' . $suffix, 'scope' => 'write',
    ], $write);
    $readTokenValue = (string) ($readToken['token'] ?? '');
    $writeTokenValue = (string) ($writeToken['token'] ?? '');
    [$readTokenSensorsStatus, $readTokenSensors] = $http('token-read', 'GET', $api . 'sensors&farm=' . $farm, null, ['X-Farm-API-Token' => $readTokenValue]);
    [$readTokenWriteStatus, $readTokenWrite] = $http('token-read', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'device_id' => $device, 'recorded_at' => '2026-12-29T02:50:00Z', 'values' => ['soil_moisture_pct' => 23],
    ], ['X-Farm-API-Token' => $readTokenValue, 'X-Farm-Request' => '1']);
    [$batchStatus, $batch, $rawBatch] = $http('token-write', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'device_id' => $device,
        'readings' => [
            ['recorded_at' => '2026-12-29T03:00:00Z', 'values' => ['soil_moisture_pct' => 30, 'rain_mm' => 1.2], 'battery_pct' => 80, 'signal' => -70],
            ['recorded_at' => '2026-12-29T04:00:00Z', 'values' => ['soil_moisture_pct' => 50], 'battery_pct' => 79],
        ],
    ], ['X-Farm-API-Token' => $writeTokenValue, 'X-Farm-Request' => '1']);
    $batchKey = 'batch-' . $suffix;
    [$batchIdem1Status, $batchIdem1] = $http('token-write', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'device_id' => $device,
        'readings' => [
            ['recorded_at' => '2026-12-29T03:15:00Z', 'values' => ['soil_moisture_pct' => 31]],
            ['recorded_at' => '2026-12-29T03:45:00Z', 'values' => ['soil_moisture_pct' => 41]],
        ],
    ], ['X-Farm-API-Token' => $writeTokenValue, 'X-Farm-Request' => '1', 'Idempotency-Key' => $batchKey]);
    [$batchIdem2Status, $batchIdem2] = $http('token-write', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'device_id' => $device,
        'readings' => [
            ['recorded_at' => '2026-12-29T03:15:00Z', 'values' => ['soil_moisture_pct' => 31]],
            ['recorded_at' => '2026-12-29T03:45:00Z', 'values' => ['soil_moisture_pct' => 41]],
        ],
    ], ['X-Farm-API-Token' => $writeTokenValue, 'X-Farm-Request' => '1', 'Idempotency-Key' => $batchKey]);
    [$badKeyStatus] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'device_id' => $device, 'recorded_at' => '2026-12-29T03:05:00Z', 'values' => ['soil_moisture_pct' => 32],
    ], $write + ['Idempotency-Key' => 'bad key!']);
    [, $readingsAfterBatch] = $http('manager', 'GET', $api . 'sensor-readings&farm=' . $farm . '&sensor=' . $sensorId);
    $check(
        'an API write token posts a batch by device_id and a repeated batch key does not add rows; a read token cannot post',
        $readTokenStatus === 201 && $writeTokenStatus === 201 && $readTokenValue !== '' && $writeTokenValue !== ''
            && $readTokenSensorsStatus === 200 && is_array($readTokenSensors)
            && $readTokenWriteStatus === 403 && ($readTokenWrite['code'] ?? '') === 'forbidden_role'
            && $batchStatus === 201 && ($batch['created'] ?? 0) === 2 && count(is_array($batch['reading_ids'] ?? null) ? $batch['reading_ids'] : []) === 2
            && ($batch['device_id'] ?? '') === $device && ($batch['sensor_id'] ?? 0) === $sensorId
            && $batchIdem1Status === 201 && ($batchIdem1['created'] ?? 0) === 2
            && $batchIdem2Status === 200 && ($batchIdem2['duplicate'] ?? false) === true && ($batchIdem2['created'] ?? 0) === 2
            && $badKeyStatus === 400
            && is_array($readingsAfterBatch) && count($readingsAfterBatch) === 6,
        "tokens {$readTokenStatus}/{$writeTokenStatus}, read GET {$readTokenSensorsStatus}, read POST {$readTokenWriteStatus}, batch {$batchStatus} {$rawBatch}, idem {$batchIdem1Status}/{$batchIdem2Status}, bad key {$badKeyStatus}, readings " . count(is_array($readingsAfterBatch) ? $readingsAfterBatch : []),
    );

    /* -------------------------- batch validation and rollback ---------------- */
    $manyReadings = [];
    for ($i = 0; $i < 501; $i += 1) {
        $manyReadings[] = ['recorded_at' => '2026-12-29T06:00:00Z', 'values' => ['soil_moisture_pct' => 10]];
    }
    [$emptyBatchStatus] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, ['device_id' => $device, 'readings' => []], $write);
    [$largeBatchStatus] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, ['device_id' => $device, 'readings' => $manyReadings], $write);
    [$unknownBatchStatus] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'device_id' => 'missing-' . $suffix, 'readings' => [['recorded_at' => '2026-12-29T06:00:00Z', 'values' => ['soil_moisture_pct' => 10]]],
    ], $write);
    $countBeforeBadBatch = count(is_array($readingsAfterBatch) ? $readingsAfterBatch : []);
    [$badBatchStatus, $badBatch] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'device_id' => $device,
        'readings' => [
            ['recorded_at' => '2026-12-29T06:10:00Z', 'values' => ['soil_moisture_pct' => 44]],
            ['recorded_at' => '2026-12-29T06:20:00Z', 'values' => ['soil_moisture_pct' => 'bad']],
        ],
    ], $write);
    [, $readingsAfterBadBatch] = $http('manager', 'GET', $api . 'sensor-readings&farm=' . $farm . '&sensor=' . $sensorId);
    $check(
        'empty, too large and invalid batches are rejected and a bad item rolls back the whole batch',
        $emptyBatchStatus === 400 && $largeBatchStatus === 400 && $unknownBatchStatus === 404
            && $badBatchStatus === 400 && is_array($badBatch) && isset($badBatch['error'])
            && is_array($readingsAfterBadBatch) && count($readingsAfterBadBatch) === $countBeforeBadBatch,
        "empty {$emptyBatchStatus}, large {$largeBatchStatus}, unknown {$unknownBatchStatus}, bad {$badBatchStatus}, counts {$countBeforeBadBatch}/" . count(is_array($readingsAfterBadBatch) ? $readingsAfterBadBatch : []),
    );

    /* ------------------------------- history filters ------------------------- */
    [$rangeStatus, $rangeRows] = $http('manager', 'GET', $api . 'sensor-readings&farm=' . $farm . '&sensor=' . $sensorId . '&from=2026-12-29T03:00:00Z&to=2026-12-29T04:00:00Z');
    [$dayStatus, $dayRows] = $http('manager', 'GET', $api . 'sensor-readings&farm=' . $farm . '&device_id=' . rawurlencode($device) . '&from=2026-12-29&to=2026-12-29');
    [$limitStatus, $limitRows] = $http('manager', 'GET', $api . 'sensor-readings&farm=' . $farm . '&sensor=' . $sensorId . '&limit=1');
    [$unknownSensorStatus, $unknownSensorRows] = $http('manager', 'GET', $api . 'sensor-readings&farm=' . $farm . '&sensor=999999');
    [$badFromStatus] = $http('manager', 'GET', $api . 'sensor-readings&farm=' . $farm . '&from=nope');
    [$badLimitStatus] = $http('manager', 'GET', $api . 'sensor-readings&farm=' . $farm . '&limit=0');
    $rangeTimes = array_map(static fn (array $row): string => (string) ($row['recorded_at'] ?? ''), is_array($rangeRows) ? $rangeRows : []);
    $check(
        'reading history filters by sensor, device and time range, orders newest first and validates query values',
        $rangeStatus === 200 && is_array($rangeRows) && count($rangeRows) === 4
            && $rangeTimes === ['2026-12-29T04:00:00Z', '2026-12-29T03:45:00Z', '2026-12-29T03:15:00Z', '2026-12-29T03:00:00Z']
            && $dayStatus === 200 && is_array($dayRows) && count($dayRows) === 6
            && $limitStatus === 200 && is_array($limitRows) && count($limitRows) === 1
            && ($limitRows[0]['recorded_at'] ?? '') === '2026-12-29T04:00:00Z'
            && $unknownSensorStatus === 200 && is_array($unknownSensorRows) && $unknownSensorRows === []
            && $badFromStatus === 400 && $badLimitStatus === 400,
        "range {$rangeStatus} " . json_encode($rangeTimes) . ", day {$dayStatus} " . count(is_array($dayRows) ? $dayRows : []) . ", limit {$limitStatus}, unknown {$unknownSensorStatus}, bad from {$badFromStatus}, bad limit {$badLimitStatus}",
    );

    /* ------------------------- thresholds and alerts ------------------------- */
    $thresholdCases = [
        'no sensor' => [['metric' => 'soil_moisture_pct', 'low_limit' => 10], 400],
        'unknown sensor' => [['sensor_id' => 999999, 'metric' => 'soil_moisture_pct', 'low_limit' => 10], 404],
        'missing metric' => [['sensor_id' => $sensorId, 'low_limit' => 10], 400],
        'bad metric' => [['sensor_id' => $sensorId, 'metric' => 'bad metric', 'low_limit' => 10], 400],
        'no limits' => [['sensor_id' => $sensorId, 'metric' => 'soil_moisture_pct'], 400],
        'low above high' => [['sensor_id' => $sensorId, 'metric' => 'soil_moisture_pct', 'low_limit' => 90, 'high_limit' => 80], 400],
        'text low' => [['sensor_id' => $sensorId, 'metric' => 'soil_moisture_pct', 'low_limit' => 'low'], 400],
    ];
    $thresholdFails = [];
    foreach ($thresholdCases as $label => [$payload, $expected]) {
        [$status, $data] = $http('editor', 'POST', $api . 'sensor-thresholds&farm=' . $farm, $payload, $write);
        if ($status !== $expected) {
            $thresholdFails[$label] = [$status, $data];
        }
    }
    [$viewerThresholdStatus] = $http('viewer', 'POST', $api . 'sensor-thresholds&farm=' . $farm, [
        'sensor_id' => $sensorId, 'metric' => 'rain_mm', 'high_limit' => 50,
    ], $write);
    [$thresholdStatus, $threshold, $rawThreshold] = $http('editor', 'POST', $api . 'sensor-thresholds&farm=' . $farm, [
        'sensor_id' => $sensorId, 'metric' => 'soil_moisture_pct', 'low_limit' => 25, 'high_limit' => 80,
    ], $write);
    $thresholdId = (int) ($threshold['id'] ?? 0);
    [$thresholdUpdateStatus, $thresholdUpdated, $rawThresholdUpdated] = $http('editor', 'POST', $api . 'sensor-thresholds&farm=' . $farm, [
        'sensor_id' => $sensorId, 'metric' => 'soil_moisture_pct', 'high_limit' => 85,
    ], $write);
    [$thresholdStaleStatus, $thresholdStale] = $http('editor', 'POST', $api . 'sensor-thresholds&farm=' . $farm, [
        'sensor_id' => $sensorId, 'metric' => 'soil_moisture_pct', 'high_limit' => 95, 'base_version' => 1,
    ], $write);
    [$tempThresholdStatus, $tempThreshold] = $http('editor', 'POST', $api . 'sensor-thresholds&farm=' . $farm, [
        'sensor_id' => $sensorId, 'metric' => 'soil_temp_c', 'high_limit' => 30,
    ], $write);
    $tempThresholdId = (int) ($tempThreshold['id'] ?? 0);
    [, $thresholdList] = $http('manager', 'GET', $api . 'sensor-thresholds&farm=' . $farm . '&sensor=' . $sensorId);
    $check(
        'thresholds validate, upsert by sensor and metric, keep version history and only editors and managers can set them',
        $thresholdFails === [] && $viewerThresholdStatus === 403
            && $thresholdStatus === 201 && $thresholdId > 0 && (float) ($threshold['low_limit'] ?? 0) === 25.0
            && (float) ($threshold['high_limit'] ?? 0) === 80.0 && (int) ($threshold['version'] ?? 0) === 1
            && $thresholdUpdateStatus === 200 && (int) ($thresholdUpdated['id'] ?? 0) === $thresholdId
            && (float) ($thresholdUpdated['low_limit'] ?? 0) === 25.0 && (float) ($thresholdUpdated['high_limit'] ?? 0) === 85.0
            && (int) ($thresholdUpdated['version'] ?? 0) === 2
            && $thresholdStaleStatus === 409 && ($thresholdStale['code'] ?? '') === 'stale_version'
            && $tempThresholdStatus === 201 && $tempThresholdId > 0
            && is_array($thresholdList) && count($thresholdList) === 2,
        json_encode($thresholdFails, JSON_UNESCAPED_SLASHES) . ", viewer {$viewerThresholdStatus}, create {$thresholdStatus} {$rawThreshold}, update {$thresholdUpdateStatus} {$rawThresholdUpdated}, stale {$thresholdStaleStatus}, temp {$tempThresholdStatus}, list " . count(is_array($thresholdList) ? $thresholdList : []),
    );

    [$lowStatus, $lowReading] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'sensor_id' => $sensorId, 'recorded_at' => '2026-12-29T05:00:00Z', 'values' => ['soil_moisture_pct' => 20],
    ], $write);
    $lowReadingId = (int) ($lowReading['id'] ?? 0);
    [, $openAlerts] = $http('manager', 'GET', $api . 'sensor-alerts&farm=' . $farm . '&sensor=' . $sensorId);
    $lowAlert = is_array($openAlerts) && isset($openAlerts[0]) ? $openAlerts[0] : null;
    [$lowAgainStatus, $lowAgain] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'sensor_id' => $sensorId, 'recorded_at' => '2026-12-29T05:10:00Z', 'values' => ['soil_moisture_pct' => 21],
    ], $write);
    [, $openAfterLowAgain] = $http('manager', 'GET', $api . 'sensor-alerts&farm=' . $farm . '&sensor=' . $sensorId);
    [$normalStatus, $normalReading] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'sensor_id' => $sensorId, 'recorded_at' => '2026-12-29T05:20:00Z', 'values' => ['soil_moisture_pct' => 50],
    ], $write);
    [, $openAfterNormal] = $http('manager', 'GET', $api . 'sensor-alerts&farm=' . $farm . '&sensor=' . $sensorId);
    [, $resolvedAlerts] = $http('manager', 'GET', $api . 'sensor-alerts&farm=' . $farm . '&sensor=' . $sensorId . '&status=resolved');
    $resolvedLow = null;
    foreach (is_array($resolvedAlerts) ? $resolvedAlerts : [] as $row) {
        if ((int) ($row['id'] ?? 0) === (int) ($lowAlert['id'] ?? 0)) {
            $resolvedLow = $row;
            break;
        }
    }
    $check(
        'a low reading opens one alert, another low reading keeps one open alert and a normal reading resolves it',
        $lowStatus === 201 && ($lowReading['alerts_created'] ?? 0) === 1
            && is_array($lowAlert) && ($lowAlert['status'] ?? '') === 'open' && ($lowAlert['level'] ?? '') === 'low'
            && ($lowAlert['metric'] ?? '') === 'soil_moisture_pct' && (float) ($lowAlert['value'] ?? 0) === 20.0
            && (float) ($lowAlert['threshold_value'] ?? 0) === 25.0 && (int) ($lowAlert['reading_id'] ?? 0) === $lowReadingId
            && ($lowAlert['sensor_name'] ?? '') === 'North weather station ' . $suffix && ($lowAlert['device_id'] ?? '') === $device
            && $lowAgainStatus === 201 && ($lowAgain['alerts_created'] ?? -1) === 0
            && is_array($openAfterLowAgain) && count($openAfterLowAgain) === 1
            && $normalStatus === 201 && ($normalReading['alerts_created'] ?? -1) === 0
            && is_array($openAfterNormal) && $openAfterNormal === []
            && is_array($resolvedLow) && ($resolvedLow['status'] ?? '') === 'resolved' && ($resolvedLow['resolved_at'] ?? null) !== null,
        "low {$lowStatus} alert " . json_encode($lowAlert, JSON_UNESCAPED_SLASHES) . ", again " . json_encode($lowAgain) . ", normal {$normalStatus} " . json_encode($normalReading) . ", open " . count(is_array($openAfterNormal) ? $openAfterNormal : []) . ", resolved " . json_encode($resolvedLow, JSON_UNESCAPED_SLASHES),
    );

    [$highStatus, $highReading, $rawHigh] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'sensor_id' => $sensorId, 'recorded_at' => '2026-12-29T05:30:00Z', 'values' => ['soil_moisture_pct' => 90],
    ], $write);
    [, $openHighAlerts] = $http('manager', 'GET', $api . 'sensor-alerts&farm=' . $farm . '&sensor=' . $sensorId);
    $highAlert = is_array($openHighAlerts) && isset($openHighAlerts[0]) ? $openHighAlerts[0] : null;
    [$badAlertStatus] = $http('manager', 'GET', $api . 'sensor-alerts&farm=' . $farm . '&status=weird');
    [$editorThresholdDeleteStatus, $editorThresholdDelete] = $http('editor', 'DELETE', $api . 'sensor-thresholds&farm=' . $farm . '&id=' . $tempThresholdId, null, $write);
    [$managerThresholdDeleteStatus] = $http('manager', 'DELETE', $api . 'sensor-thresholds&farm=' . $farm . '&id=' . $tempThresholdId, null, $write);
    [$missingThresholdDeleteStatus] = $http('manager', 'DELETE', $api . 'sensor-thresholds&farm=' . $farm . '&id=' . $tempThresholdId, null, $write);
    [, $thresholdsAfterDelete] = $http('manager', 'GET', $api . 'sensor-thresholds&farm=' . $farm . '&sensor=' . $sensorId);
    $check(
        'a high reading opens a high alert with the updated limit and only a manager can delete a threshold',
        $highStatus === 201 && ($highReading['alerts_created'] ?? 0) === 1
            && is_array($highAlert) && ($highAlert['status'] ?? '') === 'open' && ($highAlert['level'] ?? '') === 'high'
            && (float) ($highAlert['value'] ?? 0) === 90.0 && (float) ($highAlert['threshold_value'] ?? 0) === 85.0
            && $badAlertStatus === 400
            && $editorThresholdDeleteStatus === 403 && ($editorThresholdDelete['code'] ?? '') === 'forbidden_role'
            && $managerThresholdDeleteStatus === 204 && $missingThresholdDeleteStatus === 404
            && is_array($thresholdsAfterDelete) && count($thresholdsAfterDelete) === 1
            && ($thresholdsAfterDelete[0]['metric'] ?? '') === 'soil_moisture_pct',
        "high {$highStatus} {$rawHigh} alert " . json_encode($highAlert, JSON_UNESCAPED_SLASHES) . ", bad status {$badAlertStatus}, editor delete {$editorThresholdDeleteStatus}, manager delete {$managerThresholdDeleteStatus}, missing {$missingThresholdDeleteStatus}, left " . json_encode($thresholdsAfterDelete, JSON_UNESCAPED_SLASHES),
    );

    /* ------------------------------ cascade delete --------------------------- */
    $secondDevice = 'soil-02-' . $suffix;
    [$secondStatus, $secondSensor] = $http('editor', 'POST', $api . 'sensors&farm=' . $farm, [
        'device_id' => $secondDevice, 'name' => 'Soil probe ' . $suffix, 'sensor_type' => 'soil', 'units' => ['soil_moisture_pct' => '%'],
    ], $write);
    $secondId = (int) ($secondSensor['id'] ?? 0);
    [$secondThresholdStatus] = $http('editor', 'POST', $api . 'sensor-thresholds&farm=' . $farm, [
        'sensor_id' => $secondId, 'metric' => 'soil_moisture_pct', 'low_limit' => 30,
    ], $write);
    [$secondReadingStatus, $secondReading] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'sensor_id' => $secondId, 'recorded_at' => '2026-12-29T07:00:00Z', 'values' => ['soil_moisture_pct' => 10],
    ], $write);
    $secondAlertCount = 0;
    [, $secondAlertsBefore] = $http('manager', 'GET', $api . 'sensor-alerts&farm=' . $farm . '&sensor=' . $secondId . '&status=all');
    if (is_array($secondAlertsBefore)) {
        $secondAlertCount = count($secondAlertsBefore);
    }
    [$secondDeleteStatus] = $http('manager', 'DELETE', $api . 'sensors&farm=' . $farm . '&id=' . $secondId, null, $write);
    [, $secondListAfter] = $http('manager', 'GET', $api . 'sensors&farm=' . $farm);
    $secondRemains = false;
    foreach (is_array($secondListAfter) ? $secondListAfter : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $secondId) {
            $secondRemains = true;
            break;
        }
    }
    [, $secondReadingsAfter] = $http('manager', 'GET', $api . 'sensor-readings&farm=' . $farm . '&sensor=' . $secondId);
    [, $secondThresholdsAfter] = $http('manager', 'GET', $api . 'sensor-thresholds&farm=' . $farm . '&sensor=' . $secondId);
    [, $secondAlertsAfter] = $http('manager', 'GET', $api . 'sensor-alerts&farm=' . $farm . '&sensor=' . $secondId . '&status=all');
    $check(
        'deleting a sensor removes its readings, thresholds and alerts',
        $secondStatus === 201 && $secondId > 0 && $secondThresholdStatus === 201
            && $secondReadingStatus === 201 && ($secondReading['alerts_created'] ?? 0) === 1 && $secondAlertCount === 1
            && $secondDeleteStatus === 204 && !$secondRemains
            && is_array($secondReadingsAfter) && $secondReadingsAfter === []
            && is_array($secondThresholdsAfter) && $secondThresholdsAfter === []
            && is_array($secondAlertsAfter) && $secondAlertsAfter === [],
        "create {$secondStatus}/{$secondId}, threshold {$secondThresholdStatus}, reading {$secondReadingStatus}, alerts {$secondAlertCount}, delete {$secondDeleteStatus}, remains " . ($secondRemains ? 'yes' : 'no'),
    );

    /* ------------------------------ share links ----------------------------- */
    [$shareStatus, $share] = $http('manager', 'POST', $api . 'share&farm=' . $farm, [
        'expires_days' => 0, 'label' => 'Sensor share ' . $suffix,
    ], $write);
    $shareToken = (string) ($share['token'] ?? '');
    $shareReadStatuses = [];
    $shareWriteStatuses = [];
    foreach ([
        'sensors' => ['GET', $api . 'sensors&farm=' . $farm, ['device_id' => 'shared-' . $suffix]],
        'sensor-readings' => ['GET', $api . 'sensor-readings&farm=' . $farm, ['device_id' => $device, 'recorded_at' => '2026-12-29T08:00:00Z', 'values' => ['soil_moisture_pct' => 1]]],
        'sensor-thresholds' => ['GET', $api . 'sensor-thresholds&farm=' . $farm, ['sensor_id' => $sensorId, 'metric' => 'rain_mm', 'low_limit' => 1]],
        'sensor-alerts' => ['GET', $api . 'sensor-alerts&farm=' . $farm, []],
    ] as $case => $entry) {
        [, $read] = $http('shareguest', 'GET', $entry[1] . '&share=' . rawurlencode($shareToken));
        [, $writeAttempt] = $http('shareguest', 'POST', $entry[1] . '&share=' . rawurlencode($shareToken), $entry[2], $write);
        $shareReadStatuses[$case] = [$read['code'] ?? '', $read['error'] ?? ''];
        $shareWriteStatuses[$case] = [$writeAttempt['code'] ?? '', $writeAttempt['error'] ?? ''];
    }
    $shareReadsBlocked = true;
    $shareWritesBlocked = true;
    foreach (['sensors', 'sensor-readings', 'sensor-thresholds', 'sensor-alerts'] as $case) {
        if (($shareReadStatuses[$case][0] ?? '') !== 'forbidden_role') {
            $shareReadsBlocked = false;
        }
        if (($shareWriteStatuses[$case][0] ?? '') !== 'share_read_only') {
            $shareWritesBlocked = false;
        }
    }
    $check(
        'share links cannot read or write sensors, readings, thresholds or alerts',
        $shareStatus === 201 && $shareToken !== '' && $shareReadsBlocked && $shareWritesBlocked,
        "share {$shareStatus}, reads " . json_encode($shareReadStatuses, JSON_UNESCAPED_SLASHES)
            . ', writes ' . json_encode($shareWriteStatuses, JSON_UNESCAPED_SLASHES),
    );

    /* ------------------------------ backup restore -------------------------- */
    $highAlertId = (int) ($highAlert['id'] ?? 0);
    [$ackStatus, $ackedBeforeBackup] = $http('manager', 'PATCH', $api . 'sensor-alerts&farm=' . $farm . '&id=' . $highAlertId, [
        'action' => 'acknowledge', 'note' => 'Checked the pump.',
    ], $write);
    [$backupStatus, $backupData] = $http('manager', 'GET', $api . 'backup&farm=' . $farm);
    $backupSensors = is_array($backupData['sensors'] ?? null) ? $backupData['sensors'] : [];
    $backupReadings = is_array($backupData['sensor_readings'] ?? null) ? $backupData['sensor_readings'] : [];
    $backupThresholds = is_array($backupData['sensor_thresholds'] ?? null) ? $backupData['sensor_thresholds'] : [];
    $backupAlerts = is_array($backupData['sensor_alerts'] ?? null) ? $backupData['sensor_alerts'] : [];
    [$restoreStatus, $restored, $rawRestore] = $http('manager', 'POST', $api . 'backup&farm=' . $farm, is_array($backupData) ? $backupData : [], $write);
    [, $restoredSensors] = $http('manager', 'GET', $api . 'sensors&farm=' . $farm);
    $restoredSensor = null;
    foreach (is_array($restoredSensors) ? $restoredSensors : [] as $row) {
        if (($row['device_id'] ?? '') === $device) {
            $restoredSensor = $row;
            break;
        }
    }
    $restoredSensorId = (int) ($restoredSensor['id'] ?? 0);
    [, $restoredReadings] = $http('manager', 'GET', $api . 'sensor-readings&farm=' . $farm . '&sensor=' . $restoredSensorId);
    [, $restoredThresholds] = $http('manager', 'GET', $api . 'sensor-thresholds&farm=' . $farm . '&sensor=' . $restoredSensorId);
    [, $restoredOpenAlerts] = $http('manager', 'GET', $api . 'sensor-alerts&farm=' . $farm . '&sensor=' . $restoredSensorId . '&status=open');
    [, $restoredAllAlerts] = $http('manager', 'GET', $api . 'sensor-alerts&farm=' . $farm . '&sensor=' . $restoredSensorId . '&status=all');
    $restoredLatest = null;
    if (is_array($restoredReadings) && isset($restoredReadings[0])) {
        $restoredLatest = $restoredReadings[0];
    }
    $restoredOpenHigh = null;
    foreach (is_array($restoredOpenAlerts) ? $restoredOpenAlerts : [] as $row) {
        if (($row['level'] ?? '') === 'high' && ($row['metric'] ?? '') === 'soil_moisture_pct') {
            $restoredOpenHigh = $row;
            break;
        }
    }
    $restoredThreshold = null;
    foreach (is_array($restoredThresholds) ? $restoredThresholds : [] as $row) {
        if (($row['metric'] ?? '') === 'soil_moisture_pct') {
            $restoredThreshold = $row;
            break;
        }
    }
    $check(
        'backup export and restore keep sensors, readings, thresholds and open and resolved alerts with new IDs',
        $backupStatus === 200 && count($backupSensors) >= 1 && count($backupReadings) >= 10
            && count($backupThresholds) >= 1 && count($backupAlerts) >= 2
            && $restoreStatus === 200 && is_array($restoredSensor) && $restoredSensorId > 0
            && (int) ($restoredSensor['open_alerts'] ?? 0) === 1
            && is_array($restoredLatest) && ($restoredLatest['recorded_at'] ?? '') === '2026-12-29T05:30:00Z'
            && (float) ($restoredLatest['values']['soil_moisture_pct'] ?? 0) === 90.0
            && is_array($restoredThreshold) && (float) ($restoredThreshold['low_limit'] ?? 0) === 25.0
            && (float) ($restoredThreshold['high_limit'] ?? 0) === 85.0
            && is_array($restoredOpenHigh) && (int) ($restoredOpenHigh['sensor_id'] ?? 0) === $restoredSensorId
            && (int) ($restoredOpenHigh['reading_id'] ?? 0) === (int) ($restoredLatest['id'] ?? -1)
            && $ackStatus === 200 && is_array($ackedBeforeBackup) && ($ackedBeforeBackup['acknowledged_by'] ?? '') !== ''
            && ($ackedBeforeBackup['note'] ?? '') === 'Checked the pump.'
            && ($restoredOpenHigh['acknowledged_by'] ?? '') !== '' && ($restoredOpenHigh['note'] ?? '') === 'Checked the pump.'
            && is_array($restoredAllAlerts) && count($restoredAllAlerts) === 2
            && count(is_array($restoredReadings) ? $restoredReadings : []) === 10,
        "backup {$backupStatus} sensors " . count($backupSensors) . " readings " . count($backupReadings) . " thresholds " . count($backupThresholds) . " alerts " . count($backupAlerts)
            . ", restore {$restoreStatus} {$rawRestore}, sensor " . json_encode($restoredSensor, JSON_UNESCAPED_SLASHES)
            . ', latest ' . json_encode($restoredLatest, JSON_UNESCAPED_SLASHES)
            . ', threshold ' . json_encode($restoredThreshold, JSON_UNESCAPED_SLASHES)
            . ', open high ' . json_encode($restoredOpenHigh, JSON_UNESCAPED_SLASHES)
            . ', all alerts ' . count(is_array($restoredAllAlerts) ? $restoredAllAlerts : []),
    );

    /* ---------------- position, conversions, derived values and health ------ */
    $derivedDevice = 'derived-01-' . $suffix;
    [$derivedStatus, $derivedSensor, $rawDerived] = $http('manager', 'POST', $api . 'sensors&farm=' . $farm, [
        'device_id' => $derivedDevice,
        'name' => 'Derived sensor ' . $suffix,
        'sensor_type' => 'weather',
        'lat' => -37.6543,
        'lng' => 144.7543,
        'stale_after_minutes' => 1,
        'units' => ['temp_raw' => 'C', 'humidity' => '%', 'pressure_kpa' => 'kPa'],
        'conversions' => [
            'temp_raw' => ['target' => 'temperature', 'scale' => 1, 'offset' => 0, 'unit' => 'C'],
            'humidity' => ['target' => 'humidity', 'scale' => 1, 'offset' => 0, 'unit' => '%'],
            'pressure_kpa' => ['target' => 'pressure_hpa', 'scale' => 10, 'offset' => 0, 'unit' => 'hPa'],
        ],
    ], $write);
    $derivedId = (int) ($derivedSensor['id'] ?? 0);
    [$derivedThreshStatus] = $http('manager', 'POST', $api . 'sensor-thresholds&farm=' . $farm, [
        'sensor_id' => $derivedId, 'metric' => 'pressure_hpa', 'high_limit' => 900,
    ], $write);
    [$derivedBatchStatus, $derivedBatch, $rawDerivedBatch] = $http('editor', 'POST', $api . 'sensor-readings&farm=' . $farm, [
        'sensor_id' => $derivedId,
        'readings' => [
            ['recorded_at' => '2026-12-29T09:00:00Z', 'values' => ['temp_raw' => 20, 'humidity' => 50, 'pressure_kpa' => 100.5], 'battery_pct' => 10, 'signal' => -110],
            ['recorded_at' => '2026-12-29T08:00:00Z', 'values' => ['temp_raw' => 10, 'humidity' => 100, 'pressure_kpa' => 99.5]],
            ['recorded_at' => '2026-12-29T07:00:00Z', 'values' => ['temp_raw' => -243.12, 'humidity' => 50, 'pressure_kpa' => 98]],
        ],
    ], $write);
    [, $derivedReadings] = $http('manager', 'GET', $api . 'sensor-readings&farm=' . $farm . '&sensor=' . $derivedId);
    [, $derivedList] = $http('manager', 'GET', $api . 'sensors&farm=' . $farm);
    $derivedListed = null;
    foreach (is_array($derivedList) ? $derivedList : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $derivedId) {
            $derivedListed = $row;
            break;
        }
    }
    $latestDerived = is_array($derivedReadings) && isset($derivedReadings[0]) ? $derivedReadings[0] : null;
    $earlierDerived = is_array($derivedReadings) && isset($derivedReadings[1]) ? $derivedReadings[1] : null;
    $coldDerived = is_array($derivedReadings) && isset($derivedReadings[2]) ? $derivedReadings[2] : null;
    $derivedHealthCodes = array_column(is_array($derivedListed['health'] ?? null) ? $derivedListed['health'] : [], 'code');
    $derivedReadingIds = is_array($derivedBatch['reading_ids'] ?? null) ? $derivedBatch['reading_ids'] : [];
    $check(
        'sensor position, conversions, derived dew point and stale health are saved and batch readings are applied in time order',
        $derivedStatus === 201 && $derivedId > 0 && $derivedThreshStatus === 201
            && (float) ($derivedSensor['lat'] ?? 0) === -37.6543 && (float) ($derivedSensor['lng'] ?? 0) === 144.7543
            && (int) ($derivedSensor['stale_after_minutes'] ?? 0) === 1
            && (int) ($derivedSensor['stale_after_minutes'] ?? 0) === 1
            && ($derivedSensor['conversions']['pressure_kpa']['target'] ?? '') === 'pressure_hpa'
            && ($derivedSensor['conversions']['pressure_kpa']['unit'] ?? '') === 'hPa'
            && $derivedBatchStatus === 201 && ($derivedBatch['created'] ?? 0) === 3 && ($derivedBatch['alerts_created'] ?? 0) === 1
            && count($derivedReadingIds) === 3 && (int) $derivedReadingIds[0] < (int) $derivedReadingIds[1]
            && is_array($latestDerived) && ($latestDerived['recorded_at'] ?? '') === '2026-12-29T09:00:00Z'
            && (int) ($latestDerived['id'] ?? 0) === (int) $derivedReadingIds[2]
            && (float) ($latestDerived['values']['temperature'] ?? 0) === 20.0
            && (float) ($latestDerived['values']['humidity'] ?? 0) === 50.0
            && (float) ($latestDerived['values']['pressure_hpa'] ?? 0) === 1005.0
            && abs((float) ($latestDerived['values']['dew_point_c'] ?? 0) - 9.26) < 0.05
            && is_array($earlierDerived) && ($earlierDerived['recorded_at'] ?? '') === '2026-12-29T08:00:00Z'
            && (float) ($earlierDerived['values']['dew_point_c'] ?? 0) === 10.0
            && is_array($coldDerived) && !array_key_exists('dew_point_c', $coldDerived['values'])
            && is_array($derivedListed) && in_array('stale', $derivedHealthCodes, true)
            && in_array('low_battery', $derivedHealthCodes, true) && in_array('weak_signal', $derivedHealthCodes, true)
            && ($derivedListed['health_status'] ?? '') === 'stale',
        "create {$derivedStatus} {$rawDerived}, batch {$derivedBatchStatus} {$rawDerivedBatch}, readings " . json_encode($derivedReadings, JSON_UNESCAPED_SLASHES) . ', listed ' . json_encode($derivedListed, JSON_UNESCAPED_SLASHES),
    );

    /* -------------------- alert actions, snooze and CSV ---------------------- */
    [, $derivedAlerts] = $http('manager', 'GET', $api . 'sensor-alerts&farm=' . $farm . '&sensor=' . $derivedId);
    $derivedAlert = is_array($derivedAlerts) && isset($derivedAlerts[0]) ? $derivedAlerts[0] : null;
    $derivedAlertId = (int) ($derivedAlert['id'] ?? 0);
    [$viewerAlertPatchStatus] = $http('viewer', 'PATCH', $api . 'sensor-alerts&farm=' . $farm . '&id=' . $derivedAlertId, ['action' => 'resolve'], $write);
    [$ackActionStatus, $ackAlert] = $http('manager', 'PATCH', $api . 'sensor-alerts&farm=' . $farm . '&id=' . $derivedAlertId, [
        'action' => 'acknowledge', 'note' => 'Pump check',
    ], $write);
    [, $derivedThresholdsForDigest] = $http('manager', 'GET', $api . 'sensor-thresholds&farm=' . $farm . '&sensor=' . $derivedId);
    $setup->setFarm($farm);
    $setup->setActor('manager');
    $digestBeforeSnooze = $setup->notificationDigest();
    $sensorDigestHasAlert = static function (array $items) use ($derivedId): bool {
        foreach ($items as $item) {
            if (is_array($item) && ($item['kind'] ?? '') === 'sensor'
                && str_starts_with((string) ($item['title'] ?? ''), 'Sensor alert:')
                && (int) ($item['sensor_id'] ?? 0) === $derivedId) {
                return true;
            }
        }
        return false;
    };
    [$snoozeActionStatus, $snoozedAlert] = $http('manager', 'PATCH', $api . 'sensor-alerts&farm=' . $farm . '&id=' . $derivedAlertId, [
        'action' => 'snooze', 'hours' => 2, 'note' => 'Pump check',
    ], $write);
    $digestAfterSnooze = $setup->notificationDigest();
    [$resolveActionStatus, $resolvedAlert] = $http('manager', 'PATCH', $api . 'sensor-alerts&farm=' . $farm . '&id=' . $derivedAlertId, [
        'action' => 'resolve', 'note' => 'Pump check done',
    ], $write);
    [$badActionStatus] = $http('manager', 'PATCH', $api . 'sensor-alerts&farm=' . $farm . '&id=' . $derivedAlertId, ['action' => 'weird'], $write);
    $check(
        'sensor alerts can be acknowledged, snoozed and resolved, and snoozed alerts leave the digest',
        is_array($derivedAlert) && $derivedAlertId > 0 && $viewerAlertPatchStatus === 403
            && $ackActionStatus === 200 && is_array($ackAlert) && ($ackAlert['acknowledged_at'] ?? null) !== null
            && ($ackAlert['acknowledged_by'] ?? '') !== '' && ($ackAlert['note'] ?? '') === 'Pump check'
            && ($ackAlert['snoozed'] ?? true) === false && $sensorDigestHasAlert($digestBeforeSnooze)
            && $snoozeActionStatus === 200 && is_array($snoozedAlert) && ($snoozedAlert['snoozed'] ?? false) === true
            && ($snoozedAlert['snoozed_until'] ?? null) !== null && !$sensorDigestHasAlert($digestAfterSnooze)
            && $resolveActionStatus === 200 && ($resolvedAlert['status'] ?? '') === 'resolved'
            && ($resolvedAlert['resolved_at'] ?? null) !== null && ($resolvedAlert['snoozed'] ?? true) === false
            && $badActionStatus === 400,
        "alert " . json_encode($derivedAlert, JSON_UNESCAPED_SLASHES) . ", viewer {$viewerAlertPatchStatus}, ack {$ackActionStatus} " . json_encode($ackAlert, JSON_UNESCAPED_SLASHES)
            . ", snooze {$snoozeActionStatus} " . json_encode($snoozedAlert, JSON_UNESCAPED_SLASHES) . ', digest before ' . ($sensorDigestHasAlert($digestBeforeSnooze) ? 'yes' : 'no') . ', after ' . ($sensorDigestHasAlert($digestAfterSnooze) ? 'yes' : 'no')
            . ", resolve {$resolveActionStatus} " . json_encode($resolvedAlert, JSON_UNESCAPED_SLASHES) . ", bad {$badActionStatus},",
    );

    [$readingsCsvStatus, , $readingsCsv] = $http('manager', 'GET', '/api.php?resource=export&farm=' . $farm . '&type=sensor-readings&sensor=' . $derivedId . '&from=2026-12-29T08:30:00Z');
    [$alertsCsvStatus, , $alertsCsv] = $http('manager', 'GET', '/api.php?resource=export&farm=' . $farm . '&type=sensor-alerts&sensor=' . $derivedId . '&status=all');
    [$badExportStatus] = $http('manager', 'GET', '/api.php?resource=export&farm=' . $farm . '&type=sensor-alerts&status=weird');
    $check(
        'CSV export covers sensor readings and sensor alerts with derived values, alert notes and working filters',
        $readingsCsvStatus === 200 && str_contains($readingsCsv, 'sensor_id,sensor_name,device_id,recorded_at')
            && str_contains($readingsCsv, 'pressure_hpa') && str_contains($readingsCsv, 'dew_point_c') && str_contains($readingsCsv, $derivedDevice)
            && !str_contains($readingsCsv, $device) && !str_contains($readingsCsv, '2026-12-29T08:00:00Z')
            && $alertsCsvStatus === 200 && str_contains($alertsCsv, 'acknowledged_at,acknowledged_by,snoozed_until,note')
            && str_contains($alertsCsv, 'Pump check done') && str_contains($alertsCsv, 'resolved')
            && !str_contains($alertsCsv, $device) && $badExportStatus === 400,
        "readings {$readingsCsvStatus} " . substr($readingsCsv, 0, 260) . ", alerts {$alertsCsvStatus} " . substr($alertsCsv, 0, 260) . ", bad {$badExportStatus}",
    );

    /* -------------------- scheduled sensor source settings ------------------- */
    $sourceSaved = $setup->saveSensorSourceSettings([
        'enabled' => false, 'provider' => 'open-meteo', 'country' => 'au', 'limit' => 5,
        'lat' => -37.65, 'lng' => 144.75, 'interval_minutes' => 30,
    ]);
    $sourceSkipped = $setup->importSensorSource(false);
    $sourceForceSkipped = $setup->importSensorSource(true);
    $sourceBad = '';
    try {
        $setup->saveSensorSourceSettings(['provider' => 'weird']);
    } catch (Throwable $error) {
        $sourceBad = $error->getMessage();
    }
    $check(
        'sensor source settings validate, save and skip the scheduled import when off',
        ($sourceSaved['provider'] ?? '') === 'open-meteo' && ($sourceSaved['country'] ?? '') === 'AU'
            && (int) ($sourceSaved['limit'] ?? 0) === 5 && (int) ($sourceSaved['interval_minutes'] ?? 0) === 30
            && (float) ($sourceSaved['lat'] ?? 0) === -37.65 && ($sourceSaved['enabled'] ?? true) === false
            && ($sourceSaved['due'] ?? true) === false
            && !empty($sourceSkipped['skipped']) && ($sourceSkipped['created'] ?? -1) === 0
            && !empty($sourceForceSkipped['skipped']) && ($sourceForceSkipped['created'] ?? -1) === 0
            && $sourceBad !== '',
        json_encode($sourceSaved, JSON_UNESCAPED_SLASHES) . ' skipped ' . json_encode($sourceSkipped, JSON_UNESCAPED_SLASHES)
            . ' force skipped ' . json_encode($sourceForceSkipped, JSON_UNESCAPED_SLASHES) . ' bad ' . $sourceBad,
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
echo 'All ' . count($checks) . " sensor API checks passed.\n";
