<?php
declare(strict_types=1);

/*
 * Real-server check for the ten latest follow-ups.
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
$tempDb = 'pasture_ten_check_' . bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . '/farm-ten-check-' . bin2hex(random_bytes(4));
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
    // Farm 1 uses the seeded Melbourne time zone. Use its calendar day so the
    // check agrees with the server near midnight UTC.
    $farmNow = new DateTimeImmutable('now', new DateTimeZone('Australia/Melbourne'));
    $today = $farmNow->format('Y-m-d');
    $future = $farmNow->modify('+10 days')->format('Y-m-d');
    $oldDate = $farmNow->modify('-20 days')->format('Y-m-d');
    $newDate = $farmNow->modify('-5 days')->format('Y-m-d');
    $pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    [$status] = $login('manager', 'manager', 'manager-pass');
    if ($status !== 200) {
        throw new RuntimeException('The manager could not sign in: ' . $status);
    }

    /* ------------------------- per-user theme choice ------------------------ */
    [, $authBefore] = $http('manager', 'GET', '/api.php?resource=auth');
    [$themeStatus, $themeData, , $themeHeaders] = $http('manager', 'PATCH', '/api.php?resource=auth', ['theme' => 'hc'], $write);
    [, $authAfter, , $authHeadersAfter] = $http('manager', 'GET', '/api.php?resource=auth');
    [$badThemeStatus] = $http('manager', 'PATCH', '/api.php?resource=auth', ['theme' => 'neon'], $write);
    [$badCsrfThemeStatus] = $http('manager', 'PATCH', '/api.php?resource=auth', ['theme' => 'dark'], [
        'X-Farm-Request' => '1', 'X-Farm-CSRF' => str_repeat('0', 64),
    ]);
    $check(
        'a signed-in user theme choice saves on the account, returns in the auth reply and needs a valid CSRF token',
        ($authBefore['user']['theme'] ?? '') === 'light'
            && $themeStatus === 200 && ($themeData['theme'] ?? '') === 'hc'
            && ($themeData['user']['theme'] ?? '') === 'hc'
            && preg_match('/^X-Farm-User-Theme:\s*hc\s*$/mi', $themeHeaders) === 1
            && ($authAfter['user']['theme'] ?? '') === 'hc'
            && preg_match('/^X-Farm-User-Theme:\s*hc\s*$/mi', $authHeadersAfter) === 1
            && $badThemeStatus === 400 && $badCsrfThemeStatus === 403,
        "before " . json_encode($authBefore['user']['theme'] ?? null) . ", patch {$themeStatus} " . json_encode($themeData)
            . ", after " . json_encode($authAfter['user']['theme'] ?? null)
            . ", bad theme {$badThemeStatus}, bad csrf {$badCsrfThemeStatus}",
    );

    /* ---------------------- automatic backup and download ------------------- */
    $backupFiles = glob($backupDir . '/farm-1-*.json') ?: [];
    [$listStatus, $listData] = $http('manager', 'GET', '/api.php?resource=backup&list=1&farm=1');
    [$latestStatus, $latestData] = $http('manager', 'GET', '/api.php?resource=backup&latest=1&farm=1');
    $http('manager', 'GET', '/api.php?resource=features&farm=1');
    $backupFilesAfter = glob($backupDir . '/farm-1-*.json') ?: [];
    $auto = is_array($listData['automatic'] ?? null) ? $listData['automatic'] : [];
    $check(
        'an automatic backup file is written once a day and the API lists and sends it',
        count($backupFiles) === 1 && count($backupFilesAfter) === 1
            && $listStatus === 200 && ($auto['available'] ?? false) === true
            && is_string($auto['filename'] ?? null) && str_starts_with($auto['filename'], 'farm-1-')
            && $latestStatus === 200 && ($latestData['format'] ?? '') === 'farm-map-backup'
            && ($latestData['farm']['name'] ?? '') !== ''
            && is_array($latestData['features'] ?? null) && count($latestData['features']) > 0
            && is_array($latestData['animals'] ?? null),
        "files " . count($backupFiles) . '/' . count($backupFilesAfter) . ", list {$listStatus}, latest {$latestStatus}, auto " . json_encode($auto),
    );

    /* -------------------- share passcode edits and lockout ------------------ */
    [, $features] = $http('manager', 'GET', '/api.php?resource=features&farm=1');
    $featureId = is_array($features) && $features ? (int) ($features[0]['id'] ?? 0) : 0;
    $check('the temporary farm has an area', $featureId > 0);

    [$shareStatus, $share] = $http('manager', 'POST', '/api.php?resource=share&farm=1', [
        'expires_days' => 7,
        'label' => 'Ten check link',
        'passcode' => 'first-pass',
    ], $write);
    $shareId = (int) ($share['id'] ?? 0);
    $shareToken = (string) ($share['token'] ?? '');
    [$oldStatus, $oldData] = $http('guest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($shareToken), null, [
        'X-Farm-Share-Passcode' => 'first-pass',
    ]);
    [$editPassStatus, $editPass] = $http('manager', 'PATCH', '/api.php?resource=share&farm=1&id=' . $shareId, [
        'passcode' => 'second-pass',
    ], $write);
    $editPassToken = (string) ($editPass['token'] ?? '');
    $oldPassStatus = $http('guest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($editPassToken), null, [
        'X-Farm-Share-Passcode' => 'first-pass',
    ])[0];
    $newPassStatus = $http('guest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($editPassToken), null, [
        'X-Farm-Share-Passcode' => 'second-pass',
    ])[0];
    $check(
        'a share link passcode can be changed on the same link',
        $shareStatus === 201 && $shareId > 0 && $oldStatus === 200
            && $editPassStatus === 200 && $editPassToken !== ''
            && ($editPass['has_passcode'] ?? null) === true
            && $oldPassStatus === 403 && $newPassStatus === 200,
        "create {$shareStatus}, edit {$editPassStatus}, old pass {$oldPassStatus}, new pass {$newPassStatus}, body " . json_encode($editPass),
    );

    [$removePassStatus, $removePass] = $http('manager', 'PATCH', '/api.php?resource=share&farm=1&id=' . $shareId, [
        'passcode' => '',
    ], $write);
    $openToken = (string) ($removePass['token'] ?? '');
    $openStatus = $http('guest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($openToken))[0];
    [$editExpiryStatus, $editExpiry] = $http('manager', 'PATCH', '/api.php?resource=share&farm=1&id=' . $shareId, [
        'expires_days' => 14,
    ], $write);
    $newToken = (string) ($editExpiry['token'] ?? '');
    $oldTokenStatus = $http('guest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($openToken))[0];
    $newTokenStatus = $http('guest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($newToken))[0];
    $expiresAt = strtotime((string) ($editExpiry['expires_at'] ?? ''));
    $check(
        'a share link passcode can be removed and its expiry changed with a new token',
        $removePassStatus === 200 && ($removePass['has_passcode'] ?? null) === false
            && $openStatus === 200
            && $editExpiryStatus === 200 && $newToken !== '' && $newToken !== $openToken
            && ($editExpiry['has_passcode'] ?? null) === false
            && $expiresAt !== false && abs($expiresAt - (time() + 14 * 86400)) < 180
            && $oldTokenStatus === 403 && $newTokenStatus === 200,
        "remove {$removePassStatus}, open {$openStatus}, expiry {$editExpiryStatus}, old token {$oldTokenStatus}, new token {$newTokenStatus}, expires " . (string) ($editExpiry['expires_at'] ?? ''),
    );

    [$lockPassStatus, $lockPass] = $http('manager', 'PATCH', '/api.php?resource=share&farm=1&id=' . $shareId, [
        'passcode' => 'lock-pass',
    ], $write);
    $lockToken = (string) ($lockPass['token'] ?? '');
    $wrongStatuses = [];
    for ($try = 0; $try < 3; $try += 1) {
        [$wrongStatus, $wrongData] = $http('lockguest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($lockToken), null, [
            'X-Farm-Share-Passcode' => 'not-right',
        ]);
        $wrongStatuses[] = $wrongStatus;
        $wrongCode = $wrongData['code'] ?? '';
    }
    [$lockedStatus, $lockedData, , $lockedHeaders] = $http('lockguest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($lockToken), null, [
        'X-Farm-Share-Passcode' => 'lock-pass',
    ]);
    $check(
        'wrong share passcode tries reach a limit and then lock the link',
        $lockPassStatus === 200 && $wrongStatuses === [403, 403, 403] && $wrongCode === 'share_passcode_invalid'
            && $lockedStatus === 429 && ($lockedData['code'] ?? '') === 'share_passcode_locked'
            && (int) ($lockedData['retry_after'] ?? 0) > 0
            && stripos($lockedHeaders, 'Retry-After:') !== false,
        "wrong " . json_encode($wrongStatuses) . ", locked {$lockedStatus}, body " . json_encode($lockedData),
    );

    [$logStatus, $logRows] = $http('manager', 'GET', '/api.php?resource=auth-log&farm=1&limit=100');
    $logActions = is_array($logRows) ? array_column($logRows, 'action') : [];
    $check(
        'the sign-in log records share edits, wrong passcodes and passcode locks',
        $logStatus === 200 && in_array('share_update', $logActions, true)
            && in_array('share_passcode_invalid', $logActions, true)
            && in_array('share_passcode_locked', $logActions, true),
        json_encode(array_slice($logActions, 0, 20)),
    );

    /* ------------------------- treatment fields ---------------------------- */
    $animalEid = 'TEN-' . $suffix;
    [$animalStatus, $animal] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => $animalEid,
        'name' => 'Ten check cow',
        'species' => 'Cattle',
    ], $write);
    $animalId = (int) ($animal['id'] ?? 0);
    [$treatStatus, $treatment] = $http('manager', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => $animalId,
        'kind' => 'treatment',
        'record_date' => $today,
        'medicine' => 'Oxytetracycline',
        'dose' => '20 ml',
        'withdrawal_until' => $future,
        'note' => 'Ten check treatment',
    ], $write);
    $treatmentId = (int) ($treatment['id'] ?? 0);
    [, $treatmentList] = $http('manager', 'GET', '/api.php?resource=animal-records&farm=1&animal=' . $animalId);
    $listedTreatment = is_array($treatmentList) ? ($treatmentList[0] ?? null) : null;
    $check(
        'a treatment saves medicine, dose and withdrawal date and lists them',
        $animalStatus === 201 && $treatStatus === 201 && $treatmentId > 0
            && ($treatment['medicine'] ?? '') === 'Oxytetracycline'
            && ($treatment['dose'] ?? '') === '20 ml'
            && ($treatment['withdrawal_until'] ?? '') === $future
            && is_array($listedTreatment)
            && ($listedTreatment['medicine'] ?? '') === 'Oxytetracycline'
            && ($listedTreatment['dose'] ?? '') === '20 ml'
            && ($listedTreatment['withdrawal_until'] ?? '') === $future,
        "animal {$animalStatus}, treatment {$treatStatus}, body " . json_encode($treatment),
    );
    [$badWithdrawStatus] = $http('manager', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => $animalId,
        'kind' => 'treatment',
        'record_date' => $today,
        'medicine' => 'Bad date',
        'withdrawal_until' => '2027-02-30',
    ], $write);
    [$recordsCsvStatus, , $recordsCsvRaw, $recordsCsvHeaders] = $http('manager', 'GET', '/api.php?resource=export&farm=1&type=animal-records');
    $recordsCsvText = is_string($recordsCsvRaw) ? $recordsCsvRaw : '';
    $calendarText = '';
    [,, $calendarRaw] = $http('manager', 'GET', '/api.php?resource=export&farm=1&type=calendar');
    if (is_string($calendarRaw)) {
        $calendarText = $calendarRaw;
    }
    $check(
        'treatment details appear in CSV and withdrawal dates appear in the calendar export',
        $badWithdrawStatus === 400
            && $recordsCsvStatus === 200 && stripos(is_string($recordsCsvHeaders) ? $recordsCsvHeaders : '', 'text/csv') !== false
            && str_contains($recordsCsvText, 'medicine,dose,withdrawal_until')
            && str_contains($recordsCsvText, 'Oxytetracycline')
            && str_contains($recordsCsvText, '20 ml')
            && str_contains($calendarText, 'Withdrawal ends:')
            && str_contains($calendarText, 'Oxytetracycline')
            && str_contains($calendarText, str_replace('-', '', $future)),
        "bad date {$badWithdrawStatus}, csv {$recordsCsvStatus}, withdrawal in calendar " . (str_contains($calendarText, 'Withdrawal ends:') ? 'yes' : 'no'),
    );

    /* -------------------------- record edit conflicts ----------------------- */
    [$recordStatus, $record] = $http('manager', 'POST', '/api.php?resource=records&farm=1', [
        'feature_id' => $featureId,
        'kind' => 'spray',
        'record_date' => $today,
        'note' => 'Ten check old record',
    ], $write);
    $recordId = (int) ($record['id'] ?? 0);
    $recordVersion = (int) ($record['version'] ?? 1);
    [$recordEditStatus, $recordEdited] = $http('manager', 'PATCH', '/api.php?resource=records&farm=1&id=' . $recordId, [
        'kind' => 'spray',
        'record_date' => $today,
        'note' => 'Ten check edited record',
        'base_version' => $recordVersion,
    ], $write);
    [$staleRecordStatus, $staleRecordData] = $http('manager', 'PATCH', '/api.php?resource=records&farm=1&id=' . $recordId, [
        'note' => 'Stale overwrite',
        'base_version' => $recordVersion,
    ], $write);
    [, $recordsAfter] = $http('manager', 'GET', '/api.php?resource=records&farm=1&feature=' . $featureId);
    $recordAfter = null;
    foreach (is_array($recordsAfter) ? $recordsAfter : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $recordId) {
            $recordAfter = $row;
            break;
        }
    }
    $check(
        'an area record edit saves and a stale edit is refused without a change',
        $recordStatus === 201 && $recordEditStatus === 200
            && ($recordEdited['note'] ?? '') === 'Ten check edited record'
            && (int) ($recordEdited['version'] ?? 0) === $recordVersion + 1
            && $staleRecordStatus === 409 && ($staleRecordData['code'] ?? '') === 'stale_version'
            && is_array($recordAfter) && ($recordAfter['note'] ?? '') === 'Ten check edited record'
            && (int) ($recordAfter['version'] ?? 0) === $recordVersion + 1,
        "create {$recordStatus}, edit {$recordEditStatus}, stale {$staleRecordStatus}, after " . json_encode($recordAfter),
    );

    $treatVersion = (int) ($treatment['version'] ?? 1);
    [$animalEditStatus, $animalEdited] = $http('manager', 'PATCH', '/api.php?resource=animal-records&farm=1&id=' . $treatmentId, [
        'kind' => 'treatment',
        'record_date' => $today,
        'medicine' => 'Penicillin',
        'dose' => '15 ml',
        'withdrawal_until' => $future,
        'note' => 'Ten check edited treatment',
        'base_version' => $treatVersion,
    ], $write);
    [$staleAnimalStatus, $staleAnimalData] = $http('manager', 'PATCH', '/api.php?resource=animal-records&farm=1&id=' . $treatmentId, [
        'medicine' => 'Stale medicine',
        'base_version' => $treatVersion,
    ], $write);
    [, $treatmentAfter] = $http('manager', 'GET', '/api.php?resource=animal-records&farm=1&animal=' . $animalId);
    $treatmentRow = is_array($treatmentAfter) && $treatmentAfter ? ($treatmentAfter[0] ?? null) : null;
    $check(
        'an animal record edit saves and a stale edit is refused without a change',
        $animalEditStatus === 200 && ($animalEdited['medicine'] ?? '') === 'Penicillin'
            && ($animalEdited['dose'] ?? '') === '15 ml'
            && (int) ($animalEdited['version'] ?? 0) === $treatVersion + 1
            && $staleAnimalStatus === 409 && ($staleAnimalData['code'] ?? '') === 'stale_version'
            && is_array($treatmentRow) && ($treatmentRow['medicine'] ?? '') === 'Penicillin'
            && (int) ($treatmentRow['version'] ?? 0) === $treatVersion + 1,
        "edit {$animalEditStatus}, stale {$staleAnimalStatus}, after " . json_encode($treatmentRow),
    );

    /* --------------------------- grazing rotation -------------------------- */
    $points = [[-37.62, 144.78], [-37.62, 144.781], [-37.621, 144.781], [-37.621, 144.78]];
    [$rotFeatureStatus, $rotFeature] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Ten rotation paddock ' . $suffix,
        'category' => 'pasture',
        'points' => $points,
    ], $write);
    $rotFeatureId = (int) ($rotFeature['id'] ?? 0);
    [$rotStatus, $rotSaved] = $http('manager', 'PATCH', '/api.php?resource=features&farm=1&id=' . $rotFeatureId, [
        'grazing_days' => 3,
        'rest_days' => 7,
        'base_version' => (int) ($rotFeature['version'] ?? 1),
    ], $write);
    [, $freshAnimal] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $animalVersion = 1;
    foreach (is_array($freshAnimal) ? $freshAnimal : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $animalId) {
            $animalVersion = (int) ($row['version'] ?? 1);
        }
    }
    $started = $farmNow->modify('-5 days')->format('Y-m-d');
    [$moveInStatus, $movedIn] = $http('manager', 'PATCH', '/api.php?resource=livestock&farm=1&id=' . $animalId, [
        'area_id' => $rotFeatureId,
        'area_since' => $started,
        'base_version' => $animalVersion,
    ], $write);
    [$moveOutStatus, $movedOut] = $http('manager', 'PATCH', '/api.php?resource=livestock&farm=1&id=' . $animalId, [
        'area_id' => null,
        'base_version' => (int) ($movedIn['version'] ?? ($animalVersion + 1)),
    ], $write);
    [, $featuresAfter] = $http('manager', 'GET', '/api.php?resource=features&farm=1');
    $rotAfter = null;
    foreach (is_array($featuresAfter) ? $featuresAfter : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $rotFeatureId) {
            $rotAfter = $row;
            break;
        }
    }
    $check(
        'an area saves grazing and rest days and starts resting when the last animal leaves',
        $rotFeatureStatus === 201 && $rotStatus === 200
            && ($rotSaved['grazing_days'] ?? null) === 3 && ($rotSaved['rest_days'] ?? null) === 7
            && $moveInStatus === 200 && ($movedIn['area_since'] ?? '') === $started
            && $moveOutStatus === 200 && array_key_exists('area_id', $movedOut) && $movedOut['area_id'] === null
            && is_array($rotAfter) && ($rotAfter['grazing_days'] ?? null) === 3
            && ($rotAfter['rest_days'] ?? null) === 7 && ($rotAfter['rest_since'] ?? '') === $today,
        "create {$rotFeatureStatus}, settings {$rotStatus}, move in {$moveInStatus}, move out {$moveOutStatus}, after " . json_encode($rotAfter),
    );
    [$moveBackStatus, $movedBack] = $http('manager', 'PATCH', '/api.php?resource=livestock&farm=1&id=' . $animalId, [
        'area_id' => $rotFeatureId,
        'base_version' => (int) ($movedOut['version'] ?? 0),
    ], $write);
    [, $featuresAfterMoveBack] = $http('manager', 'GET', '/api.php?resource=features&farm=1');
    $rotAfterMoveBack = null;
    foreach (is_array($featuresAfterMoveBack) ? $featuresAfterMoveBack : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $rotFeatureId) {
            $rotAfterMoveBack = $row;
            break;
        }
    }
    $check(
        'moving an animal into a resting area clears its rest date',
        $moveBackStatus === 200 && is_array($movedBack)
            && is_array($rotAfterMoveBack) && array_key_exists('rest_since', $rotAfterMoveBack)
            && $rotAfterMoveBack['rest_since'] === null,
        "move in {$moveBackStatus}, after " . json_encode($rotAfterMoveBack),
    );

    /* -------------------------- herd report CSV ---------------------------- */
    $w1Status = $http('manager', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => $animalId,
        'kind' => 'weight',
        'record_date' => $oldDate,
        'weight_kg' => 480,
        'note' => 'First weight',
    ], $write)[0];
    $w2Status = $http('manager', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => $animalId,
        'kind' => 'weight',
        'record_date' => $newDate,
        'weight_kg' => 500.5,
        'note' => 'Second weight',
    ], $write)[0];
    [$herdStatus, , $herdCsvRaw, $herdHeaders] = $http('manager', 'GET', '/api.php?resource=export&farm=1&type=herd');
    $herdCsv = is_string($herdCsvRaw) ? $herdCsvRaw : '';
    $herdRow = '';
    foreach (explode("\n", $herdCsv) as $line) {
        if (str_starts_with($line, $animalEid . ',')) {
            $herdRow = trim($line);
            break;
        }
    }
    $check(
        'the herd report CSV shows latest weight, weight change, treatments, medicine and withdrawal',
        $w1Status === 201 && $w2Status === 201 && $herdStatus === 200
            && stripos(is_string($herdHeaders) ? $herdHeaders : '', 'text/csv') !== false
            && str_contains($herdCsv, 'eid,name,species,health,weight_kg,first_weight_kg,weight_change_kg,treatments,last_treatment,medicine,withdrawal_until')
            && str_contains($herdRow, '500.5,480,20.5,1,')
            && str_contains($herdRow, 'Penicillin') && str_contains($herdRow, $future),
        "weights {$w1Status}/{$w2Status}, herd {$herdStatus}, row {$herdRow}",
    );

    /* ------------------------------- search data --------------------------- */
    $photoOneStatus = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'feature',
        'entity_id' => $rotFeatureId,
        'caption' => 'Unique feature caption ' . $suffix,
        'data_url' => $pixel,
        'thumb_url' => $pixel,
    ], $write)[0];
    $photoTwoStatus = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'animal',
        'entity_id' => $animalId,
        'caption' => 'Unique animal caption ' . $suffix,
        'data_url' => $pixel,
        'thumb_url' => $pixel,
    ], $write)[0];
    [, $allPhotos] = $http('manager', 'GET', '/api.php?resource=photos&farm=1&all=1');
    $featurePhoto = null;
    $animalPhoto = null;
    foreach (is_array($allPhotos) ? $allPhotos : [] as $row) {
        if ((int) ($row['entity_id'] ?? 0) === $rotFeatureId && ($row['caption'] ?? '') === 'Unique feature caption ' . $suffix) {
            $featurePhoto = $row;
        }
        if ((int) ($row['entity_id'] ?? 0) === $animalId && ($row['caption'] ?? '') === 'Unique animal caption ' . $suffix) {
            $animalPhoto = $row;
        }
    }
    [, $allRecords] = $http('manager', 'GET', '/api.php?resource=records&farm=1');
    $searchRecord = null;
    foreach (is_array($allRecords) ? $allRecords : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $recordId) {
            $searchRecord = $row;
        }
    }
    [, $allAnimalRecords] = $http('manager', 'GET', '/api.php?resource=animal-records&farm=1');
    $searchAnimalRecord = null;
    foreach (is_array($allAnimalRecords) ? $allAnimalRecords : [] as $row) {
        if ((int) ($row['id'] ?? 0) === $treatmentId) {
            $searchAnimalRecord = $row;
        }
    }
    $check(
        'the API gives search all photo captions, area records and animal record details',
        $photoOneStatus === 201 && $photoTwoStatus === 201
            && is_array($featurePhoto) && ($featurePhoto['entity_name'] ?? '') === 'Ten rotation paddock ' . $suffix
            && is_array($animalPhoto) && ($animalPhoto['entity_name'] ?? '') === 'Ten check cow'
            && is_array($searchRecord) && ($searchRecord['feature_name'] ?? '') !== ''
            && ($searchRecord['note'] ?? '') === 'Ten check edited record'
            && is_array($searchAnimalRecord) && ($searchAnimalRecord['animal_name'] ?? '') === 'Ten check cow'
            && ($searchAnimalRecord['medicine'] ?? '') === 'Penicillin'
            && ($searchAnimalRecord['dose'] ?? '') === '15 ml'
            && ($searchAnimalRecord['withdrawal_until'] ?? '') === $future,
        json_encode(['featurePhoto' => $featurePhoto, 'animalPhoto' => $animalPhoto, 'record' => $searchRecord, 'animalRecord' => $searchAnimalRecord]),
    );

    /* ------------------------------ unified Bin ---------------------------- */
    [$binFeatureStatus, $binFeature] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Ten bin paddock ' . $suffix,
        'category' => 'pasture',
        'points' => [[-37.615, 144.785], [-37.615, 144.786], [-37.616, 144.786], [-37.616, 144.785]],
    ], $write);
    $binFeatureId = (int) ($binFeature['id'] ?? 0);
    [$binAnimalStatus, $binAnimal] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => 'BIN-' . $suffix,
        'name' => 'Bin cow',
        'species' => 'Cattle',
    ], $write);
    $binAnimalId = (int) ($binAnimal['id'] ?? 0);
    [$binRecordStatus, $binRecord] = $http('manager', 'POST', '/api.php?resource=records&farm=1', [
        'feature_id' => $binFeatureId, 'kind' => 'other', 'record_date' => $today, 'note' => 'Bin record ' . $suffix,
    ], $write);
    $binRecordId = (int) ($binRecord['id'] ?? 0);
    [$binAnimalRecordStatus, $binAnimalRecord] = $http('manager', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => $binAnimalId, 'kind' => 'treatment', 'record_date' => $today,
        'medicine' => 'Bin medicine', 'note' => 'Bin animal record ' . $suffix,
    ], $write);
    $binAnimalRecordId = (int) ($binAnimalRecord['id'] ?? 0);
    [$binReminderStatus, $binReminder] = $http('manager', 'POST', '/api.php?resource=reminders&farm=1', [
        'title' => 'Bin reminder ' . $suffix, 'kind' => 'other', 'due_on' => $today,
    ], $write);
    $binReminderId = (int) ($binReminder['id'] ?? 0);
    [$binPhotoStatus, $binPhoto] = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'feature', 'entity_id' => $binFeatureId, 'caption' => 'Bin photo ' . $suffix,
        'data_url' => $pixel, 'thumb_url' => $pixel,
    ], $write);
    $binPhotoId = (int) ($binPhoto['id'] ?? 0);
    $deletes = [
        $http('manager', 'DELETE', '/api.php?resource=records&farm=1&id=' . $binRecordId, null, $write)[0],
        $http('manager', 'DELETE', '/api.php?resource=animal-records&farm=1&id=' . $binAnimalRecordId, null, $write)[0],
        $http('manager', 'DELETE', '/api.php?resource=reminders&farm=1&id=' . $binReminderId, null, $write)[0],
        $http('manager', 'DELETE', '/api.php?resource=photos&farm=1&id=' . $binPhotoId, null, $write)[0],
        $http('manager', 'DELETE', '/api.php?resource=features&farm=1&id=' . $binFeatureId, null, $write)[0],
        $http('manager', 'DELETE', '/api.php?resource=livestock&farm=1&id=' . $binAnimalId, null, $write)[0],
    ];
    [, $trash] = $http('manager', 'GET', '/api.php?resource=trash&farm=1');
    $trashHas = static function (array $trash, string $key, int $id): bool {
        foreach (is_array($trash[$key] ?? null) ? $trash[$key] : [] as $row) {
            if ((int) ($row['id'] ?? 0) === $id) {
                return true;
            }
        }
        return false;
    };
    $trashOk = $binFeatureStatus === 201 && $binAnimalStatus === 201 && $binRecordStatus === 201
        && $binAnimalRecordStatus === 201 && $binReminderStatus === 201 && $binPhotoStatus === 201
        && $deletes === [204, 204, 204, 204, 204, 204]
        && $trashHas($trash, 'features', $binFeatureId)
        && $trashHas($trash, 'animals', $binAnimalId)
        && $trashHas($trash, 'records', $binRecordId)
        && $trashHas($trash, 'animal_records', $binAnimalRecordId)
        && $trashHas($trash, 'reminders', $binReminderId)
        && !$trashHas($trash, 'photos', $binPhotoId);
    $check(
        'deleting records, animal records and reminders puts them in the Bin, and a deleted photo is removed',
        $trashOk,
        "deletes " . json_encode($deletes) . ", trash " . json_encode($trash),
    );

    $restorePairs = [
        ['feature', $binFeatureId],
        ['animal', $binAnimalId],
        ['record', $binRecordId],
        ['animal_record', $binAnimalRecordId],
        ['reminder', $binReminderId],
    ];
    $restoreStatuses = [];
    foreach ($restorePairs as [$type, $id]) {
        $restoreStatuses[] = $http('manager', 'POST', '/api.php?resource=trash&farm=1', [
            'entity_type' => $type, 'id' => $id,
        ], $write)[0];
    }
    $restorePhotoStatus = $http('manager', 'POST', '/api.php?resource=trash&farm=1', [
        'entity_type' => 'photo', 'id' => $binPhotoId,
    ], $write)[0];
    [, $liveFeatures] = $http('manager', 'GET', '/api.php?resource=features&farm=1');
    [, $liveAnimals] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    [, $liveRecords] = $http('manager', 'GET', '/api.php?resource=records&farm=1&feature=' . $binFeatureId);
    [, $liveAnimalRecords] = $http('manager', 'GET', '/api.php?resource=animal-records&farm=1&animal=' . $binAnimalId);
    [, $liveReminders] = $http('manager', 'GET', '/api.php?resource=reminders&farm=1');
    [, $livePhotos] = $http('manager', 'GET', '/api.php?resource=photos&farm=1&entity_type=feature&entity=' . $binFeatureId);
    [, $trashAfter] = $http('manager', 'GET', '/api.php?resource=trash&farm=1');
    $hasId = static function (mixed $list, int $id): bool {
        foreach (is_array($list) ? $list : [] as $row) {
            if ((int) ($row['id'] ?? 0) === $id) {
                return true;
            }
        }
        return false;
    };
    $check(
        'the Bin restores deleted types back to their live lists except photos',
        $restoreStatuses === [200, 200, 200, 200, 200] && $restorePhotoStatus === 400
            && $hasId($liveFeatures, $binFeatureId) && $hasId($liveAnimals, $binAnimalId)
            && $hasId($liveRecords, $binRecordId) && $hasId($liveAnimalRecords, $binAnimalRecordId)
            && $hasId($liveReminders, $binReminderId) && !$hasId($livePhotos, $binPhotoId)
            && !$trashHas($trashAfter, 'features', $binFeatureId)
            && !$trashHas($trashAfter, 'animals', $binAnimalId)
            && !$trashHas($trashAfter, 'records', $binRecordId)
            && !$trashHas($trashAfter, 'animal_records', $binAnimalRecordId)
            && !$trashHas($trashAfter, 'reminders', $binReminderId)
            && !$trashHas($trashAfter, 'photos', $binPhotoId),
        "restore " . json_encode($restoreStatuses) . ", photo {$restorePhotoStatus}, trash " . json_encode($trashAfter),
    );

    $http('manager', 'DELETE', '/api.php?resource=reminders&farm=1&id=' . $binReminderId, null, $write);
    $purgeStatus = $http('manager', 'DELETE', '/api.php?resource=trash&farm=1&entity_type=reminder&id=' . $binReminderId, null, $write)[0];
    [, $trashPurged] = $http('manager', 'GET', '/api.php?resource=trash&farm=1');
    [$restorePurgedStatus] = $http('manager', 'POST', '/api.php?resource=trash&farm=1', [
        'entity_type' => 'reminder', 'id' => $binReminderId,
    ], $write);
    $check(
        'the Bin can purge a deleted reminder permanently',
        $purgeStatus === 204 && !$trashHas($trashPurged, 'reminders', $binReminderId) && $restorePurgedStatus === 404,
        "purge {$purgeStatus}, restore {$restorePurgedStatus}",
    );

    /* ------------------------------ farm archive --------------------------- */
    [, $farmsBefore] = $http('manager', 'GET', '/api.php?resource=farms&farm=1');
    $farmOne = is_array($farmsBefore) && $farmsBefore ? $farmsBefore[0] : null;
    $archiveName = 'Archive check farm ' . $suffix;
    [$createFarmStatus, $newFarm] = $http('manager', 'POST', '/api.php?resource=farms&farm=1', ['name' => $archiveName], $write);
    $newFarmId = (int) ($newFarm['id'] ?? 0);
    [$noConfirmStatus] = $http('manager', 'PATCH', '/api.php?resource=farms&farm=1&id=' . $newFarmId, [
        'archived' => true, 'base_version' => (int) ($newFarm['version'] ?? 1),
    ], $write);
    [$wrongConfirmStatus] = $http('manager', 'PATCH', '/api.php?resource=farms&farm=1&id=' . $newFarmId, [
        'archived' => true, 'confirm_name' => 'Wrong name', 'base_version' => (int) ($newFarm['version'] ?? 1),
    ], $write);
    [$archiveStatus, $archivedFarm] = $http('manager', 'PATCH', '/api.php?resource=farms&farm=1&id=' . $newFarmId, [
        'archived' => true, 'confirm_name' => $archiveName, 'base_version' => (int) ($newFarm['version'] ?? 1),
    ], $write);
    [, $activeAfterArchive] = $http('manager', 'GET', '/api.php?resource=farms&farm=1');
    [, $archivedList] = $http('manager', 'GET', '/api.php?resource=farms&archived=1&farm=1');
    $archivedId = $newFarmId;
    $lastActiveOk = is_array($farmOne) && (int) ($farmOne['id'] ?? 0) > 0;
    $lastActiveStatus = 0;
    if ($lastActiveOk) {
        $lastActiveStatus = $http('manager', 'PATCH', '/api.php?resource=farms&farm=1&id=' . (int) $farmOne['id'], [
            'archived' => true,
            'confirm_name' => (string) ($farmOne['name'] ?? ''),
            'base_version' => (int) ($farmOne['version'] ?? 1),
        ], $write)[0];
    }
    [$archivedReadStatus] = $http('manager', 'GET', '/api.php?resource=features&farm=' . $newFarmId);
    [$archivedWriteStatus] = $http('manager', 'PATCH', '/api.php?resource=farms&farm=1&id=' . $newFarmId, [
        'name' => 'Changed archived name', 'base_version' => (int) ($archivedFarm['version'] ?? 1),
    ], $write);
    $check(
        'a farm needs its typed name to archive, leaves the active list and cannot archive the last active farm',
        $createFarmStatus === 201 && $newFarmId > 0
            && $noConfirmStatus === 400 && $wrongConfirmStatus === 400
            && $archiveStatus === 200 && ($archivedFarm['archived'] ?? false) === true
            && !$hasId($activeAfterArchive, $newFarmId) && $hasId($archivedList, $archivedId)
            && $lastActiveOk && $lastActiveStatus === 400,
        "create {$createFarmStatus}, no confirm {$noConfirmStatus}, wrong {$wrongConfirmStatus}, archive {$archiveStatus}, last {$lastActiveStatus}, archived list " . json_encode($archivedList),
    );
    $check(
        'an archived farm refuses reads and changes until it is restored',
        $archivedReadStatus === 403 && $archivedWriteStatus === 403,
        "read {$archivedReadStatus}, write {$archivedWriteStatus}",
    );
    [$restoreFarmStatus, $restoredFarm] = $http('manager', 'PATCH', '/api.php?resource=farms&farm=1&id=' . $newFarmId, [
        'archived' => false,
        'base_version' => (int) ($archivedFarm['version'] ?? 1),
    ], $write);
    [, $activeAfterRestore] = $http('manager', 'GET', '/api.php?resource=farms&farm=1');
    [, $archivedAfterRestore] = $http('manager', 'GET', '/api.php?resource=farms&archived=1&farm=1');
    $check(
        'an archived farm can be restored to the active list',
        $restoreFarmStatus === 200 && ($restoredFarm['archived'] ?? true) === false
            && $hasId($activeAfterRestore, $newFarmId) && !$hasId($archivedAfterRestore, $newFarmId),
        "restore {$restoreFarmStatus}, active " . json_encode(array_column(is_array($activeAfterRestore) ? $activeAfterRestore : [], 'id')),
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
    if (isset($server) && $server instanceof PDO && preg_match('/^pasture_ten_check_[a-f0-9]+$/', $tempDb)) {
        $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
    }
    $removeDir($tempRoot);
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'TEN FOLLOWUPS API CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
