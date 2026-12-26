<?php
declare(strict_types=1);

/*
 * Real-server check for the remaining follow-up work: share scopes and
 * passcodes, backup snapshots, presence, sessions, calendar feed, CSV undo,
 * sign-in log filters and CSV, retention pruning and per-field merge.
 * Run: php tests/remaining-followups-check.php
 *
 * It makes a temporary database, upload folder and PHP server, then removes
 * everything it made. It never opens the farm database.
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
$tempDb = 'pasture_remaining_check_' . bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . '/farm-remaining-check-' . bin2hex(random_bytes(4));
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
    $env['FARM_SESSION_NAME'] = 'farm_remaining_check_' . bin2hex(random_bytes(3));
    $env['FARM_AUTH_IDLE_TIMEOUT'] = '1800';
    $env['FARM_AUTH_ABSOLUTE_TIMEOUT'] = '86400';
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

    /* ------------------------------ schema v17 ------------------------------- */
    $version = (int) $pdo->query("SELECT value FROM `{$prefix}meta` WHERE name = 'schema_version'")->fetchColumn();
    $tables = array_column($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM), 0);
    $needTables = ["{$prefix}backup_snapshots", "{$prefix}sessions", "{$prefix}presence"];
    $shareColumns = array_column($pdo->query("SHOW COLUMNS FROM `{$prefix}share_links`")->fetchAll(), 'Field');
    $check(
        'the schema has the share scope fields and the new tables',
        $version >= 17
            && !array_diff($needTables, $tables)
            && !array_diff(['layers', 'hide_notes', 'passcode_hash', 'open_count', 'last_used_at'], $shareColumns),
        "version {$version}, tables " . implode(',', $tables),
    );

    [$status] = $login('manager', 'manager', 'manager-pass');
    if ($status !== 200) {
        throw new RuntimeException('The manager could not sign in: ' . $status);
    }

    /* ------------------------ share scope and passcode ----------------------- */
    [, $features] = $http('manager', 'GET', '/api.php?resource=features&farm=1');
    $featureRow = is_array($features) && $features ? $features[0] : null;
    $featureId = (int) ($featureRow['id'] ?? 0);
    $category = (string) ($featureRow['category'] ?? 'pasture');
    $check('the test has an area with a saved note', $featureId > 0 && $category !== '', json_encode($featureRow));

    [$status, $share] = $http('manager', 'POST', '/api.php?resource=share&farm=1', [
        'expires_days' => 7,
        'label' => 'Scoped link',
        'layers' => [$category],
        'hide_notes' => true,
        'passcode' => 'open-sesame',
    ], $write);
    $shareToken = (string) ($share['token'] ?? '');
    $check(
        'a share link saves its layers, hidden notes and passcode state',
        $status === 201 && $shareToken !== ''
            && ($share['layers'] ?? null) === [$category]
            && ($share['hide_notes'] ?? null) === true
            && ($share['has_passcode'] ?? null) === true
            && !isset($share['passcode'])
            && !isset($share['passcode_hash']),
        "status {$status}, body " . json_encode($share),
    );

    [$noPassStatus, $noPass] = $http('shareguest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($shareToken));
    [$badPassStatus, $badPass] = $http('shareguest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($shareToken), null, [
        'X-Farm-Share-Passcode' => 'wrong',
    ]);
    [$goodPassStatus, $goodPass] = $http('shareguest', 'GET', '/api.php?resource=features&farm=1&share=' . rawurlencode($shareToken), null, [
        'X-Farm-Share-Passcode' => 'open-sesame',
    ]);
    $scopedOk = is_array($goodPass) && count($goodPass) > 0;
    foreach ($goodPass ?: [] as $row) {
        if (($row['category'] ?? '') !== $category || ($row['notes'] ?? '') !== '') {
            $scopedOk = false;
            break;
        }
    }
    [$listStatus, $links] = $http('manager', 'GET', '/api.php?resource=share&farm=1');
    $linkRow = null;
    foreach (is_array($links) ? $links : [] as $link) {
        if ((int) ($link['id'] ?? 0) === (int) ($share['id'] ?? 0)) {
            $linkRow = $link;
            break;
        }
    }
    $check(
        'a passcode link refuses no or wrong passcode, then masks notes and layers',
        $noPassStatus === 403 && ($noPass['code'] ?? '') === 'share_passcode_required'
            && $badPassStatus === 403 && ($badPass['code'] ?? '') === 'share_passcode_invalid'
            && $goodPassStatus === 200 && $scopedOk
            && $listStatus === 200 && is_array($linkRow)
            && (int) ($linkRow['open_count'] ?? 0) === 1
            && !empty($linkRow['last_used_at']) && !empty($linkRow['last_ip']),
        "no {$noPassStatus}, bad {$badPassStatus}, good {$goodPassStatus}, list " . json_encode($linkRow),
    );

    /* --------------------------- backup and snapshots ------------------------ */
    $pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    [$photoStatus] = $http('manager', 'POST', '/api.php?resource=photos&farm=1', [
        'entity_type' => 'feature', 'entity_id' => $featureId, 'caption' => 'Backup photo',
        'data_url' => $pixel, 'thumb_url' => $pixel,
    ], $write);
    [, $backup] = $http('manager', 'GET', '/api.php?resource=backup&farm=1');
    $backupPhoto = null;
    foreach (is_array($backup['photos'] ?? null) ? $backup['photos'] : [] as $row) {
        if (is_array($row) && ($row['caption'] ?? '') === 'Backup photo') {
            $backupPhoto = $row;
            break;
        }
    }
    $photoData = (string) ($backupPhoto['data_url'] ?? '');
    $check(
        'a backup embeds photo data and farm settings',
        $photoStatus === 201 && is_array($backup)
            && isset($backup['features'], $backup['animals'], $backup['farm'])
            && array_key_exists('saved_views', $backup['farm'])
            && is_array($backupPhoto)
            && (bool) preg_match('#^data:image/(jpeg|png|webp);base64,#', $photoData),
        "photo {$photoStatus}, photo data " . substr($photoData, 0, 40) . ', count ' . count($backup['photos'] ?? []),
    );

    [$previewStatus, $preview] = $http('manager', 'POST', '/api.php?resource=backup&farm=1&preview=1', $backup, $write);
    $check(
        'a backup preview reports its row counts and settings',
        $previewStatus === 200 && ($preview['features'] ?? -1) === count($backup['features'] ?? [])
            && ($preview['animals'] ?? -1) === count($backup['animals'] ?? [])
            && ($preview['photos'] ?? -1) === count($backup['photos'] ?? [])
            && ($preview['has_farm_settings'] ?? false) === true,
        "status {$previewStatus}, body " . json_encode($preview),
    );

    [$restoreStatus, $restored] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', $backup, $write);
    $snapshotId = (int) ($restored['snapshot_id'] ?? 0);
    [$snapStatus, $snaps] = $http('manager', 'GET', '/api.php?resource=backup&list=1&farm=1');
    $snapList = is_array($snaps['snapshots'] ?? null) ? $snaps['snapshots'] : [];
    $hasSnap = false;
    foreach ($snapList as $snap) {
        if ((int) ($snap['id'] ?? 0) === $snapshotId && ($snap['reason'] ?? '') === 'Before backup restore') {
            $hasSnap = true;
            break;
        }
    }
    $check(
        'a backup restore saves a safety snapshot and lists it',
        $restoreStatus === 200 && $snapshotId > 0 && $snapStatus === 200 && $hasSnap,
        "restore {$restoreStatus}, snapshot {$snapshotId}, list " . json_encode($snapList),
    );

    [, $farms] = $http('manager', 'GET', '/api.php?resource=farms&farm=1');
    $farmRow = is_array($farms) && $farms ? $farms[0] : [];
    $originalName = (string) ($farmRow['name'] ?? '');
    [$renameStatus] = $http('manager', 'PATCH', '/api.php?resource=farms&farm=1&id=1', [
        'name' => 'Snapshot test rename', 'base_version' => (int) ($farmRow['version'] ?? 1),
    ], $write);
    [$snapRestoreStatus, $snapRestored] = $http('manager', 'POST', '/api.php?resource=backup&farm=1', [
        'snapshot_id' => $snapshotId,
    ], $write);
    [, $farmsAfter] = $http('manager', 'GET', '/api.php?resource=farms&farm=1');
    $safetyId = (int) ($snapRestored['snapshot_id'] ?? 0);
    [$deleteSnapStatus] = $http('manager', 'DELETE', '/api.php?resource=backup&farm=1&snapshot=' . $safetyId, null, $write);
    $check(
        'a snapshot restore saves another safety copy, reverts farm settings and can delete a snapshot',
        $renameStatus === 200 && $snapRestoreStatus === 200
            && $safetyId > 0 && $safetyId !== $snapshotId
            && (string) (($farmsAfter[0]['name'] ?? '')) === $originalName
            && $deleteSnapStatus === 204,
        "rename {$renameStatus}, restore {$snapRestoreStatus}, after " . json_encode($farmsAfter[0]['name'] ?? '') . ", delete {$deleteSnapStatus}",
    );

    /* ------------------------------- presence ------------------------------- */
    [, $chgA] = $http('manager', 'GET', '/api.php?resource=changes&farm=1&client=client-a&item_type=feature&item_id=' . $featureId);
    [, $chgB] = $http('manager', 'GET', '/api.php?resource=changes&farm=1&client=client-b&item_type=feature&item_id=' . $featureId);
    $presenceB = is_array($chgB['presence'] ?? null) ? $chgB['presence'] : [];
    $names = array_column($presenceB, 'name');
    $clientIds = array_column($presenceB, 'client_id');
    $check(
        'the change feed shares who is viewing the same item',
        is_array($chgA['presence'] ?? null) && count($chgA['presence']) === 1
            && count($presenceB) === 2
            && in_array('client-a', $clientIds, true) && in_array('client-b', $clientIds, true)
            && in_array('Manager One', $names, true)
            && in_array('feature', array_column($presenceB, 'item_type'), true),
        json_encode($chgB),
    );

    /* ------------------------------- sessions ------------------------------- */
    [$login2Status] = $login('manager2', 'manager', 'manager-pass');
    [, $sessionsData] = $http('manager', 'GET', '/api.php?resource=sessions&farm=1');
    $sessionsList = is_array($sessionsData['sessions'] ?? null) ? $sessionsData['sessions'] : [];
    $currentCount = 0;
    $otherId = 0;
    foreach ($sessionsList as $sessionRow) {
        if (!empty($sessionRow['current'])) {
            $currentCount += 1;
        } elseif ($otherId === 0) {
            $otherId = (int) ($sessionRow['id'] ?? 0);
        }
    }
    [$revokeStatus, $revokedData] = $http('manager', 'DELETE', '/api.php?resource=sessions&farm=1&id=' . $otherId, null, $write);
    [$afterRevokeStatus, $afterRevoke] = $http('manager2', 'GET', '/api.php?resource=features&farm=1');
    $check(
        'active sessions mark this device, list another and revoke it',
        $login2Status === 200 && $currentCount === 1 && $otherId > 0
            && count($sessionsList) >= 2
            && $revokeStatus === 200 && (int) ($revokedData['revoked'] ?? 0) === 1
            && $afterRevokeStatus === 401 && ($afterRevoke['code'] ?? '') === 'session_revoked',
        "login {$login2Status}, current {$currentCount}, other {$otherId}, revoke {$revokeStatus}, after {$afterRevokeStatus}",
    );

    /* -------------------------------- calendar ------------------------------- */
    $due = gmdate('Y-m-d', time() + 86400);
    [$remStatus] = $http('manager', 'POST', '/api.php?resource=reminders&farm=1', [
        'title' => 'Calendar check dose', 'kind' => 'animal', 'due_on' => $due,
    ], $write);
    [$calOnStatus, $calOn] = $http('manager', 'POST', '/api.php?resource=calendar&farm=1', [], $write);
    $calUrl = (string) ($calOn['url'] ?? '');
    $token1 = '';
    if (preg_match('/token=([^&]+)/', $calUrl, $tokenMatch)) {
        $token1 = urldecode($tokenMatch[1]);
    }
    $icsStatus = 0;
    $icsBody = '';
    $icsHeaders = '';
    if ($token1 !== '') {
        $icsCh = curl_init($base . '/api.php?resource=calendar&farm=1&token=' . rawurlencode($token1));
        curl_setopt_array($icsCh, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10]);
        $icsRaw = (string) curl_exec($icsCh);
        $icsStatus = (int) curl_getinfo($icsCh, CURLINFO_RESPONSE_CODE);
        $icsSize = (int) curl_getinfo($icsCh, CURLINFO_HEADER_SIZE);
        $icsHeaders = substr($icsRaw, 0, $icsSize);
        $icsBody = substr($icsRaw, $icsSize);
        curl_close($icsCh);
    }
    [$calRotateStatus, $calRotated] = $http('manager', 'POST', '/api.php?resource=calendar&farm=1', [], $write);
    $token2 = '';
    if (preg_match('/token=([^&]+)/', (string) ($calRotated['url'] ?? ''), $tokenMatch)) {
        $token2 = urldecode($tokenMatch[1]);
    }
    $oldStatus = 0;
    if ($token1 !== '') {
        $oldCh = curl_init($base . '/api.php?resource=calendar&farm=1&token=' . rawurlencode($token1));
        curl_setopt_array($oldCh, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        curl_exec($oldCh);
        $oldStatus = (int) curl_getinfo($oldCh, CURLINFO_RESPONSE_CODE);
        curl_close($oldCh);
    }
    [$calOffStatus] = $http('manager', 'DELETE', '/api.php?resource=calendar&farm=1', null, $write);
    [$calStateStatus, $calState] = $http('manager', 'GET', '/api.php?resource=calendar&farm=1');
    $check(
        'the private calendar feed signs a link, rotates it and turns it off',
        $remStatus === 201 && $calOnStatus === 200 && ($calOn['active'] ?? false) === true
            && $token1 !== '' && $icsStatus === 200
            && stripos($icsHeaders, 'text/calendar') !== false
            && str_contains($icsBody, 'BEGIN:VCALENDAR') && str_contains($icsBody, 'Calendar check dose')
            && $calRotateStatus === 200 && $token2 !== '' && $token2 !== $token1
            && $oldStatus === 403
            && $calOffStatus === 204 && $calStateStatus === 200 && ($calState['active'] ?? true) === false,
        "ics {$icsStatus}, old {$oldStatus}, off {$calOffStatus}, state " . json_encode($calState),
    );

    /* ------------------------------ CSV import undo -------------------------- */
    [, $currentFeatures] = $http('manager', 'GET', '/api.php?resource=features&farm=1');
    $nameBefore = array_column(is_array($currentFeatures) ? $currentFeatures : [], 'name');
    $importName = 'CSV undo paddock ' . bin2hex(random_bytes(3));
    $importEid = 'CSV-UNDO-' . bin2hex(random_bytes(3));
    [$importStatus, $imported] = $http('manager', 'POST', '/api.php?resource=import&farm=1', [
        'features' => [[
            'name' => $importName, 'category' => 'pasture',
            'points' => [[-37.7, 144.7], [-37.7, 144.71], [-37.71, 144.71], [-37.71, 144.7]],
            'notes' => 'Undo me',
        ]],
        'animals' => [[
            'eid' => $importEid, 'name' => 'Undo cow', 'species' => 'Cattle', 'area_name' => $importName,
        ]],
    ], $write);
    $importId = (int) ($imported['import_id'] ?? 0);
    [$previewHistStatus, $previewHist] = $http('manager', 'GET', '/api.php?resource=history&farm=1&id=' . $importId . '&preview=1');
    $undoStatus = 0;
    $undoData = [];
    if ($importId > 0) {
        [$undoStatus, $undoData] = $http('manager', 'POST', '/api.php?resource=history&farm=1', ['id' => $importId], $write);
    }
    [, $afterFeatures] = $http('manager', 'GET', '/api.php?resource=features&farm=1');
    [, $afterAnimals] = $http('manager', 'GET', '/api.php?resource=livestock&farm=1');
    $namesAfter = array_column(is_array($afterFeatures) ? $afterFeatures : [], 'name');
    $eidsAfter = array_column(is_array($afterAnimals) ? $afterAnimals : [], 'eid');
    $check(
        'a CSV import returns an undo id, previews it and removes the imported rows',
        $importStatus === 200 && $importId > 0
            && $previewHistStatus === 200 && ($previewHist['can_restore'] ?? false) === true
            && ($previewHist['action'] ?? '') === 'csv-import'
            && $undoStatus === 200 && ($undoData['action'] ?? '') === 'csv-import-undo'
            && (int) ($undoData['features'] ?? 0) === 1 && (int) ($undoData['animals'] ?? 0) === 1
            && in_array($importName, $nameBefore, false) === false
            && !in_array($importName, $namesAfter, true) && !in_array($importEid, $eidsAfter, true),
        "import {$importStatus}/{$importId}, preview {$previewHistStatus}, undo {$undoStatus}, body " . json_encode($undoData),
    );

    /* --------------------------- sign-in log filters ------------------------- */
    [$logStatus, $logRows] = $http('manager', 'GET', '/api.php?resource=auth-log&farm=1&action=login&limit=1');
    $logOk = $logStatus === 200 && is_array($logRows) && count($logRows) === 1
        && ($logRows[0]['action'] ?? '') === 'login';
    $cursor = (int) ($logRows[0]['id'] ?? 0);
    [$olderStatus, $olderRows] = $http('manager', 'GET', '/api.php?resource=auth-log&farm=1&action=login&before=' . $cursor . '&limit=10');
    if ($olderStatus === 200 && is_array($olderRows)) {
        foreach ($olderRows as $logRow) {
            if ((int) ($logRow['id'] ?? 0) >= $cursor || ($logRow['action'] ?? '') !== 'login') {
                $logOk = false;
                break;
            }
        }
    }
    [$csvStatus, , $csvRaw, $csvHeaders] = $http('manager', 'GET', '/api.php?resource=auth-log&farm=1&export=csv&action=login');
    $check(
        'the sign-in log filters by event, pages with a cursor and exports CSV',
        $logOk && $olderStatus === 200
            && $csvStatus === 200 && stripos($csvHeaders, 'text/csv') !== false
            && stripos($csvHeaders, 'Content-Disposition: attachment') !== false
            && str_contains($csvRaw, "date,actor,action,detail,ip") && str_contains($csvRaw, 'manager'),
        "filter {$logStatus}, older {$olderStatus}, csv {$csvStatus}",
    );

    /* --------------------------- per-field conflict -------------------------- */
    [$createStatus, $created] = $http('manager', 'POST', '/api.php?resource=features&farm=1', [
        'name' => 'Merge field area', 'category' => 'pasture', 'notes' => 'Original note',
        'points' => [[-37.72, 144.72], [-37.72, 144.73], [-37.73, 144.73], [-37.73, 144.72]],
    ], $write);
    $mergeId = (int) ($created['id'] ?? 0);
    $mergeVersion = (int) ($created['version'] ?? 0);
    [$staleStatus, $staleData] = $http('manager', 'PATCH', '/api.php?resource=features&farm=1&id=' . $mergeId, [
        'name' => 'Server name', 'notes' => 'Server note', 'base_version' => $mergeVersion,
    ], $write);
    $serverVersion = (int) ($staleData['version'] ?? 0);
    [$conflictStatus, $conflict] = $http('manager', 'PATCH', '/api.php?resource=features&farm=1&id=' . $mergeId, [
        'name' => 'Mine name', 'notes' => 'Mine note', 'base_version' => $mergeVersion,
    ], $write);
    [$mergeStatus, $merged] = $http('manager', 'PATCH', '/api.php?resource=features&farm=1&id=' . $mergeId, [
        'notes' => 'Mine note',
    ], $write);
    $check(
        'a stale save is refused and a field-only retry keeps the server name and takes my note',
        $createStatus === 201 && $staleStatus === 200 && $serverVersion > $mergeVersion
            && $conflictStatus === 409 && ($conflict['code'] ?? '') === 'stale_version'
            && $mergeStatus === 200
            && ($merged['name'] ?? '') === 'Server name' && ($merged['notes'] ?? '') === 'Mine note'
            && (int) ($merged['version'] ?? 0) === $serverVersion + 1,
        "create {$createStatus}, stale {$staleStatus}, conflict {$conflictStatus}, merge {$mergeStatus}, body " . json_encode($merged),
    );

    /* ------------------------------ retention ------------------------------- */
    $oldAuth = (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}auth_log`")->fetchColumn();
    $oldHist = (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}history`")->fetchColumn();
    $pdo->exec("UPDATE `{$prefix}auth_log` SET created_at = DATE_SUB(NOW(), INTERVAL 400 DAY)");
    $pdo->exec("UPDATE `{$prefix}history` SET created_at = DATE_SUB(NOW(), INTERVAL 800 DAY)");
    $pdo->exec("UPDATE `{$prefix}backup_snapshots` SET created_at = DATE_SUB(NOW(), INTERVAL 120 DAY)");
    $pdo->exec("UPDATE `{$prefix}presence` SET seen_at = " . (time() - 3 * 86400));
    $pdo->exec("UPDATE `{$prefix}sessions` SET seen_at = " . (time() - 40 * 86400));
    $pdo->exec("INSERT INTO `{$prefix}client_ops` (farm_id, op_id, resource, result_status, result_body, created_at)
        VALUES (1, 'old-op-" . bin2hex(random_bytes(3)) . "', 'features', 200, '{}', DATE_SUB(NOW(), INTERVAL 60 DAY))");
    $retentionStore = new FarmStore($pdo, $prefix, [
        'retention' => ['auth_log_days' => 1, 'history_days' => 1, 'client_ops_days' => 1, 'snapshot_days' => 1],
    ]);
    $retentionStore->setFarm(1);
    $pruned = $retentionStore->pruneRetention();
    $remaining = [
        'auth_log' => (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}auth_log`")->fetchColumn(),
        'history' => (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}history`")->fetchColumn(),
        'client_ops' => (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}client_ops`")->fetchColumn(),
        'snapshots' => (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}backup_snapshots`")->fetchColumn(),
        'presence' => (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}presence`")->fetchColumn(),
        'sessions' => (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}sessions`")->fetchColumn(),
    ];
    $check(
        'retention pruning removes old audit, history, result, snapshot, presence and session rows',
        $oldAuth > 0 && $oldHist > 0
            && ($pruned['auth_log'] ?? 0) >= $oldAuth && ($pruned['history'] ?? 0) >= $oldHist
            && ($pruned['client_ops'] ?? 0) >= 1 && ($pruned['snapshots'] ?? 0) >= 1
            && ($pruned['presence'] ?? 0) >= 1 && ($pruned['sessions'] ?? 0) >= 1
            && array_sum($remaining) === 0,
        'pruned ' . json_encode($pruned) . ', remaining ' . json_encode($remaining),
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
    if (isset($server) && $server instanceof PDO && preg_match('/^pasture_remaining_check_[a-f0-9]+$/', $tempDb)) {
        $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
    }
    $removeDir($tempRoot);
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'REMAINING FOLLOWUPS CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
