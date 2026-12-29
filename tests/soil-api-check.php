<?php
declare(strict_types=1);

/*
 * Focused real-API check for area monitoring sections, soil tests, soil
 * applications and the soil nutrition summary.
 * Run: php tests/soil-api-check.php
 *
 * It starts its own temporary database and PHP server with manager, editor,
 * worker and viewer users. It checks validation, permissions, CSRF and the
 * lime, nutrient and yield summary, then removes everything it made. It never
 * opens the farm database.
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
$tempDb = 'pasture_soil_api_check_' . bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . '/farm-soil-api-check-' . bin2hex(random_bytes(4));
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
    $env['FARM_SESSION_NAME'] = 'farm_soil_api_check_' . bin2hex(random_bytes(3));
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
    $points = [[-37.65, 144.75], [-37.65, 144.7512], [-37.649, 144.7512], [-37.649, 144.75]];
    [$status, $feature, $raw] = $http('manager', 'POST', '/api.php?resource=features&farm=' . $farm, [
        'name' => 'Soil API paddock ' . $suffix, 'category' => 'pasture', 'crop_type' => '',
        'fence_type' => '', 'color' => '#8a9a5b', 'notes' => 'Temporary soil API check.',
        'points' => $points, 'gates' => [],
    ], $write);
    $areaId = (int) ($feature['id'] ?? 0);
    $areaHa = round(((float) ($feature['area_sqm'] ?? 0)) / 10000, 4);
    $check('the API creates a temporary area for soil checks', $status === 201 && $areaId > 0 && $areaHa > 0, "status {$status}, body {$raw}");

    /* Area monitoring sections: validation, CSRF, create, edit and permissions. */
    $badSectionStatuses = [];
    foreach ([
        ['section_type' => 'other', 'severity' => 3, 'lat' => -37.6495, 'lng' => 144.7506, 'width_m' => 10, 'height_m' => 10],
        ['section_type' => 'pest', 'severity' => 3, 'lat' => -37.648, 'lng' => 144.7506, 'width_m' => 10, 'height_m' => 10],
        ['section_type' => 'pest', 'severity' => 3, 'lat' => -37.6495, 'lng' => 144.7506, 'width_m' => 0.1, 'height_m' => 10],
        ['section_type' => 'pest', 'severity' => 3, 'lat' => -37.6495, 'lng' => 144.7506, 'width_m' => 400, 'height_m' => 400],
    ] as $badSection) {
        [$badSectionStatuses[]] = $http('manager', 'POST', '/api.php?resource=area-sections&farm=' . $farm, $badSection + ['feature_id' => $areaId], $write);
    }
    $check(
        'an area section rejects a bad type, an outside point, a tiny size and corners outside the area',
        $badSectionStatuses === [400, 400, 400, 400],
        implode(',', $badSectionStatuses),
    );

    [$status, $badCsrf, $raw] = $http('manager', 'POST', '/api.php?resource=area-sections&farm=' . $farm, [
        'feature_id' => $areaId, 'section_type' => 'pest', 'severity' => 3,
        'lat' => -37.6495, 'lng' => 144.7506, 'width_m' => 10, 'height_m' => 10,
    ], ['X-Farm-Request' => '1', 'X-Farm-CSRF' => null]);
    $check(
        'a section write without a CSRF token is refused',
        $status === 403 && ($badCsrf['code'] ?? '') === 'csrf_failed',
        "status {$status}, body {$raw}",
    );

    [$status, $section, $raw] = $http('manager', 'POST', '/api.php?resource=area-sections&farm=' . $farm, [
        'feature_id' => $areaId, 'name' => 'Bad soil strip', 'section_type' => 'bad_soil',
        'severity' => 4, 'lat' => -37.6495, 'lng' => 144.7506, 'width_m' => 20, 'height_m' => 10,
        'rotation_deg' => 15, 'notes' => 'Test section',
        'last_checked_on' => '2026-04-01', 'next_check_on' => '2026-05-01',
    ], $write);
    $sectionId = (int) ($section['id'] ?? 0);
    $check(
        'the API creates an area section with four corners, a grade and check dates',
        $status === 201 && $sectionId > 0 && ($section['section_type'] ?? '') === 'bad_soil'
            && (int) ($section['severity'] ?? 0) === 4 && count($section['points'] ?? []) === 4
            && ($section['last_checked_on'] ?? '') === '2026-04-01'
            && ($section['next_check_on'] ?? '') === '2026-05-01'
            && count($section['history'] ?? []) >= 1,
        "status {$status}, body {$raw}",
    );

    [$status, $stale, $raw] = $http('manager', 'PATCH', '/api.php?resource=area-sections&farm=' . $farm . '&id=' . $sectionId, [
        'severity' => 5, 'base_version' => 999,
    ], $write);
    $check(
        'a stale section edit is refused with a version conflict',
        $status === 409 && ($stale['code'] ?? '') === 'stale_version',
        "status {$status}, body {$raw}",
    );
    [$status, $section, $raw] = $http('manager', 'PATCH', '/api.php?resource=area-sections&farm=' . $farm . '&id=' . $sectionId, [
        'severity' => 5, 'width_m' => 30, 'height_m' => 15, 'rotation_deg' => 30,
        'base_version' => (int) ($section['version'] ?? 1),
    ], $write);
    $check(
        'the API resizes and regrades a section',
        $status === 200 && (int) ($section['severity'] ?? 0) === 5
            && (float) ($section['width_m'] ?? 0) === 30.0 && (float) ($section['height_m'] ?? 0) === 15.0
            && (int) ($section['version'] ?? 0) === 2,
        "status {$status}, body {$raw}",
    );

    [$viewerReadStatus, $viewerRead] = $http('viewer', 'GET', '/api.php?resource=area-sections&farm=' . $farm);
    [$viewerWriteStatus, $viewerWrite] = $http('viewer', 'POST', '/api.php?resource=area-sections&farm=' . $farm, [
        'feature_id' => $areaId, 'section_type' => 'pest', 'severity' => 2,
        'lat' => -37.6495, 'lng' => 144.7506, 'width_m' => 8, 'height_m' => 8,
    ], $write);
    $check(
        'a viewer can read sections but cannot add one',
        $viewerReadStatus === 200 && is_array($viewerRead) && count($viewerRead) === 1
            && $viewerWriteStatus === 403 && ($viewerWrite['code'] ?? '') === 'forbidden_role',
        "read {$viewerReadStatus}, write {$viewerWriteStatus}, body " . json_encode($viewerWrite),
    );
    [$workerStatus, $workerSection, $raw] = $http('worker', 'POST', '/api.php?resource=area-sections&farm=' . $farm, [
        'feature_id' => $areaId, 'section_type' => 'problem_weed', 'severity' => 2,
        'lat' => -37.6495, 'lng' => 144.7506, 'width_m' => 8, 'height_m' => 8,
    ], $write);
    $workerSectionId = (int) ($workerSection['id'] ?? 0);
    $check('a worker can add a monitoring section', $workerStatus === 201 && $workerSectionId > 0, "status {$workerStatus}, body {$raw}");
    [$editorDeleteStatus, $editorDelete] = $http('editor', 'DELETE', '/api.php?resource=area-sections&farm=' . $farm . '&id=' . $workerSectionId, null, $write);
    [$managerDeleteStatus] = $http('manager', 'DELETE', '/api.php?resource=area-sections&farm=' . $farm . '&id=' . $workerSectionId, null, $write);
    [, $sectionsAfterDelete] = $http('manager', 'GET', '/api.php?resource=area-sections&farm=' . $farm);
    $sectionIds = array_map(static fn (array $row): int => (int) $row['id'], is_array($sectionsAfterDelete) ? $sectionsAfterDelete : []);
    $check(
        'an editor cannot delete a section and a manager can',
        $editorDeleteStatus === 403 && ($editorDelete['code'] ?? '') === 'forbidden_role'
            && $managerDeleteStatus === 204 && !in_array($workerSectionId, $sectionIds, true)
            && in_array($sectionId, $sectionIds, true),
        "editor {$editorDeleteStatus}, manager {$managerDeleteStatus}, ids " . implode(',', $sectionIds),
    );

    /* Section check reminders and follow-up tasks. */
    [$checkReminderStatus, $checkReminder, $rawCheckReminder] = $http('editor', 'POST', '/api.php?resource=reminders&farm=' . $farm, [
        'title' => 'Check section: Bad soil strip', 'kind' => 'maintenance', 'due_on' => '2026-05-01',
        'note' => 'Test section', 'entity_type' => 'section', 'entity_id' => $sectionId,
    ], $write);
    [$taskStatus, $taskReminder, $rawTask] = $http('editor', 'POST', '/api.php?resource=reminders&farm=' . $farm, [
        'title' => 'Follow up section: Bad soil strip', 'kind' => 'pest', 'due_on' => '2026-05-01',
        'note' => 'Test section', 'entity_type' => 'section', 'entity_id' => $sectionId,
    ], $write);
    [, $remindersAfterSection] = $http('manager', 'GET', '/api.php?resource=reminders&farm=' . $farm);
    $sectionReminderIds = [];
    foreach (is_array($remindersAfterSection) ? $remindersAfterSection : [] as $row) {
        if (($row['entity_type'] ?? '') === 'section' && (int) ($row['entity_id'] ?? 0) === $sectionId) {
            $sectionReminderIds[] = (int) ($row['id'] ?? 0);
        }
    }
    [$badSectionReminderStatus, $badSectionReminder, $rawBadSectionReminder] = $http('manager', 'POST', '/api.php?resource=reminders&farm=' . $farm, [
        'title' => 'Bad section reminder', 'kind' => 'pest', 'due_on' => '2026-05-01',
        'entity_type' => 'section', 'entity_id' => 999999,
    ], $write);
    $check(
        'section reminders and follow-up tasks save against a section and reject a missing section',
        $checkReminderStatus === 201 && $taskStatus === 201
            && ($checkReminder['entity_type'] ?? '') === 'section' && (int) ($checkReminder['entity_id'] ?? 0) === $sectionId
            && ($taskReminder['entity_type'] ?? '') === 'section' && (int) ($taskReminder['entity_id'] ?? 0) === $sectionId
            && count(array_unique($sectionReminderIds)) === 2
            && $badSectionReminderStatus === 400,
        "check {$checkReminderStatus} {$rawCheckReminder}; task {$taskStatus} {$rawTask}; bad {$badSectionReminderStatus} {$rawBadSectionReminder}",
    );

    /* Soil lab tests: validation, CSRF, depth rows, stale edit and permissions. */
    $badTestStatuses = [];
    foreach ([
        ['feature_id' => $areaId, 'lab_name' => 'No depth lab', 'depths' => []],
        ['feature_id' => $areaId, 'lab_name' => 'Bad depth lab', 'depths' => [['depth_from_cm' => 20, 'depth_to_cm' => 10]]],
        ['feature_id' => $areaId, 'lab_name' => 'Bad pH lab', 'depths' => [['depth_from_cm' => 0, 'depth_to_cm' => 10, 'ph' => 15]]],
    ] as $badTest) {
        [$badTestStatuses[]] = $http('manager', 'POST', '/api.php?resource=soil-tests&farm=' . $farm, $badTest, $write);
    }
    $check(
        'a soil test rejects no depth, a reversed depth and a pH above 14',
        $badTestStatuses === [400, 400, 400],
        implode(',', $badTestStatuses),
    );
    [$status, $badCsrfTest, $raw] = $http('manager', 'POST', '/api.php?resource=soil-tests&farm=' . $farm, [
        'feature_id' => $areaId, 'lab_name' => 'No CSRF lab',
        'depths' => [['depth_from_cm' => 0, 'depth_to_cm' => 10, 'ph' => 5.5]],
    ], ['X-Farm-Request' => '1', 'X-Farm-CSRF' => null]);
    $check(
        'a soil test write without a CSRF token is refused',
        $status === 403 && ($badCsrfTest['code'] ?? '') === 'csrf_failed',
        "status {$status}, body {$raw}",
    );

    [$status, $test, $raw] = $http('manager', 'POST', '/api.php?resource=soil-tests&farm=' . $farm, [
        'feature_id' => $areaId, 'lab_name' => 'Tas Soil Lab', 'sample_ref' => 'A-' . $suffix,
        'sampled_on' => '2026-04-01', 'received_on' => '2026-04-08', 'notes' => 'Top block',
        'depths' => [
            ['depth_from_cm' => 10, 'depth_to_cm' => 20, 'ph' => 5.8, 'lime_requirement_t_ha' => 2.5],
            ['depth_from_cm' => 0, 'depth_to_cm' => 10, 'ph' => 5.4, 'organic_carbon_pct' => 3.1, 'lime_requirement_t_ha' => 3.0],
        ],
    ], $write);
    $testId = (int) ($test['id'] ?? 0);
    $check(
        'the API creates a soil test with depth rows in depth order',
        $status === 201 && $testId > 0 && count($test['depths'] ?? []) === 2
            && (int) ($test['depths'][0]['depth_to_cm'] ?? 0) === 10
            && (float) ($test['depths'][0]['ph'] ?? 0) === 5.4
            && (float) ($test['depths'][1]['lime_requirement_t_ha'] ?? 0) === 2.5,
        "status {$status}, body {$raw}",
    );
    [$status, $staleTest, $raw] = $http('editor', 'PATCH', '/api.php?resource=soil-tests&farm=' . $farm . '&id=' . $testId, [
        'lab_name' => 'Stale lab', 'depths' => [['depth_from_cm' => 0, 'depth_to_cm' => 10, 'ph' => 5.5]], 'base_version' => 999,
    ], $write);
    $check(
        'a stale soil test edit is refused with a version conflict',
        $status === 409 && ($staleTest['code'] ?? '') === 'stale_version',
        "status {$status}, body {$raw}",
    );
    [$status, $test, $raw] = $http('editor', 'PATCH', '/api.php?resource=soil-tests&farm=' . $farm . '&id=' . $testId, [
        'lab_name' => 'Tas Soil Lab updated', 'base_version' => (int) ($test['version'] ?? 1),
        'depths' => [
            ['depth_from_cm' => 0, 'depth_to_cm' => 10, 'ph' => 5.4, 'lime_requirement_t_ha' => 3.0],
            ['depth_from_cm' => 10, 'depth_to_cm' => 20, 'ph' => 5.8, 'lime_requirement_t_ha' => 2.5],
        ],
    ], $write);
    $check(
        'an editor can update a soil test and its depth profile',
        $status === 200 && ($test['lab_name'] ?? '') === 'Tas Soil Lab updated'
            && count($test['depths'] ?? []) === 2 && (int) ($test['version'] ?? 0) === 2,
        "status {$status}, body {$raw}",
    );
    [$sectionStatus, $newerTest, $raw] = $http('editor', 'POST', '/api.php?resource=soil-tests&farm=' . $farm, [
        'feature_id' => $areaId, 'section_id' => $sectionId, 'lab_name' => 'Newer Lab', 'sampled_on' => '2026-06-01',
        'next_due_on' => '2027-06-01', 'lat' => -37.6495, 'lng' => 144.7506,
        'depths' => [['depth_from_cm' => 0, 'depth_to_cm' => 10, 'ph' => 5.1, 'lime_requirement_t_ha' => 4.0]],
    ], $write);
    $newerTestId = (int) ($newerTest['id'] ?? 0);
    $check(
        'a soil test saves its section link, map point and next due date',
        $sectionStatus === 201 && $newerTestId > 0 && (int) ($newerTest['section_id'] ?? 0) === $sectionId
            && ($newerTest['section_name'] ?? '') === 'Bad soil strip'
            && ($newerTest['next_due_on'] ?? '') === '2027-06-01'
            && abs((float) ($newerTest['lat'] ?? 0) + 37.6495) < 0.0001
            && abs((float) ($newerTest['lng'] ?? 0) - 144.7506) < 0.0001,
        "status {$sectionStatus}, body {$raw}",
    );
    [$viewerTestStatus, $viewerTest] = $http('viewer', 'POST', '/api.php?resource=soil-tests&farm=' . $farm, [
        'feature_id' => $areaId, 'lab_name' => 'Viewer lab',
        'depths' => [['depth_from_cm' => 0, 'depth_to_cm' => 10, 'ph' => 5.5]],
    ], $write);
    [$editorTestDeleteStatus, $editorTestDelete] = $http('editor', 'DELETE', '/api.php?resource=soil-tests&farm=' . $farm . '&id=' . $testId, null, $write);
    $check(
        'an editor can add a soil test but not delete one, and a viewer cannot add one',
        $sectionStatus === 201 && $newerTestId > 0 && $viewerTestStatus === 403
            && ($viewerTest['code'] ?? '') === 'forbidden_role'
            && $editorTestDeleteStatus === 403 && ($editorTestDelete['code'] ?? '') === 'forbidden_role',
        "new {$sectionStatus}, viewer {$viewerTestStatus}, editor delete {$editorTestDeleteStatus}",
    );

    /* Soil applications: validation, create and permissions. */
    $badAppStatuses = [];
    foreach ([
        ['feature_id' => $areaId, 'applied_on' => '2026-05-01', 'kind' => 'compost', 'product' => 'Mix', 'quantity' => 10, 'unit' => 'kg'],
        ['feature_id' => $areaId, 'applied_on' => '2026-05-01', 'kind' => 'lime', 'product' => 'Lime', 'quantity' => 10, 'unit' => 'lb'],
        ['feature_id' => $areaId, 'applied_on' => '2026-05-01', 'kind' => 'lime', 'product' => 'Lime', 'quantity' => 0, 'unit' => 't'],
        ['feature_id' => 999999, 'applied_on' => '2026-05-01', 'kind' => 'lime', 'product' => 'Lime', 'quantity' => 1, 'unit' => 't'],
    ] as $badApp) {
        [$badAppStatuses[]] = $http('manager', 'POST', '/api.php?resource=soil-applications&farm=' . $farm, $badApp, $write);
    }
    $check(
        'a soil input rejects a bad kind, a bad unit, zero quantity and a missing area',
        $badAppStatuses === [400, 400, 400, 400],
        implode(',', $badAppStatuses),
    );

    [$status, $lime, $raw] = $http('manager', 'POST', '/api.php?resource=soil-applications&farm=' . $farm, [
        'feature_id' => $areaId, 'section_id' => $sectionId, 'applied_on' => '2026-05-01', 'kind' => 'lime',
        'product' => 'Fine lime', 'quantity' => 2, 'unit' => 't', 'lime_equivalent_pct' => 80,
    ], $write);
    $limeId = (int) ($lime['id'] ?? 0);
    [$status2, $fert, $raw2] = $http('editor', 'POST', '/api.php?resource=soil-applications&farm=' . $farm, [
        'feature_id' => $areaId, 'applied_on' => '2026-08-15', 'kind' => 'fertiliser',
        'product' => 'Mix', 'quantity' => 100, 'unit' => 'kg', 'n_pct' => 20, 'p_pct' => 10, 'k_pct' => 5,
    ], $write);
    $fertId = (int) ($fert['id'] ?? 0);
    $check(
        'the API creates lime and fertiliser inputs with units, nutrient percent and a section link',
        $status === 201 && $limeId > 0 && (string) ($lime['kind'] ?? '') === 'lime'
            && (float) ($lime['lime_equivalent_pct'] ?? 0) === 80.0
            && (int) ($lime['section_id'] ?? 0) === $sectionId && ($lime['section_name'] ?? '') === 'Bad soil strip'
            && $status2 === 201 && $fertId > 0 && (string) ($fert['kind'] ?? '') === 'fertiliser'
            && (float) ($fert['n_pct'] ?? 0) === 20.0,
        "lime {$status} {$raw}; fertiliser {$status2} {$raw2}",
    );
    [$viewerAppStatus, $viewerApp] = $http('viewer', 'POST', '/api.php?resource=soil-applications&farm=' . $farm, [
        'feature_id' => $areaId, 'applied_on' => '2026-09-01', 'kind' => 'fertiliser',
        'product' => 'Viewer mix', 'quantity' => 10, 'unit' => 'kg',
    ], $write);
    [$editorAppDeleteStatus, $editorAppDelete] = $http('editor', 'DELETE', '/api.php?resource=soil-applications&farm=' . $farm . '&id=' . $fertId, null, $write);
    $check(
        'a viewer cannot add a soil input and an editor cannot delete one',
        $viewerAppStatus === 403 && ($viewerApp['code'] ?? '') === 'forbidden_role'
            && $editorAppDeleteStatus === 403 && ($editorAppDelete['code'] ?? '') === 'forbidden_role',
        "viewer {$viewerAppStatus}, editor delete {$editorAppDeleteStatus}",
    );

    /* Balance and yield-versus-input summary. */
    [$harvestStatus, $harvest, $raw] = $http('manager', 'POST', '/api.php?resource=records&farm=' . $farm, [
        'feature_id' => $areaId, 'kind' => 'harvest', 'record_date' => '2026-12-01',
        'note' => 'Yield check', 'yield_amount' => 500, 'yield_unit' => 'kg',
    ], $write);
    $check('the API adds a harvest record for the yield comparison', $harvestStatus === 201, "status {$harvestStatus}, body {$raw}");

    /* Section-linked pest records. */
    [$pestStatus, $pestRecord, $rawPest] = $http('manager', 'POST', '/api.php?resource=records&farm=' . $farm, [
        'feature_id' => $areaId, 'section_id' => $sectionId, 'kind' => 'issue', 'issue_type' => 'weed',
        'record_date' => '2026-06-02', 'note' => 'Weed patch', 'pest_name' => 'Thistle',
        'severity' => 'medium', 'issue_status' => 'open',
    ], $write);
    [$sectionRecordsStatus, $sectionRecords] = $http('manager', 'GET', '/api.php?resource=records&farm=' . $farm . '&section=' . $sectionId);
    [$otherRecordsStatus, $otherRecords] = $http('manager', 'GET', '/api.php?resource=records&farm=' . $farm . '&section=999999');
    $sectionRecordIds = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), is_array($sectionRecords) ? $sectionRecords : []);
    $check(
        'a pest record links to a section and records filter by section',
        $pestStatus === 201 && (int) ($pestRecord['section_id'] ?? 0) === $sectionId
            && $sectionRecordsStatus === 200 && in_array((int) ($pestRecord['id'] ?? 0), $sectionRecordIds, true)
            && count($sectionRecords) === 1 && $otherRecordsStatus === 200 && count(is_array($otherRecords) ? $otherRecords : []) === 0,
        "pest {$pestStatus} {$rawPest}; section {$sectionRecordsStatus} " . json_encode($sectionRecords) . "; other " . json_encode($otherRecords),
    );

    [$summaryStatus, $summary, $raw] = $http('manager', 'GET', '/api.php?resource=soil-summary&farm=' . $farm);
    $balance = null;
    foreach (($summary['balances'] ?? []) as $row) {
        if ((int) ($row['feature_id'] ?? 0) === $areaId) {
            $balance = $row;
            break;
        }
    }
    $expectedLime = round(4.0 * $areaHa, 3);
    $check(
        'the summary uses the latest section-linked test for lime need, advice and the lime gap',
        $summaryStatus === 200 && is_array($balance)
            && abs((float) $balance['area_ha'] - $areaHa) < 0.0001
            && abs((float) $balance['lime_recommended_t'] - $expectedLime) < 0.002
            && abs((float) $balance['lime_suggested_rate_t_ha'] - 4.0) < 0.001
            && abs((float) $balance['lime_applied_t'] - 2.0) < 0.001
            && abs((float) $balance['lime_equivalent_t'] - 1.6) < 0.001
            && abs((float) $balance['lime_balance_t'] - ($expectedLime - 1.6)) < 0.002
            && abs((float) $balance['lime_gap_t'] - max(0.0, $expectedLime - 1.6)) < 0.002
            && str_contains((string) ($balance['lime_explanation'] ?? ''), 'Latest test suggests 4 t/ha lime'),
        "status {$summaryStatus}, balance " . json_encode($balance),
    );
    $check(
        'the summary totals fertiliser and nutrient inputs for the area',
        is_array($balance) && abs((float) $balance['fertiliser_kg'] - 100.0) < 0.001
            && abs((float) $balance['n_kg'] - 20.0) < 0.001
            && abs((float) $balance['p_kg'] - 10.0) < 0.001
            && abs((float) $balance['k_kg'] - 5.0) < 0.001,
        json_encode($balance),
    );
    $yieldRow = null;
    foreach (($summary['yield_inputs'] ?? []) as $row) {
        if ((int) ($row['feature_id'] ?? 0) === $areaId && (string) ($row['year'] ?? '') === '2026') {
            $yieldRow = $row;
            break;
        }
    }
    $check(
        'the summary compares harvest yield with inputs by area and year',
        is_array($yieldRow) && (int) $yieldRow['harvest_count'] === 1
            && abs((float) $yieldRow['yield_total'] - 500.0) < 0.01 && $yieldRow['yield_unit'] === 'kg'
            && abs((float) $yieldRow['input_kg'] - 2100.0) < 0.01
            && abs((float) $yieldRow['fertiliser_kg'] - 100.0) < 0.01
            && abs((float) $yieldRow['lime_t'] - 1.6) < 0.001
            && abs((float) $yieldRow['n_kg'] - 20.0) < 0.001
            && abs((float) $yieldRow['yield_per_input'] - round(500 / 2100, 4)) < 0.0002,
        json_encode($yieldRow),
    );
    [$viewerSummaryStatus, $viewerSummary] = $http('viewer', 'GET', '/api.php?resource=soil-summary&farm=' . $farm);
    $check(
        'a viewer can read the soil summary',
        $viewerSummaryStatus === 200 && is_array($viewerSummary)
            && isset($viewerSummary['balances']) && isset($viewerSummary['yield_inputs']),
        "status {$viewerSummaryStatus}",
    );

    /* Manager deletes, including the old soil test and its depth rows. */
    [$deleteTestStatus] = $http('manager', 'DELETE', '/api.php?resource=soil-tests&farm=' . $farm . '&id=' . $testId, null, $write);
    [, $testsAfterDelete] = $http('manager', 'GET', '/api.php?resource=soil-tests&farm=' . $farm);
    $remainingIds = array_map(static fn (array $row): int => (int) $row['id'], is_array($testsAfterDelete) ? $testsAfterDelete : []);
    $depthCount = (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}soil_test_depths` WHERE test_id = " . $testId)->fetchColumn();
    $check(
        'a manager can delete a soil test and its depth rows',
        $deleteTestStatus === 204 && !in_array($testId, $remainingIds, true)
            && in_array($newerTestId, $remainingIds, true) && $depthCount === 0,
        "status {$deleteTestStatus}, remaining " . implode(',', $remainingIds) . ", depth rows {$depthCount}",
    );
    [$deleteLimeStatus] = $http('manager', 'DELETE', '/api.php?resource=soil-applications&farm=' . $farm . '&id=' . $limeId, null, $write);
    [$deleteFertStatus] = $http('manager', 'DELETE', '/api.php?resource=soil-applications&farm=' . $farm . '&id=' . $fertId, null, $write);
    [, $appsAfterDelete] = $http('manager', 'GET', '/api.php?resource=soil-applications&farm=' . $farm);
    $appIds = array_map(static fn (array $row): int => (int) $row['id'], is_array($appsAfterDelete) ? $appsAfterDelete : []);
    $check(
        'a manager can delete soil inputs',
        $deleteLimeStatus === 204 && $deleteFertStatus === 204
            && !in_array($limeId, $appIds, true) && !in_array($fertId, $appIds, true),
        "lime {$deleteLimeStatus}, fertiliser {$deleteFertStatus}, ids " . implode(',', $appIds),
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
echo 'All ' . count($checks) . " soil API checks passed.\n";
