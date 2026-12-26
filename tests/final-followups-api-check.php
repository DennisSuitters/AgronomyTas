<?php
declare(strict_types=1);

/*
 * Real-server check for the final follow-ups.
 * Run: php tests/final-followups-api-check.php
 *
 * It makes a temporary database, upload folder, backup folder and PHP server,
 * then removes everything it made. It never opens the farm database.
 * It checks farm time zones, backup restore drills and warnings, remote backup
 * checks and restore, webhook URLs, CSV formula escaping, photo metadata and
 * place fields, archive history, the alert watchdog and the worker role.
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
$tempDb = 'pasture_finalfollow_check_' . bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . '/farm-finalfollow-check-' . bin2hex(random_bytes(4));
$uploadDir = $tempRoot . '/uploads';
$backupDir = $tempRoot . '/automatic-backups';
$remoteDir = $tempRoot . '/remote';
$serverLog = $tempRoot . '/server.log';
$pdo = null;
$proc = null;
$remoteProc = null;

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
    foreach ([$tempRoot . '/lib', $uploadDir, $backupDir, $remoteDir] as $folder) {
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
    $pdo->exec("DELETE FROM `{$prefix}meta` WHERE name LIKE 'auto_backup_%' OR name LIKE 'backup_%'");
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

    $port = $freePort();
    $remotePort = $freePort();
    $receiverCode = <<<'PHP'
<?php
$dir = __DIR__;
$mode = trim((string) @file_get_contents($dir . '/mode.txt'));
if ($mode === '') {
    $mode = 'ok';
}
$headers = function_exists('getallheaders') ? getallheaders() : [];
$getHeader = static function (string $name) use ($headers): string {
    foreach ($headers as $key => $value) {
        if (strcasecmp((string) $key, $name) === 0) {
            return trim((string) $value);
        }
    }
    return trim((string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? ''));
};
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$farm = $getHeader('X-Farm-Backup-Farm');
if ($farm === '' || !preg_match('/^\d+$/', $farm)) {
    $farm = '0';
}
$store = $dir . '/farm-' . $farm . '.json';
$metaFile = $dir . '/meta-' . $farm . '.json';
$meta = json_decode((string) @file_get_contents($metaFile), true);
if (!is_array($meta)) {
    $meta = [];
}
if ($method === 'PUT') {
    $body = (string) file_get_contents('php://input');
    if ($mode === 'fail_put') {
        http_response_code(500);
        echo json_encode(['ok' => false]);
        return;
    }
    file_put_contents($store, $body);
    $meta['name'] = $getHeader('X-Farm-Backup-Name');
    $meta['sha'] = hash('sha256', $body);
    $meta['put_sha'] = $getHeader('X-Farm-Backup-Sha256');
    $meta['put_auth'] = $getHeader('Authorization');
    $meta['put_key'] = $getHeader('X-Farm-Backup-Key');
    file_put_contents($metaFile, json_encode($meta));
    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
    return;
}
if ($method === 'GET') {
    $meta['get_auth'] = $getHeader('Authorization');
    $meta['get_farm'] = $farm;
    $meta['get_request'] = $getHeader('X-Farm-Backup-Request');
    file_put_contents($metaFile, json_encode($meta));
    if ($mode === 'fail_get') {
        http_response_code(500);
        echo 'remote error';
        return;
    }
    $raw = @file_get_contents($store);
    if ($raw === false) {
        http_response_code(404);
        echo 'no backup';
        return;
    }
    if ($mode === 'tamper') {
        $raw .= ' ';
        header('X-Farm-Backup-Sha256: ' . (string) ($meta['sha'] ?? hash('sha256', $raw)));
    } elseif ($mode !== 'no_header') {
        header('X-Farm-Backup-Sha256: ' . hash('sha256', $raw));
    }
    header('X-Farm-Backup-Name: ' . (string) ($meta['name'] ?? ('farm-' . $farm . '.json')));
    header('Content-Type: application/octet-stream');
    echo $raw;
    return;
}
http_response_code(405);
PHP;
    file_put_contents($remoteDir . '/receiver.php', $receiverCode);
    $remoteLog = $tempRoot . '/remote.log';
    $remoteProc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $remotePort, '-t', $remoteDir],
        [
            0 => ['pipe', 'r'],
            1 => ['file', $remoteLog, 'a'],
            2 => ['file', $remoteLog, 'a'],
        ],
        $remotePipes,
        $remoteDir,
    );
    if (!is_resource($remoteProc)) {
        throw new RuntimeException('Could not start the remote backup receiver.');
    }
    if (isset($remotePipes[0]) && is_resource($remotePipes[0])) {
        fclose($remotePipes[0]);
    }
    $remoteBase = 'http://127.0.0.1:' . $remotePort . '/receiver.php';
    $remoteReady = false;
    for ($attempt = 0; $attempt < 100; $attempt += 1) {
        $probe = @fsockopen('127.0.0.1', $remotePort, $errno, $errstr, 0.2);
        if (is_resource($probe)) {
            fclose($probe);
            $remoteReady = true;
            break;
        }
        usleep(100000);
    }
    if (!$remoteReady) {
        throw new RuntimeException('The remote backup receiver did not start.');
    }
    $users = [
        'manager' => [
            'name' => 'Manager One',
            'password_hash' => password_hash('manager-pass', PASSWORD_DEFAULT),
            'role' => 'manager',
            'farms' => '*',
        ],
        'worker' => [
            'name' => 'Worker Four',
            'password_hash' => password_hash('worker-pass', PASSWORD_DEFAULT),
            'role' => 'worker',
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
    $env['FARM_SESSION_NAME'] = 'farm_finalfollow_check_' . bin2hex(random_bytes(3));
    $env['FARM_AUTH_IDLE_TIMEOUT'] = '1800';
    $env['FARM_AUTH_ABSOLUTE_TIMEOUT'] = '86400';
    $env['FARM_AUTH_MAX_FAILED'] = '5';
    $env['FARM_AUTH_LOCKOUT_SECONDS'] = '60';
    $env['FARM_AUTH_IP_MAX_FAILED'] = '50';
    $env['FARM_AUTH_IP_LOCKOUT_SECONDS'] = '600';
    $env['FARM_PHOTO_QUOTA_BYTES'] = '52428800';
    $env['FARM_BACKUP_KEY'] = '';
    $env['FARM_BACKUP_REMOTE_URL'] = $remoteBase;
    $env['FARM_BACKUP_REMOTE_TOKEN'] = 'remote-secret';
    $env['FARM_SHARE_SECRET'] = 'final-followups-check-secret-1234567890';
    $env['FARM_NOTIFY_EMAIL'] = '';
    $env['FARM_NOTIFY_WEBHOOK'] = '';
    $env['FARM_WEBHOOK_ALLOW_PRIVATE'] = '0';
    $env['FARM_NOTIFY_FROM'] = '';
    $env['FARM_NOTIFY_TOKEN'] = '';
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
    $context = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
    $ready = false;
    for ($attempt = 0; $attempt < 100; $attempt += 1) {
        $raw = @file_get_contents($base . '/api.php?resource=auth', false, $context);
        if ($raw !== false && str_contains((string) ($http_response_header[0] ?? ''), '401')) {
            $ready = true;
            break;
        }
        if ($raw !== false) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        throw new RuntimeException('The temporary PHP server did not start. ' . @file_get_contents($serverLog));
    }
    // Stop the daily automatic backup from making a file during the drill checks.
    foreach (glob($backupDir . '/farm-1-*.json') ?: [] as $existingBackup) {
        @unlink($existingBackup);
    }
    $pdo->exec("DELETE FROM `{$prefix}meta` WHERE name LIKE 'auto_backup_%' OR name LIKE 'backup_%'");
    $pdo->prepare("INSERT INTO `{$prefix}meta` (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute(['auto_backup_at:1', (string) time()]);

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
    foreach ([['manager', 'manager', 'manager-pass'], ['worker', 'worker', 'worker-pass']] as [$who, $username, $password]) {
        [$loginStatus] = $http($who, 'POST', '/api.php?resource=auth', ['username' => $username, 'password' => $password], $write);
        if ($loginStatus !== 200) {
            throw new RuntimeException('The ' . $username . ' user could not sign in: ' . $loginStatus);
        }
    }

    $suffix = bin2hex(random_bytes(4));
    $poly = [[-37.615, 144.770], [-37.615, 144.771], [-37.616, 144.771], [-37.616, 144.770]];
    [$featureStatus, $feature] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Final area ' . $suffix, 'category' => 'pasture', 'points' => $poly,
    ], $write);
    $featureId = (int) ($feature['id'] ?? 0);
    $check('the temporary farm has an area to test with', $featureStatus === 201 && $featureId > 0, "status {$featureStatus}");

    /* ======================= 1. Farm time zone ============================== */
    [, $farmList] = $http('manager', 'GET', '/api.php?resource=farms&farm=1');
    $currentFarm = is_array($farmList) && is_array($farmList[0] ?? null) ? $farmList[0] : [];
    $baseVersion = (int) ($currentFarm['version'] ?? 0);
    $localZone = (int) gmdate('G') < 11 ? 'Pacific/Pago_Pago' : 'Pacific/Kiritimati';
    $expectedLocalDate = (new DateTimeImmutable('now', new DateTimeZone($localZone)))->format('Y-m-d');
    [$tzStatus, $tzUpdated] = $http('manager', 'PATCH', '/api.php?resource=farms&farm=1&id=1', [
        'timezone' => $localZone, 'base_version' => $baseVersion,
    ], $write);
    [$badTzStatus, $badTz] = $http('manager', 'PATCH', '/api.php?resource=farms&farm=1&id=1', [
        'timezone' => 'Mars/Olympus_Mons', 'base_version' => (int) ($tzUpdated['version'] ?? $baseVersion + 1),
    ], $write);
    [$rainStatus, $rain] = $http('manager', 'POST', '/api.php?resource=rainfall&farm=1', ['amount_mm' => 2], $write);
    $check(
        'the farm saves a valid time zone, rejects a bad one and uses it for today',
        $tzStatus === 200 && ($tzUpdated['timezone'] ?? '') === $localZone
            && $badTzStatus === 400 && str_contains((string) ($badTz['error'] ?? ''), 'time zone')
            && $rainStatus === 201 && ($rain['rain_date'] ?? '') === $expectedLocalDate
            && $expectedLocalDate !== gmdate('Y-m-d'),
        "tz {$tzStatus} " . json_encode($tzUpdated) . ", bad {$badTzStatus} " . json_encode($badTz)
            . ", rain {$rainStatus} " . json_encode($rain) . " expected {$expectedLocalDate}",
    );
    [$newFarmStatus, $newFarm] = $http('manager', 'POST', '/api.php?resource=farms&farm=1', [
        'name' => 'Time zone farm ' . $suffix, 'timezone' => $localZone,
    ], $write);
    [$badFarmStatus] = $http('manager', 'POST', '/api.php?resource=farms&farm=1', [
        'name' => 'Bad time zone farm ' . $suffix, 'timezone' => 'Mars/Olympus_Mons',
    ], $write);
    $newFarmId = (int) ($newFarm['id'] ?? 0);
    [, $farmListAfter] = $http('manager', 'GET', '/api.php?resource=farms&farm=1');
    $newFarmRow = null;
    foreach (is_array($farmListAfter) ? $farmListAfter : [] as $row) {
        if (is_array($row) && (int) ($row['id'] ?? 0) === $newFarmId) {
            $newFarmRow = $row;
            break;
        }
    }
    $check(
        'a new farm keeps the chosen time zone and rejects a bad one',
        $newFarmStatus === 201 && $newFarmId > 0 && ($newFarm['timezone'] ?? '') === $localZone
            && is_array($newFarmRow) && ($newFarmRow['timezone'] ?? '') === $localZone
            && $badFarmStatus === 400,
        "new {$newFarmStatus} " . json_encode($newFarm) . ", bad {$badFarmStatus}, row " . json_encode($newFarmRow),
    );

    /* ======================= 2. Backup drill and warnings ================== */
    [$drillNoneStatus, $drillNone] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', ['drill' => true], $write);
    [, $backupListNone] = $http('manager', 'GET', '/api.php?resource=backup&farm=1&list=1');
    $check(
        'a restore drill with no automatic backup reports failure and a warning',
        $drillNoneStatus === 200 && ($drillNone['ok'] ?? true) === false
            && ($backupListNone['automatic']['drill_ok'] ?? null) === false
            && str_contains((string) ($backupListNone['automatic']['warning'] ?? ''), 'No automatic backup')
            && ($backupListNone['automatic']['needs_attention'] ?? false) === true,
        "drill {$drillNoneStatus} " . json_encode($drillNone) . ', info ' . json_encode($backupListNone['automatic'] ?? null),
    );

    $setup->setFarm(1);
    $backupPayload = $setup->backup();
    $backupFile = $backupDir . '/farm-1-' . gmdate('Ymd-His') . '.json';
    file_put_contents($backupFile, json_encode($backupPayload, JSON_UNESCAPED_SLASHES));
    [$drillStatus, $drill] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', ['drill' => true], $write);
    [, $backupList] = $http('manager', 'GET', '/api.php?resource=backup&farm=1&list=1');
    touch($backupFile, time() - 48 * 3600);
    [, $backupListOld] = $http('manager', 'GET', '/api.php?resource=backup&farm=1&list=1');
    $check(
        'a good restore drill is recorded and an old backup shows a warning',
        $drillStatus === 200 && ($drill['ok'] ?? false) === true
            && is_array($drill['summary'] ?? null)
            && ($drill['summary']['features'] ?? 0) >= 1
            && ($backupList['automatic']['drill_ok'] ?? null) === true
            && ($backupList['automatic']['last_drill_at'] ?? '') !== ''
            && str_contains((string) ($backupListOld['automatic']['warning'] ?? ''), '36 hours')
            && ($backupListOld['automatic']['needs_attention'] ?? false) === true,
        "drill {$drillStatus} " . json_encode($drill) . ', info ' . json_encode($backupListOld['automatic'] ?? null),
    );
    touch($backupFile, time());

    /* ======================= 3. Webhook URL safety ========================= */
    $blocked = [];
    foreach (['http://127.0.0.1/hook', 'http://localhost/x', 'http://169.254.169.254/latest', 'http://10.0.0.1/hook'] as $badUrl) {
        [$status] = $http('manager', 'POST', '/api.php?resource=webhooks&farm=1', ['label' => 'Bad', 'url' => $badUrl], $write);
        $blocked[] = $status;
    }
    [$goodHookStatus, $goodHook] = $http('manager', 'POST', '/api.php?resource=webhooks&farm=1', [
        'label' => 'Public hook', 'url' => 'https://example.test/hook',
    ], $write);
    $check(
        'webhook links to this server and private networks are blocked',
        $blocked === [400, 400, 400, 400] && $goodHookStatus === 201 && !empty($goodHook['id']),
        'blocked ' . json_encode($blocked) . ", good {$goodHookStatus} " . json_encode($goodHook),
    );

    /* ======================= 4. CSV formula escaping ======================= */
    [$dangerAnimalStatus, $dangerAnimal] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => 'FORMULA-' . $suffix, 'name' => '=1+1', 'species' => 'Cattle',
    ], $write);
    [$normalAnimalStatus] = $http('manager', 'POST', '/api.php?resource=livestock&farm=1', [
        'eid' => 'NORMAL-' . $suffix, 'name' => 'Normal cow', 'species' => 'Cattle',
    ], $write);
    [$csvStatus, , $csvRaw] = $http('manager', 'GET', '/api.php?resource=export&farm=1&type=animals');
    $check(
        'CSV export escapes cells that start with a formula character',
        $dangerAnimalStatus === 201 && $normalAnimalStatus === 201
            && $csvStatus === 200 && str_contains($csvRaw, "'=1+1")
            && str_contains($csvRaw, 'Normal cow'),
        "status {$dangerAnimalStatus}/{$normalAnimalStatus}/{$csvStatus}, csv " . substr($csvRaw, 0, 240),
    );

    /* ======================= 5. Photo metadata and checks ================== */
    $image = imagecreatetruecolor(4, 4);
    imagefill($image, 0, 0, imagecolorallocate($image, 80, 140, 90));
    ob_start();
    imagejpeg($image, null, 85);
    $jpeg = (string) ob_get_clean();
    imagedestroy($image);
    $exifPayload = "Exif\0\0GPS-LEAK-MARKER";
    $segment = "\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload;
    $jpegWithExif = substr($jpeg, 0, 2) . $segment . substr($jpeg, 2);
    $photoDataUrl = 'data:image/jpeg;base64,' . base64_encode($jpegWithExif);
    [$photoStatus, $photo] = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'feature', 'entity_id' => $featureId, 'caption' => 'Marker test', 'data_url' => $photoDataUrl,
    ], $write);
    $photoPath = (string) ($photo['data_url'] ?? '');
    $storedBinary = '';
    if (str_starts_with($photoPath, 'uploads/photos/')) {
        $fullPhoto = $uploadDir . '/photos/' . substr($photoPath, strlen('uploads/photos/'));
        if (is_file($fullPhoto)) {
            $storedBinary = (string) file_get_contents($fullPhoto);
        }
    }
    [$badPhotoStatus] = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'feature', 'entity_id' => $featureId,
        'data_url' => 'data:image/gif;base64,R0lGODlhAQABAAAAACw=',
    ], $write);
    $check(
        'servers re-encode photos without metadata and reject bad image data',
        $photoStatus === 201 && $storedBinary !== '' && !str_contains($storedBinary, 'GPS-LEAK-MARKER')
            && str_starts_with($storedBinary, "\xFF\xD8")
            && $badPhotoStatus === 400,
        "status {$photoStatus}, path {$photoPath}, stored " . strlen($storedBinary) . ", bad {$badPhotoStatus}",
    );
    [$metaPhotoStatus, $metaPhoto] = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'feature', 'entity_id' => $featureId, 'caption' => 'Metadata photo',
        'data_url' => $photoDataUrl, 'taken_at' => '2026-12-20T09:30:00+11:00', 'lat' => -37.62, 'lng' => 144.78,
    ], $write);
    $metaPhotoId = (int) ($metaPhoto['id'] ?? 0);
    [, $metaPhotoList] = $http('manager', 'GET', '/api.php?resource=photos&farm=1&entity_type=feature&entity=' . $featureId);
    $listedMetaPhoto = null;
    foreach (is_array($metaPhotoList) ? $metaPhotoList : [] as $row) {
        if (is_array($row) && (int) ($row['id'] ?? 0) === $metaPhotoId) {
            $listedMetaPhoto = $row;
            break;
        }
    }
    [$metaClearStatus, $metaCleared] = $http('manager', 'PATCH', '/api.php?resource=photos&farm=1&id=' . $metaPhotoId, [
        'base_version' => (int) ($metaPhoto['version'] ?? 1), 'taken_at' => null, 'lat' => null, 'lng' => null,
    ], $write);
    [$metaSetStatus, $metaSet] = $http('manager', 'PATCH', '/api.php?resource=photos&farm=1&id=' . $metaPhotoId, [
        'base_version' => (int) ($metaCleared['version'] ?? 2),
        'taken_at' => '2026-12-20T10:00:00Z', 'lat' => -37.7, 'lng' => 144.8,
    ], $write);
    [$metaBadPlaceStatus] = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'feature', 'entity_id' => $featureId, 'data_url' => $photoDataUrl, 'lat' => -37.62,
    ], $write);
    [$metaBadTimeStatus] = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'feature', 'entity_id' => $featureId, 'data_url' => $photoDataUrl, 'taken_at' => 'not-a-date',
    ], $write);
    [$metaBadLatStatus] = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'feature', 'entity_id' => $featureId, 'data_url' => $photoDataUrl, 'lat' => 88, 'lng' => 144.8,
    ], $write);
    $check(
        'photos keep explicit time and place fields and can clear them',
        $metaPhotoStatus === 201 && ($metaPhoto['taken_at'] ?? '') === '2026-12-19T22:30:00Z'
            && (float) ($metaPhoto['lat'] ?? 0) === -37.62 && (float) ($metaPhoto['lng'] ?? 0) === 144.78
            && is_array($listedMetaPhoto) && ($listedMetaPhoto['taken_at'] ?? '') === '2026-12-19T22:30:00Z'
            && $metaClearStatus === 200 && ($metaCleared['caption'] ?? '') === 'Metadata photo'
            && array_key_exists('taken_at', $metaCleared) && $metaCleared['taken_at'] === null
            && array_key_exists('lat', $metaCleared) && $metaCleared['lat'] === null
            && array_key_exists('lng', $metaCleared) && $metaCleared['lng'] === null
            && $metaSetStatus === 200 && ($metaSet['taken_at'] ?? '') === '2026-12-20T10:00:00Z'
            && (float) ($metaSet['lat'] ?? 0) === -37.7 && (float) ($metaSet['lng'] ?? 0) === 144.8
            && $metaBadPlaceStatus === 400 && $metaBadTimeStatus === 400 && $metaBadLatStatus === 400,
        "create {$metaPhotoStatus} " . json_encode($metaPhoto) . ", clear {$metaClearStatus} " . json_encode($metaCleared)
            . ", set {$metaSetStatus} " . json_encode($metaSet) . ", bad {$metaBadPlaceStatus}/{$metaBadTimeStatus}/{$metaBadLatStatus}",
    );
    $setup->setFarm(1);
    $autoWithPhoto = $setup->backup();
    file_put_contents($backupFile, json_encode($autoWithPhoto, JSON_UNESCAPED_SLASHES));
    [$verifyPhotoStatus, $verifyPhoto] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', ['verify' => true], $write);
    $brokenBackup = $autoWithPhoto;
    if (is_array($brokenBackup['photos'] ?? null) && isset($brokenBackup['photos'][0])) {
        $brokenBackup['photos'][0]['data_url'] = 'data:image/jpeg;base64,AAAA';
    }
    file_put_contents($backupFile, json_encode($brokenBackup, JSON_UNESCAPED_SLASHES));
    [$verifyBrokenStatus, $verifyBroken] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', ['verify' => true], $write);
    file_put_contents($backupFile, json_encode($autoWithPhoto, JSON_UNESCAPED_SLASHES));
    $check(
        'a backup verify checks photo data and returns a checksum',
        $verifyPhotoStatus === 200 && ($verifyPhoto['ok'] ?? false) === true
            && strlen((string) ($verifyPhoto['checksum'] ?? '')) === 64
            && (int) ($verifyPhoto['summary']['photos'] ?? 0) >= 2
            && $verifyBrokenStatus === 200 && ($verifyBroken['ok'] ?? true) === false
            && str_contains((string) ($verifyBroken['error'] ?? ''), 'Photo'),
        "good {$verifyPhotoStatus} " . json_encode($verifyPhoto) . ", broken {$verifyBrokenStatus} " . json_encode($verifyBroken),
    );

    /* ======================= 6. Archive includes history =================== */
    [$backupStatus, $archive] = $http('manager', 'GET', '/api.php?resource=backup&farm=1');
    $historyRows = is_array($archive['history'] ?? null) ? $archive['history'] : [];
    $hasSummary = false;
    foreach ($historyRows as $row) {
        if (is_array($row) && ($row['summary'] ?? '') !== '') {
            $hasSummary = true;
            break;
        }
    }
    $check(
        'the full farm backup includes history with photos, records and settings',
        $backupStatus === 200 && ($archive['format'] ?? '') === 'farm-map-backup'
            && isset($archive['features'], $archive['animals'], $archive['photos'], $archive['records'], $archive['farm'])
            && ($archive['farm']['timezone'] ?? '') === $localZone
            && count($historyRows) >= 1 && $hasSummary,
        "status {$backupStatus}, history " . count($historyRows) . ', keys ' . implode(',', array_keys(is_array($archive) ? $archive : [])),
    );

    $animalIdForPlace = (int) ($dangerAnimal['id'] ?? 0);
    [$placeSetStatus, $placeSet] = $http('manager', 'PATCH', '/api.php?resource=livestock&farm=1&id=' . $animalIdForPlace, [
        'lat' => -37.62, 'lng' => 144.78, 'base_version' => (int) ($dangerAnimal['version'] ?? 1),
    ], $write);
    [$placeClearStatus, $placeClear] = $http('manager', 'PATCH', '/api.php?resource=livestock&farm=1&id=' . $animalIdForPlace, [
        'lat' => null, 'lng' => null, 'base_version' => (int) ($placeSet['version'] ?? 1),
    ], $write);
    $check(
        'animal coordinates can be cleared from the list',
        $placeSetStatus === 200 && $placeClearStatus === 200
            && (float) ($placeSet['lat'] ?? 0) === -37.62
            && array_key_exists('lat', $placeClear) && $placeClear['lat'] === null
            && array_key_exists('lng', $placeClear) && $placeClear['lng'] === null,
        "set {$placeSetStatus} " . json_encode($placeSet) . ", clear {$placeClearStatus} " . json_encode($placeClear),
    );

    /* ======================= 7. Worker role ================================ */
    [$workerRecordStatus, $workerRecord] = $http('worker', 'POST', '/api.php?resource=records&farm=1', [
        'feature_id' => $featureId, 'kind' => 'other', 'record_date' => $expectedLocalDate, 'note' => 'Worker note ' . $suffix,
    ], $write);
    [$workerRecordEditStatus, $workerRecordEdited] = $http('worker', 'PATCH', '/api.php?resource=records&farm=1&id=' . (int) ($workerRecord['id'] ?? 0), [
        'note' => 'Worker note edited ' . $suffix,
    ], $write);
    [$workerWeightStatus, $workerWeight] = $http('worker', 'POST', '/api.php?resource=animal-records&farm=1', [
        'animal_id' => (int) ($dangerAnimal['id'] ?? 0), 'kind' => 'weight', 'record_date' => $expectedLocalDate, 'weight_kg' => 420,
    ], $write);
    [$workerFeatureStatus] = $http('worker', 'PATCH', '/api.php?resource=features&farm=1&id=' . $featureId, [
        'name' => 'Worker changed', 'base_version' => (int) ($feature['version'] ?? 1),
    ], $write);
    [$workerFarmStatus] = $http('worker', 'PATCH', '/api.php?resource=farms&farm=1&id=1', [
        'name' => 'Worker farm', 'base_version' => (int) ($tzUpdated['version'] ?? $baseVersion + 1),
    ], $write);
    [$workerExportStatus] = $http('worker', 'GET', '/api.php?resource=export&farm=1&type=records');
    [$workerBackupGetStatus] = $http('worker', 'GET', '/api.php?resource=backup&farm=1');
    [$workerBackupListStatus] = $http('worker', 'GET', '/api.php?resource=backup&farm=1&list=1');
    [$workerBackupStatus] = $http('worker', 'POST', '/api.php?resource=backup&farm=1', ['drill' => true], $write);
    [$workerDeleteStatus] = $http('worker', 'DELETE', '/api.php?resource=livestock&farm=1&id=' . (int) ($dangerAnimal['id'] ?? 0), null, $write);
    [$workerReadStatus] = $http('worker', 'GET', '/api.php?resource=features&farm=1');
    $check(
        'a worker can add and edit records and weights but cannot edit farm settings, areas, exports, backups or delete',
        $workerRecordStatus === 201 && !empty($workerRecord['id'])
            && $workerRecordEditStatus === 200 && ($workerRecordEdited['note'] ?? '') === 'Worker note edited ' . $suffix
            && $workerWeightStatus === 201 && !empty($workerWeight['id'])
            && $workerFeatureStatus === 403 && $workerFarmStatus === 403
            && $workerExportStatus === 403 && $workerBackupGetStatus === 403
            && $workerBackupListStatus === 403 && $workerBackupStatus === 403
            && $workerDeleteStatus === 403
            && $workerReadStatus === 200,
        "record {$workerRecordStatus}, edit {$workerRecordEditStatus}, weight {$workerWeightStatus}, feature {$workerFeatureStatus}, farm {$workerFarmStatus}"
            . ", export {$workerExportStatus}, backup get {$workerBackupGetStatus}, list {$workerBackupListStatus}"
            . ", backup post {$workerBackupStatus}, delete {$workerDeleteStatus}, read {$workerReadStatus}",
    );

    /* ======================= 8. Full archive history restore =============== */
    $expectedHistoryCount = count($historyRows);
    [$historyPreviewStatus, $historyPreview] = $http('manager', 'POST', '/api.php?resource=backup&farm=1&preview=1', is_array($archive) ? $archive : [], $write);
    $historyPreviewOk = $historyPreviewStatus === 200
        && (int) ($historyPreview['history'] ?? -1) === $expectedHistoryCount
        && (int) ($historyPreview['changes']['history']['backup'] ?? -1) === $expectedHistoryCount
        && isset($historyPreview['current']['history']);
    [$historyRestoreStatus] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', is_array($archive) ? $archive : [], $write);
    [$restoredHistoryStatus, $restoredHistory] = $http('manager', 'GET', '/api.php?resource=history&farm=1&limit=200');
    $restoredHistory = is_array($restoredHistory) ? $restoredHistory : [];
    $savedRow = null;
    foreach ($historyRows as $row) {
        if (is_array($row) && ($row['summary'] ?? '') !== '') {
            $savedRow = $row;
            break;
        }
    }
    $foundSaved = false;
    if (is_array($savedRow)) {
        foreach ($restoredHistory as $row) {
            if (is_array($row)
                && ($row['summary'] ?? '') === ($savedRow['summary'] ?? '')
                && ($row['actor'] ?? '') === ($savedRow['actor'] ?? '')
                && ($row['action'] ?? '') === ($savedRow['action'] ?? '')
                && ($row['created_at'] ?? '') === ($savedRow['created_at'] ?? '')) {
                $foundSaved = true;
                break;
            }
        }
    }
    $check(
        'full archive restore imports saved history rows and preview counts them',
        $historyPreviewOk && $historyRestoreStatus === 200 && $restoredHistoryStatus === 200
            && $expectedHistoryCount >= 1 && $foundSaved,
        "preview {$historyPreviewStatus} " . json_encode($historyPreview['changes']['history'] ?? null)
            . ", restore {$historyRestoreStatus}, history {$restoredHistoryStatus}, saved " . ($foundSaved ? 'yes' : 'no')
            . ", archive rows {$expectedHistoryCount}, restored rows " . count($restoredHistory),
    );
    $savedDetailRow = null;
    foreach ($historyRows as $row) {
        if (is_array($row) && ($row['entity_type'] ?? '') === 'farm' && ($row['action'] ?? '') === 'update'
            && !empty($row['details'])) {
            $savedDetailRow = $row;
            break;
        }
    }
    $restoredDetailId = 0;
    if (is_array($savedDetailRow)) {
        foreach ($restoredHistory as $row) {
            if (is_array($row)
                && ($row['entity_type'] ?? '') === 'farm' && ($row['action'] ?? '') === 'update'
                && ($row['summary'] ?? '') === ($savedDetailRow['summary'] ?? '')
                && ($row['created_at'] ?? '') === ($savedDetailRow['created_at'] ?? '')) {
                $restoredDetailId = (int) ($row['id'] ?? 0);
                break;
            }
        }
    }
    [$detailPreviewStatus, $detailPreview] = $restoredDetailId > 0
        ? $http('manager', 'GET', '/api.php?resource=history&farm=1&preview=1&id=' . $restoredDetailId)
        : [0, []];
    $timeZoneChange = false;
    foreach (is_array($detailPreview['changes'] ?? null) ? $detailPreview['changes'] : [] as $change) {
        if (($change['label'] ?? '') === 'Time zone') {
            $timeZoneChange = true;
            break;
        }
    }
    $check(
        'restored history keeps details and can preview a time zone restore',
        $restoredDetailId > 0 && $detailPreviewStatus === 200
            && ($detailPreview['can_restore'] ?? false) === true && $timeZoneChange,
        "row {$restoredDetailId}, preview {$detailPreviewStatus}, changes " . json_encode($detailPreview['changes'] ?? null),
    );

    /* ======================= 9. Restored photo fields ====================== */
    [, $restoredPhotoList] = $http('manager', 'GET', '/api.php?resource=photos&farm=1&all=1');
    $restoredMetaPhoto = null;
    foreach (is_array($restoredPhotoList) ? $restoredPhotoList : [] as $row) {
        if (is_array($row) && ($row['caption'] ?? '') === 'Metadata photo') {
            $restoredMetaPhoto = $row;
            break;
        }
    }
    $check(
        'archive restore keeps photo time and place fields',
        is_array($restoredMetaPhoto)
            && ($restoredMetaPhoto['taken_at'] ?? '') === '2026-12-20T10:00:00Z'
            && (float) ($restoredMetaPhoto['lat'] ?? 0) === -37.7
            && (float) ($restoredMetaPhoto['lng'] ?? 0) === 144.8,
        json_encode($restoredMetaPhoto),
    );

    /* ======================= 10. Alert job watchdog ======================== */
    [$notifyMissingStatus] = $http('manager', 'POST', '/api.php?resource=notifications&farm=1', ['force' => true], $write);
    [, $notifyInfo] = $http('manager', 'GET', '/api.php?resource=notifications&farm=1');
    $notifyWatchConfig = $setupConfig;
    $notifyWatchConfig['notifications'] = ['webhook_url' => 'https://example.test/hook', 'email_to' => ''];
    $notifyWatch = new FarmStore($pdo, $prefix, $notifyWatchConfig);
    $notifyWatch->setFarm(1);
    $pdo->exec("DELETE FROM `{$prefix}meta` WHERE name IN ('notify_run_at:1', 'notify_run_ok:1', 'notify_run_error:1')");
    $watchNever = $notifyWatch->notificationStatus();
    $pdo->prepare("INSERT INTO `{$prefix}meta` (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute(['notify_run_at:1', gmdate('c', time() - 48 * 3600)]);
    $pdo->prepare("INSERT INTO `{$prefix}meta` (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute(['notify_run_ok:1', '1']);
    $watchOld = $notifyWatch->notificationStatus();
    $pdo->prepare("INSERT INTO `{$prefix}meta` (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute(['notify_run_at:1', gmdate('c')]);
    $pdo->prepare("INSERT INTO `{$prefix}meta` (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute(['notify_run_ok:1', '0']);
    $pdo->prepare("INSERT INTO `{$prefix}meta` (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute(['notify_run_error:1', 'SMTP login failed']);
    $watchFailed = $notifyWatch->notificationStatus();
    $check(
        'alert status records the last run and warns when the job is stale or failed',
        $notifyMissingStatus === 400 && ($notifyInfo['last_run_at'] ?? '') === ''
            && ($notifyInfo['last_run_ok'] ?? null) === null && ($notifyInfo['warning'] ?? 'missing') === ''
            && ($watchNever['configured'] ?? false) === true
            && str_contains((string) ($watchNever['warning'] ?? ''), '36 hours')
            && ($watchOld['last_run_ok'] ?? null) === true
            && str_contains((string) ($watchOld['warning'] ?? ''), '36 hours')
            && str_contains((string) ($watchFailed['warning'] ?? ''), 'last reminder alert run failed')
            && ($watchFailed['last_run_error'] ?? '') === 'SMTP login failed',
        "missing {$notifyMissingStatus} " . json_encode($notifyInfo) . ", never " . json_encode($watchNever['warning'] ?? null)
            . ", old " . json_encode($watchOld['warning'] ?? null) . ', failed ' . json_encode($watchFailed['warning'] ?? null),
    );

    /* ======================= 11. Remote backup check and restore =========== */
    $remoteMode = $remoteDir . '/mode.txt';
    file_put_contents($remoteMode, 'ok');
    $pdo->prepare("INSERT INTO `{$prefix}meta` (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute(['auto_backup_at:1', (string) (time() - 90000)]);
    $http('manager', 'GET', '/api.php?resource=farms&farm=1');
    $remoteRaw = @file_get_contents($remoteDir . '/farm-1.json');
    $remoteMeta = json_decode((string) @file_get_contents($remoteDir . '/meta-1.json'), true);
    $remoteHash = is_string($remoteRaw) ? hash('sha256', $remoteRaw) : '';
    $check(
        'the daily backup upload sends its checksum and token to the remote copy',
        is_string($remoteRaw) && $remoteRaw !== '' && is_array($remoteMeta)
            && ($remoteMeta['put_sha'] ?? '') === $remoteHash
            && ($remoteMeta['sha'] ?? '') === $remoteHash
            && ($remoteMeta['put_auth'] ?? '') === 'Bearer remote-secret'
            && ($remoteMeta['name'] ?? '') !== '',
        'raw ' . strlen((string) $remoteRaw) . ', meta ' . json_encode($remoteMeta),
    );
    [$remoteCheckStatus, $remoteCheck] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', ['remote_check' => true], $write);
    [, $remoteInfo] = $http('manager', 'GET', '/api.php?resource=backup&farm=1&list=1');
    $remoteGetMeta = json_decode((string) @file_get_contents($remoteDir . '/meta-1.json'), true);
    $check(
        'remote backup check verifies checksum, rows and photos',
        $remoteCheckStatus === 200 && ($remoteCheck['ok'] ?? false) === true
            && ($remoteCheck['checksum'] ?? '') === $remoteHash
            && (int) ($remoteCheck['summary']['photos'] ?? 0) >= 2
            && is_array($remoteGetMeta)
            && ($remoteGetMeta['get_auth'] ?? '') === 'Bearer remote-secret'
            && ($remoteGetMeta['get_request'] ?? '') === 'latest'
            && ($remoteGetMeta['get_farm'] ?? '') === '1'
            && ($remoteInfo['automatic']['remote_check_ok'] ?? null) === true
            && ($remoteInfo['automatic']['remote_checksum'] ?? '') === ($remoteCheck['checksum'] ?? 'x'),
        "check {$remoteCheckStatus} " . json_encode($remoteCheck) . ", meta " . json_encode($remoteGetMeta)
            . ", info " . json_encode($remoteInfo['automatic'] ?? null),
    );
    file_put_contents($remoteMode, 'tamper');
    [$tamperStatus, $tamperCheck] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', ['remote_check' => true], $write);
    [, $tamperInfo] = $http('manager', 'GET', '/api.php?resource=backup&farm=1&list=1');
    $check(
        'a tampered remote backup fails the check and raises a warning',
        $tamperStatus === 200 && ($tamperCheck['ok'] ?? true) === false
            && str_contains((string) ($tamperCheck['error'] ?? ''), 'checksum')
            && ($tamperInfo['automatic']['remote_check_ok'] ?? null) === false
            && str_contains((string) ($tamperInfo['automatic']['warning'] ?? ''), 'remote backup check failed'),
        "tamper {$tamperStatus} " . json_encode($tamperCheck) . ', info ' . json_encode($tamperInfo['automatic'] ?? null),
    );
    file_put_contents($remoteMode, 'ok');
    $http('manager', 'POST', '/api.php?resource=backup&farm=1', ['remote_check' => true], $write);
    [$remoteMarkerStatus] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Remote marker ' . $suffix, 'category' => 'pasture', 'points' => $poly,
    ], $write);
    [$workerRemoteCheckStatus] = $http('worker', 'POST', '/api.php?resource=backup&farm=1', ['remote_check' => true], $write);
    [$remoteRestoreStatus, $remoteRestore] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', ['remote_restore' => true], $write);
    [, $featuresAfterRemote] = $http('manager', 'GET', '/api.php?resource=features&farm=1');
    $markerGone = true;
    foreach (is_array($featuresAfterRemote) ? $featuresAfterRemote : [] as $row) {
        if (is_array($row) && ($row['name'] ?? '') === 'Remote marker ' . $suffix) {
            $markerGone = false;
            break;
        }
    }
    $check(
        'a manager can restore the remote backup and worker cannot check it',
        $remoteMarkerStatus === 201 && $workerRemoteCheckStatus === 403
            && $remoteRestoreStatus === 200 && ($remoteRestore['remote'] ?? false) === true
            && ($remoteRestore['checksum'] ?? '') === $remoteHash && $markerGone,
        "marker {$remoteMarkerStatus}, worker {$workerRemoteCheckStatus}, restore {$remoteRestoreStatus} "
            . json_encode($remoteRestore) . ', marker gone ' . ($markerGone ? 'yes' : 'no'),
    );
} catch (Throwable $error) {
    $check('the check completes', false, $error->getMessage());
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc, 15);
        @proc_close($proc);
    }
    if (is_resource($remoteProc)) {
        @proc_terminate($remoteProc, 15);
        @proc_close($remoteProc);
    }
    if ($pdo instanceof PDO) {
        $pdo = null;
    }
    if (isset($server) && $server instanceof PDO && preg_match('/^pasture_finalfollow_check_[a-f0-9]+$/', $tempDb)) {
        $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
    }
    $removeDir($tempRoot);
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'FINAL FOLLOWUPS API CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
