<?php
declare(strict_types=1);

/*
 * Check the harvest yield, harvest report and maintenance reminder work.
 * Run: php tests/new-followups-api-check.php
 *
 * It makes a temporary database, a temporary web root and a temporary PHP
 * server, then removes everything it made. It never opens the farm database.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

require_once dirname(__DIR__) . '/lib/FarmStore.php';
require_once __DIR__ . '/api-login.php';

$root = dirname(__DIR__);
$config = require $root . '/core/config.php';
$dsn = (string) ($config['dsn'] ?? '');
$prefix = (string) ($config['prefix'] ?? 'farm_');
preg_match('/dbname=([^;]+)/', $dsn, $match);
$farmDb = $match[1] ?? '';
$serverDsn = trim((string) preg_replace('/dbname=[^;]*;?/', '', $dsn), ';');
$suffix = bin2hex(random_bytes(4));
$tempDb = 'pasture_newfollow_check_' . $suffix;
$tempRoot = sys_get_temp_dir() . '/farm-newfollow-check-' . $suffix;
$webRoot = $tempRoot . '/web';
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
        if (is_dir($path) && !is_link($path)) {
            $removeDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
};
$copyDir = static function (string $from, string $to) use (&$copyDir): void {
    if (!is_dir($to) && !mkdir($to, 0777, true) && !is_dir($to)) {
        throw new RuntimeException('Could not make folder ' . $to);
    }
    foreach (scandir($from) ?: [] as $item) {
        if ($item === '.' || $item === '..' || $item === 'config.local.php') {
            continue;
        }
        $source = $from . '/' . $item;
        $target = $to . '/' . $item;
        if (is_dir($source)) {
            $copyDir($source, $target);
        } elseif (!copy($source, $target)) {
            throw new RuntimeException('Could not copy ' . $source);
        }
    }
};
$authCookie = '';
$authCsrf = '';
$request = static function (string $method, string $url, ?array $body = null) use (&$authCookie, &$authCsrf): array {
    $headerText = "Content-Type: application/json\r\nX-Farm-Request: 1\r\n";
    if ($authCookie !== '') {
        $headerText .= 'Cookie: ' . $authCookie . "\r\n";
    }
    if ($authCsrf !== '') {
        $headerText .= 'X-Farm-CSRF: ' . $authCsrf . "\r\n";
    }
    $options = [
        'http' => [
            'method' => $method,
            'header' => $headerText,
            'ignore_errors' => true,
            'timeout' => 10,
        ],
    ];
    if ($body !== null) {
        $options['http']['content'] = json_encode($body, JSON_UNESCAPED_SLASHES);
    }
    $raw = @file_get_contents($url, false, stream_context_create($options));
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int) $m[1];
            break;
        }
    }
    return [$status, $raw === false ? '' : $raw];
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
    if (!mkdir($uploadDir, 0777, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Could not make the upload folder.');
    }
    if (!mkdir($webRoot, 0777, true) && !is_dir($webRoot)) {
        throw new RuntimeException('Could not make the web root.');
    }
    if (!mkdir($webRoot . '/core', 0777, true) && !is_dir($webRoot . '/core')) {
        throw new RuntimeException('Could not make the core folder.');
    }
    foreach (['api.php', 'config.php'] as $file) {
        if (!copy($root . '/core/' . $file, $webRoot . '/core/' . $file)) {
            throw new RuntimeException('Could not copy core/' . $file);
        }
    }
    file_put_contents($webRoot . '/api.php', "<?php\nrequire __DIR__ . '/core/api.php';\n");
    $copyDir($root . '/lib', $webRoot . '/lib');

    $store = new FarmStore($pdo, $prefix);
    $store->ensureSchema();
    $store->seedIfEmpty();
    // Keep the showcase rain data out of the fixed-date report checks below.
    $pdo->exec("DELETE FROM `{$prefix}rainfall`");
    $square = [[-37.65, 144.75], [-37.65, 144.751], [-37.651, 144.751], [-37.651, 144.75]];
    $east = $store->createFeature(['name' => 'East crop ' . $suffix, 'category' => 'crop', 'crop_type' => 'Oats', 'points' => $square]);
    $west = $store->createFeature(['name' => 'West crop ' . $suffix, 'category' => 'crop', 'crop_type' => 'Barley', 'points' => $square]);
    $harvestOne = $store->createRecord([
        'feature_id' => $east['id'], 'kind' => 'harvest', 'record_date' => '2026-11-10',
        'note' => 'Oats cut', 'yield_amount' => 1200, 'yield_unit' => 'kg',
    ]);
    $check(
        'a harvest record stores its yield amount and unit',
        (float) $harvestOne['yield_amount'] === 1200.0 && $harvestOne['yield_unit'] === 'kg',
        json_encode([$harvestOne['yield_amount'] ?? null, $harvestOne['yield_unit'] ?? null]),
    );
    $harvestTwo = $store->createRecord([
        'feature_id' => $east['id'], 'kind' => 'harvest', 'record_date' => '2026-12-01',
        'note' => 'Second cut', 'yield_amount' => 1.5, 'yield_unit' => 't',
    ]);
    $store->createRecord([
        'feature_id' => $west['id'], 'kind' => 'harvest', 'record_date' => '2026-12-05',
        'note' => 'West cut', 'yield_amount' => 40, 'yield_unit' => 'bales',
    ]);
    $store->createRecord([
        'feature_id' => $east['id'], 'kind' => 'harvest', 'record_date' => '2026-12-06',
        'note' => 'No yield yet',
    ]);
    $grazing = $store->createRecord([
        'feature_id' => $east['id'], 'kind' => 'grazing', 'record_date' => '2026-12-02',
        'note' => 'Steers', 'yield_amount' => 99, 'yield_unit' => 't',
    ]);
    $check(
        'a record that is not a harvest clears the yield fields',
        $grazing['yield_amount'] === null && $grazing['yield_unit'] === '',
        json_encode([$grazing['yield_amount'] ?? null, $grazing['yield_unit'] ?? null]),
    );
    $badYield = '';
    try {
        $store->createRecord([
            'feature_id' => $east['id'], 'kind' => 'harvest', 'record_date' => '2026-12-07',
            'note' => 'Bad yield', 'yield_amount' => -5, 'yield_unit' => 'kg',
        ]);
    } catch (FarmStoreError $error) {
        $badYield = $error->getMessage();
    }
    $check('a negative harvest yield is refused', str_contains($badYield, 'yield amount'), $badYield);
    $badUnit = '';
    try {
        $store->createRecord([
            'feature_id' => $east['id'], 'kind' => 'harvest', 'record_date' => '2026-12-07',
            'note' => 'Bad unit', 'yield_amount' => 5, 'yield_unit' => 'crates',
        ]);
    } catch (FarmStoreError $error) {
        $badUnit = $error->getMessage();
    }
    $check('an unknown yield unit is refused', str_contains($badUnit, 'yield unit'), $badUnit);

    $report = $store->harvestReport();
    $eastRows = array_values(array_filter($report['rows'], static fn (array $row): bool => $row['feature_id'] === (int) $east['id']));
    $eastKg = null;
    $eastT = null;
    foreach ($eastRows as $row) {
        if ($row['yield_unit'] === 'kg') {
            $eastKg = $row;
        }
        if ($row['yield_unit'] === 't') {
            $eastT = $row;
        }
    }
    $check(
        'the harvest report totals yield by area and unit',
        $eastKg !== null && (float) $eastKg['total_yield'] === 1200.0 && (int) $eastKg['harvest_count'] === 1
            && $eastT !== null && (float) $eastT['total_yield'] === 1.5 && (int) $eastT['harvest_count'] === 1
            && $eastT['last_harvest_on'] === '2026-12-01',
        json_encode($eastRows),
    );
    $eastBales = null;
    foreach ($report['rows'] as $row) {
        if ($row['feature_id'] === (int) $west['id'] && $row['yield_unit'] === 'bales') {
            $eastBales = $row;
        }
    }
    $check(
        'the harvest report adds kg totals, area size, crop and yield per hectare',
        $eastKg !== null && $eastT !== null
            && ($eastKg['crop_type'] ?? '') === 'Oats'
            && (float) ($eastKg['total_kg'] ?? 0) === 1200.0
            && (float) ($eastT['total_kg'] ?? 0) === 1500.0
            && (float) ($eastKg['area_ha'] ?? 0) > 0
            && (float) ($eastKg['yield_per_ha'] ?? 0) > 0
            && ($eastKg['yield_per_ha_unit'] ?? '') === 'kg/ha'
            && $eastBales !== null && $eastBales['total_kg'] === null && $eastBales['yield_per_ha'] === null,
        json_encode([$eastKg, $eastT, $eastBales]),
    );
    $cropFiltered = $store->harvestReport(null, null, 'oat');
    $cropIds = array_map(static fn (array $row): int => (int) $row['feature_id'], $cropFiltered['rows']);
    $seasonFiltered = $store->harvestReport(null, null, null, '2026');
    $seasonIds = array_map(static fn (array $row): int => (int) $row['feature_id'], $seasonFiltered['rows']);
    $otherSeason = $store->harvestReport(null, null, null, '2025');
    $check(
        'the harvest report filters by crop and season year',
        in_array((int) $east['id'], $cropIds, true) && !in_array((int) $west['id'], $cropIds, true)
            && in_array((int) $east['id'], $seasonIds, true) && in_array((int) $west['id'], $seasonIds, true)
            && count($otherSeason['rows']) === 0 && ($seasonFiltered['season'] ?? '') === '2026',
        json_encode(['crop' => $cropIds, 'season' => $seasonIds, 'other' => count($otherSeason['rows'])]),
    );
    $badSeason = '';
    try {
        $store->harvestReport(null, null, null, '20xx');
    } catch (FarmStoreError $error) {
        $badSeason = $error->getMessage();
    }
    $check('the harvest report refuses an invalid season year', str_contains($badSeason, 'season year'), $badSeason);
    $dated = $store->harvestReport('2026-11-01', '2026-11-30');
    $datedIds = array_map(static fn (array $row): int => (int) $row['feature_id'], $dated['rows']);
    $check(
        'the harvest report filters by date range',
        in_array((int) $east['id'], $datedIds, true) && !in_array((int) $west['id'], $datedIds, true),
        json_encode($dated['rows']),
    );
    $badDate = '';
    try {
        $store->harvestReport('2026-13-40', null);
    } catch (FarmStoreError $error) {
        $badDate = $error->getMessage();
    }
    $check('the harvest report refuses an invalid date', str_contains($badDate, 'valid start date'), $badDate);

    $deleted = $harvestTwo['id'];
    $store->deleteRecord($deleted);
    $restored = $store->restoreRecord($deleted);
    $check(
        'a deleted harvest record keeps its yield when restored',
        (float) ($restored['yield_amount'] ?? 0) === 1.5 && ($restored['yield_unit'] ?? '') === 't',
        json_encode([$restored['yield_amount'] ?? null, $restored['yield_unit'] ?? null]),
    );

    $csv = $store->exportCsv('records');
    $check(
        'the records CSV includes the harvest yield columns',
        str_contains((string) ($csv['csv'] ?? ''), 'yield_amount,yield_unit'),
        substr((string) ($csv['csv'] ?? ''), 0, 160),
    );

    $reminder = $store->createReminder([
        'title' => 'Service pump ' . $suffix, 'kind' => 'maintenance', 'due_on' => '2026-12-20',
        'repeat_days' => 14, 'note' => 'Water service', 'entity_type' => 'feature', 'entity_id' => $east['id'],
    ]);
    $check(
        'a maintenance reminder saves with its linked area and repeat',
        ($reminder['kind'] ?? '') === 'maintenance' && (int) ($reminder['repeat_days'] ?? 0) === 14
            && ($reminder['entity_type'] ?? '') === 'feature' && (int) ($reminder['entity_id'] ?? 0) === (int) $east['id'],
        json_encode($reminder),
    );

    /* HTTP API check on a temporary server and database. */
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $address = (string) stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr($address, strrpos($address, ':') + 1);
    $env = array_merge($_ENV, [
        'FARM_DSN' => $tempDsn,
        'FARM_DB_USER' => (string) $config['user'],
        'FARM_DB_PASSWORD' => (string) $config['password'],
        'FARM_TABLE_PREFIX' => $prefix,
        'FARM_UPLOAD_DIR' => $uploadDir,
        'FARM_BACKUP_DIR' => $tempRoot . '/backup',
        'FARM_AUTH_MODE' => 'login',
        'FARM_AUTH_USERS' => json_encode([
            'check-manager' => [
                'name' => 'Check Manager',
                'password_hash' => password_hash('check-pass-123', PASSWORD_DEFAULT),
                'role' => 'manager',
                'farms' => '*',
            ],
        ], JSON_UNESCAPED_SLASHES),
        'FARM_SESSION_NAME' => 'farm_newfollow_check_' . $suffix,
    ]);
    $proc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $webRoot],
        [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']],
        $pipes,
        $tempRoot,
        $env
    );
    if (!is_resource($proc)) {
        throw new RuntimeException('Could not start the temporary PHP server.');
    }
    $base = 'http://127.0.0.1:' . $port;
    $api = $base . '/api.php';
    $ready = false;
    for ($try = 0; $try < 50; $try += 1) {
        [$status] = $request('GET', $api . '?resource=auth');
        if ($status > 0) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        throw new RuntimeException('The temporary PHP server did not start.');
    }
    $login = farmApiLogin($base, 'check-manager', 'check-pass-123');
    $authCookie = $login['cookie'];
    $authCsrf = $login['csrf'];
    [$status, $raw] = $request('GET', $api . '?resource=harvest-report&farm=1');
    $apiReport = json_decode($raw, true);
    $apiRows = array_values(array_filter($apiReport['rows'] ?? [], static fn (array $row): bool => (int) ($row['feature_id'] ?? 0) === (int) $east['id']));
    $check(
        'the API harvest report route returns the totals',
        $ready && count($apiRows) === 3
            && array_reduce($apiRows, static fn (float $sum, array $row): float => $sum + (float) $row['total_yield'], 0.0) === 1201.5,
        "status {$status}, body {$raw}",
    );
    [$filterStatus, $filterRaw] = $request('GET', $api . '?resource=harvest-report&farm=1&crop=oats&season=2026');
    $filterData = json_decode($filterRaw, true);
    $filterIds = array_map(static fn (array $row): int => (int) ($row['feature_id'] ?? 0), $filterData['rows'] ?? []);
    $check(
        'the API harvest report accepts crop and season filters',
        $filterStatus === 200 && in_array((int) $east['id'], $filterIds, true)
            && !in_array((int) $west['id'], $filterIds, true)
            && ($filterData['crop'] ?? '') === 'oats' && ($filterData['season'] ?? '') === '2026',
        "status {$filterStatus}, body {$filterRaw}",
    );
    [$status, $raw] = $request('POST', $api . '?resource=records&farm=1', [
        'feature_id' => $west['id'], 'kind' => 'harvest', 'record_date' => '2026-12-08',
        'note' => 'API harvest', 'yield_amount' => 12.5, 'yield_unit' => 'bu',
    ]);
    $created = json_decode($raw, true);
    $check(
        'the API saves a harvest yield',
        $status === 201 && (float) ($created['yield_amount'] ?? 0) === 12.5 && ($created['yield_unit'] ?? '') === 'bu',
        "status {$status}, body {$raw}",
    );
    [$status, $raw] = $request('POST', $api . '?resource=reminders&farm=1', [
        'title' => 'API service ' . $suffix, 'kind' => 'maintenance', 'due_on' => '2026-12-21',
        'repeat_days' => 30, 'entity_type' => 'feature', 'entity_id' => $west['id'],
    ]);
    $apiReminder = json_decode($raw, true);
    $check(
        'the API saves a maintenance reminder',
        $status === 201 && ($apiReminder['kind'] ?? '') === 'maintenance'
            && (int) ($apiReminder['repeat_days'] ?? 0) === 30,
        "status {$status}, body {$raw}",
    );

    /* Treatment rules with a second dose day and the API route. */
    $rule = $store->createTreatmentRule([
        'species' => 'Cattle', 'medicine' => 'Penicillin',
        'meat_days' => 21, 'milk_days' => 5, 'dose_days' => 3, 'note' => 'Second dose check',
    ]);
    $check(
        'a treatment rule stores the second dose days',
        (int) ($rule['dose_days'] ?? 0) === 3 && (int) ($rule['meat_days'] ?? 0) === 21,
        json_encode($rule),
    );
    $badDose = '';
    try {
        $store->createTreatmentRule(['species' => 'Cattle', 'medicine' => 'Bad dose', 'dose_days' => 5000]);
    } catch (FarmStoreError $error) {
        $badDose = $error->getMessage();
    }
    $check('a treatment rule refuses a second dose over 3650 days', str_contains($badDose, 'withdrawal days'), $badDose);
    [$ruleStatus, $ruleRaw] = $request('GET', $api . '?resource=treatment-rules&farm=1');
    $ruleData = json_decode($ruleRaw, true);
    $apiRule = null;
    foreach (is_array($ruleData) ? $ruleData : [] as $row) {
        if (($row['medicine'] ?? '') === 'Penicillin') {
            $apiRule = $row;
        }
    }
    $check(
        'the API treatment rule route returns the second dose days',
        $ruleStatus === 200 && (int) ($apiRule['dose_days'] ?? 0) === 3,
        "status {$ruleStatus}, body {$ruleRaw}",
    );

    /* Rain report by month and area, and the season compare on harvest yields. */
    $store->createRainfall(['rain_date' => '2026-11-15', 'amount_mm' => 10, 'note' => 'Farm rain']);
    $store->createRainfall(['rain_date' => '2026-11-20', 'amount_mm' => 5, 'area_id' => $east['id'], 'note' => 'East rain']);
    $store->createRainfall(['rain_date' => '2026-12-01', 'amount_mm' => 20, 'note' => 'December rain']);
    $store->createRainfall(['rain_date' => '2026-10-05', 'amount_mm' => 3, 'area_id' => $west['id'], 'note' => 'Old west rain']);
    $rainReport = $store->rainReport('2026-11-01', '2026-12-31');
    $nov = $rainReport['months'][0] ?? [];
    $dec = $rainReport['months'][1] ?? [];
    $eastSum = null;
    $westSum = null;
    foreach ($rainReport['areas'] ?? [] as $areaRow) {
        if ((int) ($areaRow['area_id'] ?? 0) === (int) $east['id']) {
            $eastSum = $areaRow;
        }
        if ((int) ($areaRow['area_id'] ?? 0) === (int) $west['id']) {
            $westSum = $areaRow;
        }
    }
    $novEast = null;
    foreach ($nov['areas'] ?? [] as $areaRow) {
        if ((int) ($areaRow['area_id'] ?? 0) === (int) $east['id']) {
            $novEast = $areaRow;
        }
    }
    $check(
        'the rain report gives monthly farm and area totals',
        ($rainReport['from'] ?? '') === '2026-11-01' && ($rainReport['to'] ?? '') === '2026-12-31'
            && count($rainReport['months'] ?? []) === 2
            && ($nov['month'] ?? '') === '2026-11' && (float) ($nov['farm_mm'] ?? 0) === 15.0
            && (int) ($nov['farm_days'] ?? 0) === 2 && (float) ($dec['farm_mm'] ?? 0) === 20.0
            && (float) ($novEast['mm'] ?? -1) === 15.0 && (int) ($novEast['days'] ?? 0) === 2
            && $eastSum !== null && (float) $eastSum['mm'] === 35.0
            && $westSum !== null && (float) $westSum['mm'] === 30.0
            && (float) ($rainReport['totals']['farm_mm'] ?? 0) === 35.0
            && (int) ($rainReport['totals']['farm_days'] ?? 0) === 3,
        json_encode($rainReport),
    );
    $badRain = '';
    try {
        $store->rainReport('2026-13-40', null);
    } catch (FarmStoreError $error) {
        $badRain = $error->getMessage();
    }
    $check('the rain report refuses an invalid date', str_contains($badRain, 'valid start date'), $badRain);
    [$rainStatus, $rainRaw] = $request('GET', $api . '?resource=rain-report&farm=1&from=2026-11-01&to=2026-12-31');
    $rainData = json_decode($rainRaw, true);
    $check(
        'the API rain report route returns monthly totals',
        $rainStatus === 200 && count($rainData['months'] ?? []) === 2
            && (float) ($rainData['totals']['farm_mm'] ?? 0) === 35.0,
        "status {$rainStatus}, body {$rainRaw}",
    );

    $store->createRecord([
        'feature_id' => $east['id'], 'kind' => 'harvest', 'record_date' => '2025-11-15',
        'note' => 'Last season', 'yield_amount' => 1, 'yield_unit' => 't',
    ]);
    $store->createRainfall(['rain_date' => '2025-07-01', 'amount_mm' => 120, 'note' => 'Last year rain']);
    $compare = $store->harvestReport(null, null, null, '2026', '2025');
    $compareIds = array_map(static fn (array $row): int => (int) $row['feature_id'], $compare['compare_rows'] ?? []);
    $check(
        'the harvest report compares two seasons with kg per hectare and rain totals',
        ($compare['season'] ?? '') === '2026' && ($compare['compare_season'] ?? '') === '2025'
            && in_array((int) $east['id'], $compareIds, true)
            && !in_array((int) $west['id'], $compareIds, true)
            && (float) ($compare['rain']['season'] ?? -1) === 38.0
            && (float) ($compare['rain']['compare'] ?? -1) === 120.0
            && count($compare['rows'] ?? []) > 0,
        json_encode($compare),
    );
    $compareDefault = $store->harvestReport(null, null, null, null, '2025');
    $check(
        'a season compare with no season uses the current year',
        ($compareDefault['season'] ?? '') === gmdate('Y') && ($compareDefault['compare_season'] ?? '') === '2025',
        json_encode([$compareDefault['season'] ?? null, $compareDefault['compare_season'] ?? null]),
    );
    $badCompare = '';
    try {
        $store->harvestReport(null, null, null, '2026', '20xx');
    } catch (FarmStoreError $error) {
        $badCompare = $error->getMessage();
    }
    $check('the harvest report refuses an invalid compare season', str_contains($badCompare, 'season year'), $badCompare);
    [$compareStatus, $compareRaw] = $request('GET', $api . '?resource=harvest-report&farm=1&season=2026&compare=2025');
    $compareData = json_decode($compareRaw, true);
    $check(
        'the API harvest report accepts a compare season',
        $compareStatus === 200 && ($compareData['compare_season'] ?? '') === '2025'
            && (float) ($compareData['rain']['compare'] ?? -1) === 120.0,
        "status {$compareStatus}, body {$compareRaw}",
    );
} catch (Throwable $error) {
    $check('the check runs to the end', false, $error->getMessage());
} finally {
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
    $removeDir($tempRoot);
    if ($pdo !== null) {
        $pdo = null;
        try {
            $server = new PDO($serverDsn, $config['user'], $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
        } catch (Throwable $error) {
            /* the database may not exist */
        }
    }
}

foreach ($checks as $line) {
    echo $line . "\n";
}
$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL ')));
echo 'NEW FOLLOWUPS API ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
