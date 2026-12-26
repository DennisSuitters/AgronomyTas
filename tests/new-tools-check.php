<?php
declare(strict_types=1);

/*
 * Check the ten new farm tools on a temporary database and a temporary web root.
 * Run: php tests/new-tools-check.php
 *
 * It checks task assignment and proof photos, pasture cover, spray and
 * fertiliser fields, scouting issues, backup and restore of proof and issue
 * photos, the OpenWeatherMap key and alerts, town search choices, forecast
 * advice, cache cleanup and the weather API routes.
 * It never opens the farm database and removes all its temporary files.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

require_once dirname(__DIR__) . '/lib/FarmStore.php';
require_once dirname(__DIR__) . '/lib/FarmAccounts.php';
require_once __DIR__ . '/api-login.php';

$root = dirname(__DIR__);
$config = require $root . '/core/config.php';
$dsn = (string) ($config['dsn'] ?? '');
$prefix = (string) ($config['prefix'] ?? 'farm_');
preg_match('/dbname=([^;]+)/', $dsn, $match);
$farmDb = $match[1] ?? '';
$serverDsn = trim((string) preg_replace('/dbname=[^;]*;?/', '', $dsn), ';');
$suffix = bin2hex(random_bytes(4));
$tempDb = 'pasture_newtools_check_' . $suffix;
$tempRoot = sys_get_temp_dir() . '/farm-newtools-check-' . $suffix;
$webRoot = $tempRoot . '/web';
$uploadDir = $tempRoot . '/uploads';
$weatherRoot = $tempRoot . '/weather';
$weatherLog = $tempRoot . '/weather.log';
$serverLog = $tempRoot . '/server.log';
$pdo = null;
$proc = null;
$weatherProc = null;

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
    if (!str_contains($url, 'share=')) {
        if ($authCookie !== '') {
            $headerText .= 'Cookie: ' . $authCookie . "\r\n";
        }
        if ($authCsrf !== '') {
            $headerText .= 'X-Farm-CSRF: ' . $authCsrf . "\r\n";
        }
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
$freePort = static function (): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $address = (string) stream_socket_get_name($socket, false);
    fclose($socket);
    return (int) substr($address, strrpos($address, ':') + 1);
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
    foreach ([$uploadDir, $webRoot, $weatherRoot . '/data/2.5', $weatherRoot . '/data/3.0', $weatherRoot . '/geo/1.0'] as $folder) {
        if (!mkdir($folder, 0777, true) && !is_dir($folder)) {
            throw new RuntimeException('Could not make the folder ' . $folder);
        }
    }
    putenv('FARM_UPLOAD_DIR=' . $uploadDir);
    putenv('FARM_BACKUP_DIR=' . $tempRoot . '/backup');

    /* Fake OpenWeatherMap server: one heavy rain and wind slot, then a calm slot. */
    $forecast = [
        'city' => [
            'name' => 'Melbourne', 'timezone' => 0,
            'sunrise' => time() - 1000, 'sunset' => time() + 36000,
        ],
        'list' => [
            [
                'dt' => time() + 3600,
                'main' => ['temp' => 19.4, 'feels_like' => 18.0, 'humidity' => 82, 'pressure' => 1008],
                'weather' => [['description' => 'heavy rain', 'icon' => '10d']],
                'wind' => ['speed' => 12.0, 'gust' => 18.0],
                'rain' => ['3h' => 12.5],
                'clouds' => ['all' => 90],
                'visibility' => 9000,
                'pop' => 0.8,
            ],
            [
                'dt' => time() + 7200,
                'main' => ['temp' => 22.0],
                'weather' => [['description' => 'clear sky', 'icon' => '01d']],
                'wind' => ['speed' => 3.0, 'gust' => 5.0],
                'pop' => 0.1,
            ],
        ],
    ];
    $currentWeather = [
        'dt' => time(),
        'name' => 'Melbourne',
        'main' => ['temp' => 18.6, 'feels_like' => 18.0, 'humidity' => 82, 'pressure' => 1008],
        'weather' => [['description' => 'light rain', 'icon' => '10d']],
        'wind' => ['speed' => 8.0, 'gust' => 12.0],
        'rain' => ['1h' => 1.2],
        'clouds' => ['all' => 90],
        'visibility' => 9000,
        'sys' => ['sunrise' => time() - 1000, 'sunset' => time() + 36000],
    ];
    file_put_contents($weatherRoot . '/data/2.5/weather', json_encode($currentWeather));
    file_put_contents($weatherRoot . '/data/2.5/forecast', json_encode($forecast));
    file_put_contents($weatherRoot . '/geo/1.0/direct', json_encode([[
        'name' => 'Hobart', 'state' => 'Tasmania', 'country' => 'AU', 'lat' => -42.8821, 'lon' => 147.3272,
    ]]));
    $now = time();
    $oneCall = [
        'timezone' => 'Australia/Melbourne',
        'timezone_offset' => 36000,
        'current' => [
            'dt' => $now, 'temp' => 16.2, 'feels_like' => 15.8, 'humidity' => 70, 'pressure' => 1012,
            'weather' => [['description' => 'overcast clouds', 'icon' => '04d']],
            'wind' => ['speed' => 4.0, 'gust' => 6.0], 'clouds' => ['all' => 80], 'visibility' => 10000,
            'sunrise' => $now - 1000, 'sunset' => $now + 36000,
        ],
        'hourly' => array_map(static function (int $index) use ($now): array {
            return [
                'dt' => $now + $index * 3600,
                'temp' => 15 + ($index % 6),
                'weather' => [['description' => $index === 3 ? 'heavy rain' : 'clear sky', 'icon' => $index === 3 ? '10d' : '01d']],
                'wind' => ['speed' => $index === 6 ? 12.0 : 3.0, 'gust' => $index === 6 ? 18.0 : 5.0],
                'rain' => ['1h' => $index === 3 ? 12.5 : 0],
                'pop' => $index === 3 ? 0.8 : 0.1,
            ];
        }, range(0, 47)),
        'daily' => array_map(static function (int $index) use ($now): array {
            return [
                'dt' => $now + $index * 86400,
                'temp' => ['max' => 22 + $index, 'min' => 12 + $index],
                'weather' => [['description' => 'partly cloudy', 'icon' => '02d']],
            ];
        }, range(0, 7)),
        'alerts' => [[
            'event' => 'Severe thunderstorm warning', 'sender_name' => 'Bureau of Meteorology',
            'description' => 'Storms likely in the afternoon.', 'start' => $now + 600, 'end' => $now + 7200,
        ]],
    ];
    file_put_contents($weatherRoot . '/data/3.0/onecall', json_encode($oneCall));
    file_put_contents($weatherRoot . '/router.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
header('Content-Type: application/json');
if (($_GET['appid'] ?? '') === 'badkey123456') {
    http_response_code(401);
    echo json_encode(['cod' => 401, 'message' => 'Invalid API key']);
    return true;
}
if ($path === '/hook') {
    file_put_contents(__DIR__ . '/../hook.log', (string) file_get_contents('php://input') . "\n", FILE_APPEND);
    echo json_encode(['ok' => true]);
    return true;
}
if ($path === '/data/3.0/onecall' && ($_GET['appid'] ?? '') === 'fiveonly123456') {
    http_response_code(401);
    echo json_encode(['cod' => 401, 'message' => 'Invalid API key']);
    return true;
}
if ($path === '/geo/1.0/direct' && ($_GET['q'] ?? '') === 'Nowhere') {
    echo '[]';
    return true;
}
if ($path === '/geo/1.0/direct' && ($_GET['q'] ?? '') === 'Richmond') {
    echo json_encode([
        ['name' => 'Richmond', 'state' => 'Tasmania', 'country' => 'AU', 'lat' => -42.735, 'lon' => 147.438],
        ['name' => 'Richmond', 'state' => 'Victoria', 'country' => 'AU', 'lat' => -37.8183, 'lon' => 145.0],
    ]);
    return true;
}
$file = __DIR__ . $path;
if (is_file($file)) {
    readfile($file);
    return true;
}
http_response_code(404);
echo '{}';
return true;
PHP);
    $weatherPort = $freePort();
    $weatherProc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $weatherPort, '-t', $weatherRoot, $weatherRoot . '/router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $weatherLog, 'a'], 2 => ['file', $weatherLog, 'a']],
        $pipes,
        $tempRoot
    );
    if (!is_resource($weatherProc)) {
        throw new RuntimeException('Could not start the fake weather server.');
    }
    $weatherBase = 'http://127.0.0.1:' . $weatherPort;
    $weatherReady = false;
    for ($try = 0; $try < 50; $try += 1) {
        [$status] = $request('GET', $weatherBase . '/data/2.5/forecast?lat=1&lon=1');
        if ($status === 200) {
            $weatherReady = true;
            break;
        }
        usleep(100000);
    }
    $check('the fake OpenWeatherMap server answers', $weatherReady, 'no answer');

    $testConfig = $config;
    $testConfig['weather'] = [
        'openweather_api_key' => '', 'base_url' => $weatherBase,
        'key_secret' => 'weather-test-secret',
        'cache_seconds' => 600, 'stale_seconds' => 86400,
    ];
    $store = new FarmStore($pdo, $prefix, $testConfig);
    $store->ensureSchema();
    $store->seedIfEmpty();
    $square = [[-37.65, 144.75], [-37.65, 144.751], [-37.651, 144.751], [-37.651, 144.75]];
    $east = $store->createFeature([
        'name' => 'East pasture ' . $suffix, 'category' => 'pasture', 'crop_type' => 'Ryegrass',
        'points' => $square, 'pasture_cover' => 2200, 'cover_date' => '2026-12-20',
        'grazing_days' => 10, 'rest_days' => 14,
    ]);

    /* Gates get stable ids, and keep them when gates move or go. */
    $gated = $store->createFeature([
        'name' => 'Gate id pasture ' . $suffix, 'category' => 'pasture', 'points' => $square,
        'gates' => [
            ['at' => 0.2, 'width' => 2.4, 'swing' => 'in', 'hinge' => 'left'],
            ['at' => 0.7, 'width' => 3.0, 'swing' => 'out', 'hinge' => 'right'],
        ],
    ]);
    $gateIds = array_column($gated['gates'] ?? [], 'id');
    $gateIdsValid = count($gateIds) === 2 && count(array_unique($gateIds)) === 2;
    foreach ($gateIds as $gateId) {
        if (!is_string($gateId) || preg_match('/^g[a-f0-9]{8}$/', $gateId) !== 1) {
            $gateIdsValid = false;
        }
    }
    $check(
        'new gates get a unique stable id',
        $gateIdsValid,
        json_encode($gateIds),
    );
    $firstGate = $gated['gates'][0] ?? [];
    $secondGate = $gated['gates'][1] ?? [];
    $reordered = $store->updateFeature((int) $gated['id'], [
        'gates' => [$secondGate, $firstGate], 'base_version' => $gated['version'],
    ]);
    $reorderedIds = array_column($reordered['gates'] ?? [], 'id');
    $check(
        'a gate keeps its id when the gates are reordered',
        $reorderedIds === [$secondGate['id'] ?? null, $firstGate['id'] ?? null],
        json_encode($reorderedIds),
    );
    $removed = $store->updateFeature((int) $gated['id'], [
        'gates' => [$firstGate], 'base_version' => $reordered['version'],
    ]);
    $notesOnly = $store->updateFeature((int) $gated['id'], [
        'notes' => 'Keep the gate id', 'base_version' => $removed['version'],
    ]);
    $check(
        'a gate keeps its id when another gate is removed or the area notes change',
        array_column($removed['gates'] ?? [], 'id') === [$firstGate['id'] ?? null]
            && array_column($notesOnly['gates'] ?? [], 'id') === [$firstGate['id'] ?? null],
        json_encode([array_column($removed['gates'] ?? [], 'id'), array_column($notesOnly['gates'] ?? [], 'id')]),
    );
    $badIdGate = $store->updateFeature((int) $gated['id'], [
        'gates' => [
            array_merge($firstGate, ['id' => '1']),
            array_merge($firstGate, ['id' => 'gdup1234']),
            array_merge($secondGate, ['id' => 'gdup1234']),
        ],
        'base_version' => $notesOnly['version'],
    ]);
    $fixedIds = array_column($badIdGate['gates'] ?? [], 'id');
    $check(
        'a numeric or repeated gate id is replaced with a stable id',
        count($fixedIds) === 3 && count(array_unique($fixedIds)) === 3
            && !in_array('1', $fixedIds, true)
            && $fixedIds[0] !== 'gdup1234'
            && $fixedIds[1] === 'gdup1234'
            && $fixedIds[2] !== 'gdup1234',
        json_encode($fixedIds),
    );
    $changedName = 'Changed area ' . $suffix;
    $store->updateFeature((int) $gated['id'], [
        'name' => $changedName, 'notes' => 'Area change saved to the database',
        'pasture_cover' => 1850, 'cover_date' => '2026-12-21',
        'base_version' => $badIdGate['version'],
    ]);
    $areaFarmId = $store->farmId();
    $reloadedStore = new FarmStore($pdo, $prefix, $testConfig);
    $reloadedStore->setFarm($areaFarmId);
    $reloadedArea = $reloadedStore->feature((int) $gated['id']);
    $dbArea = $pdo->prepare("SELECT name, notes, pasture_cover, cover_date FROM `{$prefix}features` WHERE id = ? AND farm_id = ?");
    $dbArea->execute([(int) $gated['id'], $areaFarmId]);
    $dbAreaRow = $dbArea->fetch(PDO::FETCH_ASSOC);
    $check(
        'an area change is stored in the database and read back',
        ($reloadedArea['name'] ?? '') === $changedName
            && ($reloadedArea['notes'] ?? '') === 'Area change saved to the database'
            && (float) ($reloadedArea['pasture_cover'] ?? 0) === 1850.0
            && ($reloadedArea['cover_date'] ?? '') === '2026-12-21'
            && ($dbAreaRow['name'] ?? '') === $changedName
            && ($dbAreaRow['notes'] ?? '') === 'Area change saved to the database'
            && (float) ($dbAreaRow['pasture_cover'] ?? 0) === 1850.0
            && ($dbAreaRow['cover_date'] ?? '') === '2026-12-21',
        json_encode(['area' => $reloadedArea['name'] ?? null, 'db' => $dbAreaRow]),
    );

    /* Pasture cover and sale target weight. */
    $check(
        'an area saves its pasture cover and cover date',
        (float) ($east['pasture_cover'] ?? 0) === 2200.0 && ($east['cover_date'] ?? '') === '2026-12-20',
        json_encode([$east['pasture_cover'] ?? null, $east['cover_date'] ?? null]),
    );
    $coverErrors = [];
    foreach ([-1, 'abc', 20001] as $badCover) {
        try {
            $store->updateFeature((int) $east['id'], ['pasture_cover' => $badCover]);
        } catch (FarmStoreError $error) {
            $coverErrors[] = $error->getMessage();
        }
    }
    $lowCover = $store->updateFeature((int) $east['id'], ['pasture_cover' => 0]);
    $highCover = $store->updateFeature((int) $east['id'], ['pasture_cover' => 20000]);
    $restoredCover = $store->updateFeature((int) $east['id'], ['pasture_cover' => 2200, 'cover_date' => '2026-12-20']);
    $check(
        'pasture cover accepts its limits and rejects bad values',
        count($coverErrors) === 3 && count(array_filter($coverErrors, static fn (string $message): bool => str_contains($message, 'Pasture cover'))) === 3
            && (float) ($lowCover['pasture_cover'] ?? -1) === 0.0
            && (float) ($highCover['pasture_cover'] ?? -1) === 20000.0
            && (float) ($restoredCover['pasture_cover'] ?? 0) === 2200.0,
        json_encode([$coverErrors, $lowCover['pasture_cover'] ?? null, $highCover['pasture_cover'] ?? null]),
    );
    $animal = $store->createAnimal([
        'eid' => '9820000123' . substr($suffix, 0, 3), 'name' => 'Sale steer ' . $suffix,
        'species' => 'Cattle', 'weight_kg' => 520, 'target_weight_kg' => 600, 'area_id' => $east['id'],
    ]);
    $check(
        'an animal saves its target sale weight',
        (float) ($animal['target_weight_kg'] ?? 0) === 600.0,
        json_encode($animal['target_weight_kg'] ?? null),
    );
    $targetErrors = [];
    foreach ([-1, 'abc'] as $badTarget) {
        try {
            $store->updateAnimal((int) $animal['id'], ['target_weight_kg' => $badTarget, 'base_version' => $store->animal((int) $animal['id'])['version']]);
        } catch (FarmStoreError $error) {
            $targetErrors[] = $error->getMessage();
        }
    }
    $clearedTarget = $store->updateAnimal((int) $animal['id'], ['target_weight_kg' => null, 'base_version' => $store->animal((int) $animal['id'])['version']]);
    $restoredTarget = $store->updateAnimal((int) $animal['id'], ['target_weight_kg' => 600, 'base_version' => $clearedTarget['version']]);
    $check(
        'a target sale weight rejects negative and text values and can be cleared',
        count($targetErrors) === 2 && count(array_filter($targetErrors, static fn (string $message): bool => str_contains($message, 'Target weight'))) === 2
            && array_key_exists('target_weight_kg', $clearedTarget) && $clearedTarget['target_weight_kg'] === null
            && (float) ($restoredTarget['target_weight_kg'] ?? 0) === 600.0,
        json_encode($targetErrors),
    );

    /* Map import keeps a KML or GeoJSON description as the area notes. */
    $store->importGeoJson([
        'type' => 'FeatureCollection',
        'features' => [[
            'type' => 'Feature',
            'properties' => ['name' => 'KML note area ' . $suffix, 'description' => 'Good grass'],
            'geometry' => [
                'type' => 'Polygon',
                'coordinates' => [[[144.75, -37.65], [144.751, -37.65], [144.751, -37.651], [144.75, -37.65]]],
            ],
        ]],
    ]);
    $importedArea = null;
    foreach ($store->features() as $row) {
        if (($row['name'] ?? '') === 'KML note area ' . $suffix) {
            $importedArea = $row;
        }
    }
    $check(
        'a map file description is saved as the area notes',
        $importedArea !== null && ($importedArea['notes'] ?? '') === 'Good grass',
        json_encode($importedArea['notes'] ?? null),
    );

    /* Duplicate map imports are skipped with a clear message. */
    $dupName = 'Dup import ' . $suffix;
    $dupCollection = [
        'type' => 'FeatureCollection',
        'features' => [[
            'type' => 'Feature',
            'properties' => ['name' => $dupName],
            'geometry' => [
                'type' => 'Polygon',
                'coordinates' => [[[144.76, -37.65], [144.761, -37.65], [144.761, -37.651], [144.76, -37.65]]],
            ],
        ]],
    ];
    $dupFirst = $store->importGeoJson($dupCollection);
    $dupPreview = $store->previewGeoJson($dupCollection);
    $dupSecond = $store->importGeoJson($dupCollection);
    $check(
        'a duplicate map import is skipped with a message',
        ($dupFirst['features'] ?? 0) === 1 && ($dupPreview['features'] ?? -1) === 0
            && ($dupPreview['skipped'] ?? 0) === 1
            && str_contains((string) ($dupPreview['errors'][0] ?? ''), 'An item named "' . $dupName . '" already exists.')
            && ($dupSecond['features'] ?? -1) === 0 && ($dupSecond['skipped'] ?? 0) === 1,
        json_encode([$dupFirst['features'] ?? null, $dupPreview['errors'] ?? null, $dupSecond['skipped'] ?? null]),
    );
    $sameFile = $store->previewGeoJson([
        'type' => 'FeatureCollection',
        'features' => [
            ['type' => 'Feature', 'properties' => ['name' => 'Same file ' . $suffix], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[144.77, -37.65], [144.771, -37.65], [144.771, -37.651], [144.77, -37.65]]]]],
            ['type' => 'Feature', 'properties' => ['name' => 'Same file ' . $suffix], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[144.78, -37.65], [144.781, -37.65], [144.781, -37.651], [144.78, -37.65]]]]],
        ],
    ]);
    $check(
        'two items with the same name in one file keep only the first',
        ($sameFile['features'] ?? 0) === 1 && ($sameFile['skipped'] ?? 0) === 1,
        json_encode([$sameFile['features'] ?? null, $sameFile['skipped'] ?? null]),
    );

    /* Spray and fertiliser records. */
    $spray = $store->createRecord([
        'feature_id' => $east['id'], 'kind' => 'spray', 'record_date' => '2026-12-18',
        'note' => 'Weed spray', 'product' => 'Glyphosate 450', 'rate' => '2 L/ha',
        'reentry_until' => '2026-12-19', 'harvest_withhold_until' => '2027-01-10',
    ]);
    $check(
        'a spray record saves its product, rate and waiting dates',
        ($spray['product'] ?? '') === 'Glyphosate 450' && ($spray['rate'] ?? '') === '2 L/ha'
            && ($spray['reentry_until'] ?? '') === '2026-12-19'
            && ($spray['harvest_withhold_until'] ?? '') === '2027-01-10',
        json_encode($spray),
    );
    $fertiliser = $store->createRecord([
        'feature_id' => $east['id'], 'kind' => 'fertiliser', 'record_date' => '2026-12-19',
        'note' => 'Urea top dress', 'product' => 'Urea', 'rate' => '100 kg/ha',
        'reentry_until' => '2026-12-20', 'harvest_withhold_until' => '2027-01-05',
    ]);
    $check(
        'a fertiliser record saves its product, rate and waiting dates',
        ($fertiliser['product'] ?? '') === 'Urea' && ($fertiliser['rate'] ?? '') === '100 kg/ha'
            && ($fertiliser['harvest_withhold_until'] ?? '') === '2027-01-05',
        json_encode($fertiliser),
    );
    $badDateMessage = '';
    try {
        $store->createRecord([
            'feature_id' => $east['id'], 'kind' => 'spray', 'record_date' => '2026-12-18',
            'note' => 'Bad date', 'reentry_until' => '2027-02-30',
        ]);
    } catch (FarmStoreError $error) {
        $badDateMessage = $error->getMessage();
    }
    $badPinMessage = '';
    try {
        $store->createRecord([
            'feature_id' => $east['id'], 'kind' => 'issue', 'record_date' => '2026-12-18',
            'note' => 'Bad pin', 'issue_type' => 'Pest', 'severity' => 'high', 'issue_status' => 'open',
            'lat' => 95, 'lng' => 144.75,
        ]);
    } catch (FarmStoreError $error) {
        $badPinMessage = $error->getMessage();
    }
    $check(
        'spray and issue fields reject bad dates and map pins',
        str_contains($badDateMessage, 'valid date') && str_contains($badPinMessage, 'valid latitude and longitude'),
        json_encode([$badDateMessage, $badPinMessage]),
    );

    /* Active withholding dates for the farm. */
    $withholdDay = static fn (int $days): string => (new DateTimeImmutable('now'))
        ->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    $activeWithholding = $store->createRecord([
        'feature_id' => $east['id'], 'kind' => 'spray', 'record_date' => $withholdDay(0),
        'note' => 'Active withhold note', 'product' => 'Active spray',
        'reentry_until' => $withholdDay(5), 'harvest_withhold_until' => $withholdDay(10),
    ]);
    $expiredWithholding = $store->createRecord([
        'feature_id' => $east['id'], 'kind' => 'spray', 'record_date' => $withholdDay(-10),
        'note' => 'Expired withhold note', 'product' => 'Expired spray',
        'reentry_until' => $withholdDay(-5), 'harvest_withhold_until' => $withholdDay(-2),
    ]);
    $withholdings = $store->activeWithholdings();
    $withholdingIds = array_column($withholdings, 'id');
    $activeWithholdingRow = null;
    foreach ($withholdings as $row) {
        if ((int) ($row['id'] ?? 0) === (int) $activeWithholding['id']) {
            $activeWithholdingRow = $row;
        }
    }
    $store->setShareScope(['pasture'], true);
    $sharedWithholdings = $store->activeWithholdings();
    $store->setShareScope(null, false);
    $sharedWithholdingNotes = true;
    foreach ($sharedWithholdings as $row) {
        if (($row['note'] ?? '') !== '') {
            $sharedWithholdingNotes = false;
        }
    }
    $check(
        'active withholdings include current spray and fertiliser records only',
        in_array((int) $activeWithholding['id'], array_map('intval', $withholdingIds), true)
            && !in_array((int) $expiredWithholding['id'], array_map('intval', $withholdingIds), true)
            && $activeWithholdingRow !== null
            && ($activeWithholdingRow['feature_name'] ?? '') === $east['name']
            && ($activeWithholdingRow['kind'] ?? '') === 'spray'
            && ($activeWithholdingRow['reentry_until'] ?? '') === $withholdDay(5),
        json_encode([$withholdingIds, $activeWithholding['id'], $expiredWithholding['id']]),
    );
    $check(
        'shared active withholdings hide notes',
        count($sharedWithholdings) >= 1 && $sharedWithholdingNotes,
        json_encode(array_column($sharedWithholdings, 'note')),
    );

    /* Scouting issue with a map pin and a photo. */
    $issue = $store->createRecord([
        'feature_id' => $east['id'], 'kind' => 'issue', 'record_date' => '2026-12-20',
        'note' => 'Thistles by the gate ' . $suffix, 'issue_type' => 'Pest', 'severity' => 'high',
        'issue_status' => 'open', 'lat' => -37.6505, 'lng' => 144.7505,
    ]);
    $check(
        'a scouting issue saves its type, severity, status and pin',
        ($issue['kind'] ?? '') === 'issue' && ($issue['issue_type'] ?? '') === 'Pest'
            && ($issue['severity'] ?? '') === 'high' && ($issue['issue_status'] ?? '') === 'open'
            && (float) ($issue['lat'] ?? 0) === -37.6505 && (float) ($issue['lng'] ?? 0) === 144.7505,
        json_encode($issue),
    );
    $pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    $issuePhoto = $store->createPhoto([
        'entity_type' => 'record', 'entity_id' => $issue['id'], 'data_url' => $pixel,
        'caption' => 'Scouting issue photo',
    ]);
    $issueRows = $store->records();
    $issueRow = null;
    foreach ($issueRows as $row) {
        if ((int) $row['id'] === (int) $issue['id']) {
            $issueRow = $row;
        }
    }
    $check(
        'an issue photo is stored and shown on its record',
        $issueRow !== null && str_starts_with((string) ($issueRow['photo_thumb'] ?? ''), 'data:image/')
            && count($store->photos('record', (int) $issue['id'])) === 1,
        json_encode($issueRow['photo_thumb'] ?? null),
    );

    /* Photo folder and URL options can point at the CMS media folder. */
    $mediaPhotoDir = $tempRoot . '/cms-media/farm-photos';
    $mediaConfig = $testConfig;
    $mediaConfig['photos'] = array_replace(
        is_array($testConfig['photos'] ?? null) ? $testConfig['photos'] : [],
        ['dir' => $mediaPhotoDir, 'url' => '/AuroraCMS/media/farm-photos'],
    );
    $mediaStore = new FarmStore($pdo, $prefix, $mediaConfig);
    $mediaStore->setFarm($areaFarmId);
    $mediaPhoto = $mediaStore->createPhoto([
        'entity_type' => 'feature', 'entity_id' => $east['id'], 'data_url' => $pixel,
        'caption' => 'CMS media photo',
    ]);
    $mediaUrl = (string) ($mediaPhoto['data_url'] ?? '');
    $mediaRelative = substr($mediaUrl, strlen('/AuroraCMS/media/farm-photos/'));
    $mediaPath = $mediaPhotoDir . '/' . $mediaRelative;
    $mediaBackup = $mediaStore->backup();
    $mediaBackupData = '';
    foreach ($mediaBackup['photos'] ?? [] as $mediaBackupPhoto) {
        if ((int) ($mediaBackupPhoto['id'] ?? 0) === (int) ($mediaPhoto['id'] ?? 0)) {
            $mediaBackupData = (string) ($mediaBackupPhoto['data_url'] ?? '');
        }
    }
    $check(
        'photo folder and URL options point at the CMS media folder',
        str_starts_with($mediaUrl, '/AuroraCMS/media/farm-photos/')
            && str_starts_with($mediaRelative, $areaFarmId . '/')
            && is_file($mediaPath)
            && !is_file($uploadDir . '/photos/' . $mediaRelative)
            && str_starts_with($mediaBackupData, 'data:image/'),
        $mediaUrl,
    );
    $resolvedIssue = $store->createRecord([
        'feature_id' => $east['id'], 'kind' => 'issue', 'record_date' => '2026-12-18',
        'note' => 'Resolved thistles ' . $suffix, 'issue_type' => 'Pest', 'severity' => 'low',
        'issue_status' => 'resolved', 'lat' => -37.6506, 'lng' => 144.7506,
    ]);
    $openIssues = $store->openIssues();
    $openIssueNotes = array_column($openIssues, 'note');
    $openIssuesOnlyOpen = true;
    foreach ($openIssues as $row) {
        if (($row['kind'] ?? '') !== 'issue' || ($row['issue_status'] ?? '') === 'resolved') {
            $openIssuesOnlyOpen = false;
        }
    }
    $check(
        'the open issue list returns open issues and leaves resolved issues out',
        $openIssuesOnlyOpen && in_array('Thistles by the gate ' . $suffix, $openIssueNotes, true)
            && !in_array('Resolved thistles ' . $suffix, $openIssueNotes, true)
            && !in_array((int) $resolvedIssue['id'], array_column($openIssues, 'id'), true),
        json_encode($openIssueNotes),
    );

    /* Task assignment and proof photo. */
    $store->setActor('Sam Worker');
    $reminder = $store->createReminder([
        'title' => 'Check trough ' . $suffix, 'kind' => 'maintenance', 'due_on' => '2026-12-22',
        'note' => 'Fix the float', 'assignee' => 'Ana', 'done' => true, 'done_by' => 'Ana',
        'entity_type' => 'feature', 'entity_id' => $east['id'],
    ]);
    $check(
        'a reminder saves its worker and who marked it done',
        ($reminder['assignee'] ?? '') === 'Ana' && ($reminder['done_by'] ?? '') === 'Ana'
            && (bool) ($reminder['done'] ?? false) && !empty($reminder['done_at']),
        json_encode($reminder),
    );
    $proofPhoto = $store->createPhoto([
        'entity_type' => 'reminder', 'entity_id' => $reminder['id'], 'data_url' => $pixel,
        'caption' => 'Task proof',
    ]);
    $store->updateReminder((int) $reminder['id'], [
        'proof_photo_id' => $proofPhoto['id'], 'base_version' => $reminder['version'],
    ]);
    $reminderRow = null;
    foreach ($store->reminders() as $row) {
        if ((int) $row['id'] === (int) $reminder['id']) {
            $reminderRow = $row;
        }
    }
    $check(
        'a reminder proof photo links to the task and shows a thumbnail',
        $reminderRow !== null && (int) ($reminderRow['proof_photo_id'] ?? 0) === (int) $proofPhoto['id']
            && str_starts_with((string) ($reminderRow['proof_thumb'] ?? ''), 'data:image/'),
        json_encode([$reminderRow['proof_photo_id'] ?? null, $reminderRow['proof_thumb'] ?? null]),
    );

    /* Backup and restore keep the linked proof and issue photos. */
    $backup = $store->backup();
    $backupReminder = null;
    foreach ($backup['reminders'] ?? [] as $row) {
        if (($row['title'] ?? '') === 'Check trough ' . $suffix) {
            $backupReminder = $row;
        }
    }
    $backupHasProof = false;
    $backupHasIssuePhoto = false;
    foreach ($backup['photos'] ?? [] as $row) {
        if (($row['entity_type'] ?? '') === 'reminder' && (int) ($row['entity_id'] ?? 0) === (int) $reminder['id']) {
            $backupHasProof = true;
        }
        if (($row['entity_type'] ?? '') === 'record' && (int) ($row['entity_id'] ?? 0) === (int) $issue['id']) {
            $backupHasIssuePhoto = true;
        }
    }
    $check(
        'the backup includes the reminder proof link, proof photo and issue photo',
        $backupReminder !== null && (int) ($backupReminder['proof_photo_id'] ?? 0) === (int) $proofPhoto['id']
            && $backupHasProof && $backupHasIssuePhoto,
        json_encode([$backupReminder['proof_photo_id'] ?? null, $backupHasProof, $backupHasIssuePhoto]),
    );
    $store->restoreBackup($backup);
    $restoredReminder = null;
    foreach ($store->reminders() as $row) {
        if (($row['title'] ?? '') === 'Check trough ' . $suffix) {
            $restoredReminder = $row;
        }
    }
    $restoredProofPhotos = $restoredReminder !== null ? $store->photos('reminder', (int) $restoredReminder['id']) : [];
    $restoredIssue = null;
    foreach ($store->records() as $row) {
        if (($row['note'] ?? '') === 'Thistles by the gate ' . $suffix) {
            $restoredIssue = $row;
        }
    }
    $restoredIssuePhotos = $restoredIssue !== null ? $store->photos('record', (int) $restoredIssue['id']) : [];
    $check(
        'a backup restore keeps the reminder proof photo linked to its task',
        $restoredReminder !== null && !empty($restoredProofPhotos)
            && (int) ($restoredReminder['proof_photo_id'] ?? 0) === (int) $restoredProofPhotos[0]['id']
            && str_starts_with((string) ($restoredReminder['proof_thumb'] ?? ''), 'data:image/'),
        json_encode([$restoredReminder['proof_photo_id'] ?? null, array_column($restoredProofPhotos, 'id')]),
    );
    $check(
        'a backup restore keeps the scouting issue photo on its record',
        $restoredIssue !== null && !empty($restoredIssuePhotos)
            && str_starts_with((string) ($restoredIssue['photo_thumb'] ?? ''), 'data:image/')
            && ($restoredIssuePhotos[0]['caption'] ?? '') === 'Scouting issue photo',
        json_encode([$restoredIssue['photo_thumb'] ?? null, count($restoredIssuePhotos)]),
    );

    /* Scouting issues report filters and totals. */
    $issueReportAll = $store->issueReport();
    $issueReportOpen = $store->issueReport(null, null, 'Pest', 'high', 'open', (int) $restoredIssue['feature_id']);
    $issueReportItem = $issueReportOpen['items'][0] ?? [];
    $check(
        'the issues report lists filtered scouting issues with totals',
        ($issueReportOpen['totals']['total'] ?? 0) === 1 && ($issueReportOpen['totals']['open'] ?? 0) === 1
            && ($issueReportOpen['totals']['high'] ?? 0) === 1 && ($issueReportOpen['totals']['resolved'] ?? 0) === 0
            && ($issueReportItem['note'] ?? '') === 'Thistles by the gate ' . $suffix
            && ($issueReportItem['feature_name'] ?? '') === $east['name']
            && ($issueReportAll['totals']['total'] ?? 0) >= 2
            && ($issueReportAll['totals']['resolved'] ?? 0) >= 1,
        json_encode([$issueReportOpen['totals'] ?? null, $issueReportItem['note'] ?? null]),
    );
    $issueReportBad = '';
    try {
        $store->issueReport(null, null, 'Rocks');
    } catch (FarmStoreError $error) {
        $issueReportBad = $error->getMessage();
    }
    $issueReportDates = '';
    try {
        $store->issueReport('2026-12-20', '2026-12-01');
    } catch (FarmStoreError $error) {
        $issueReportDates = $error->getMessage();
    }
    $store->setShareScope(['pasture'], true);
    $sharedIssueReport = $store->issueReport();
    $store->setShareScope(null, false);
    $sharedNotesHidden = true;
    foreach ($sharedIssueReport['items'] as $row) {
        if (($row['note'] ?? '') !== '') {
            $sharedNotesHidden = false;
        }
    }
    $check(
        'the issues report rejects bad filters and hides notes on share links',
        str_contains($issueReportBad, 'issue type') && $issueReportDates !== ''
            && count($sharedIssueReport['items']) >= 1 && $sharedNotesHidden,
        json_encode([$issueReportBad, $issueReportDates, count($sharedIssueReport['items']), $sharedNotesHidden]),
    );

    /* GeoJSON and KML export include scouting issue pins. */
    $geoJson = $store->exportGeoJson();
    $geoIssue = null;
    foreach ($geoJson['features'] as $featureItem) {
        if (($featureItem['id'] ?? '') === 'issue-' . (int) $restoredIssue['id']) {
            $geoIssue = $featureItem;
        }
    }
    $check(
        'GeoJSON export includes scouting issues as point features',
        $geoIssue !== null && ($geoIssue['geometry']['type'] ?? '') === 'Point'
            && (float) ($geoIssue['geometry']['coordinates'][0] ?? 0) === 144.7505
            && (float) ($geoIssue['geometry']['coordinates'][1] ?? 0) === -37.6505
            && ($geoIssue['properties']['category'] ?? '') === 'scouting-issue'
            && (int) ($geoIssue['properties']['record_id'] ?? 0) === (int) $restoredIssue['id']
            && ($geoIssue['properties']['severity'] ?? '') === 'high',
        json_encode($geoIssue),
    );
    $specialArea = $store->createFeature([
        'name' => 'KML & <area> ' . $suffix, 'category' => 'pasture', 'notes' => 'Grass & clover', 'points' => $square,
    ]);
    $kmlExport = $store->exportKml();
    $kml = (string) ($kmlExport['kml'] ?? '');
    $check(
        'KML export has areas, gates and scouting issues with escaped text',
        str_contains($kml, '<kml xmlns="http://www.opengis.net/kml/2.2">')
            && str_contains($kml, '<Polygon><outerBoundaryIs><LinearRing><coordinates>')
            && str_contains($kml, 'KML &amp; &lt;area&gt; ' . $suffix)
            && str_contains($kml, 'Grass &amp; clover')
            && str_contains($kml, ' gate</name>')
            && str_contains($kml, 'Scouting issue: Pest - ' . $east['name'])
            && str_contains($kml, '144.7505,-37.6505,0')
            && str_ends_with($kml, "</kml>\n")
            && ($kmlExport['filename'] ?? '') === 'farm-map-' . gmdate('Y-m-d') . '.kml',
        substr($kml, 0, 300),
    );
    $store->deleteFeature((int) $specialArea['id']);

    /* Photo ownership: a proof photo must belong to that reminder and farm. */
    $ownerReminder = $store->createReminder([
        'title' => 'Owner task ' . $suffix, 'kind' => 'maintenance', 'due_on' => '2026-12-23',
    ]);
    $otherReminder = $store->createReminder([
        'title' => 'Other task ' . $suffix, 'kind' => 'maintenance', 'due_on' => '2026-12-23',
    ]);
    $ownerPhoto = $store->createPhoto([
        'entity_type' => 'reminder', 'entity_id' => $ownerReminder['id'], 'data_url' => $pixel,
        'caption' => 'Owner proof',
    ]);
    $wrongReminderProof = '';
    try {
        $store->updateReminder((int) $otherReminder['id'], [
            'proof_photo_id' => $ownerPhoto['id'], 'base_version' => $otherReminder['version'],
        ]);
    } catch (FarmStoreError $error) {
        $wrongReminderProof = $error->getMessage();
    }
    $wrongTypeProof = '';
    try {
        $store->updateReminder((int) $ownerReminder['id'], [
            'proof_photo_id' => $restoredIssuePhotos[0]['id'], 'base_version' => $ownerReminder['version'],
        ]);
    } catch (FarmStoreError $error) {
        $wrongTypeProof = $error->getMessage();
    }
    $newTaskProof = '';
    try {
        $store->createReminder([
            'title' => 'New task proof ' . $suffix, 'proof_photo_id' => $ownerPhoto['id'],
        ]);
    } catch (FarmStoreError $error) {
        $newTaskProof = $error->getMessage();
    }
    $otherFarm = $store->createFarm(['name' => 'Other farm ' . $suffix]);
    $originalFarmId = $store->farmId();
    $store->setFarm((int) $otherFarm['id']);
    $otherFarmReminder = $store->createReminder([
        'title' => 'Other farm task ' . $suffix, 'kind' => 'maintenance', 'due_on' => '2026-12-23',
    ]);
    $wrongFarmProof = '';
    try {
        $store->updateReminder((int) $otherFarmReminder['id'], [
            'proof_photo_id' => $ownerPhoto['id'], 'base_version' => $otherFarmReminder['version'],
        ]);
    } catch (FarmStoreError $error) {
        $wrongFarmProof = $error->getMessage();
    }
    $store->setFarm($originalFarmId);
    $ownerUpdated = $store->updateReminder((int) $ownerReminder['id'], [
        'proof_photo_id' => $ownerPhoto['id'], 'base_version' => $ownerReminder['version'],
    ]);
    $check(
        'a reminder refuses a proof photo from another task, item or farm',
        str_contains($wrongReminderProof, 'proof photo') && str_contains($wrongTypeProof, 'proof photo')
            && str_contains($newTaskProof, 'Add the task first') && str_contains($wrongFarmProof, 'proof photo')
            && (int) ($ownerUpdated['proof_photo_id'] ?? 0) === (int) $ownerPhoto['id'],
        json_encode([$wrongReminderProof, $wrongTypeProof, $newTaskProof, $wrongFarmProof]),
    );

    /* Share links cannot read reminder or record photos. */
    $shareFeature = $store->createFeature([
        'name' => 'Share pasture ' . $suffix, 'category' => 'pasture', 'points' => $square,
    ]);
    $shareFeaturePhoto = $store->createPhoto([
        'entity_type' => 'feature', 'entity_id' => $shareFeature['id'], 'data_url' => $pixel,
        'caption' => 'Share area photo',
    ]);
    $store->setShareScope([], false);
    $shareRecordPhotos = $store->photos('record', (int) $restoredIssue['id']);
    $shareReminderPhotos = $store->photos('reminder', (int) $ownerReminder['id']);
    $shareFeaturePhotos = $store->photos('feature', (int) $shareFeature['id']);
    $shareAllIds = array_map(static fn (array $row): int => (int) $row['id'], $store->allPhotos());
    $store->setShareScope(null, false);
    $check(
        'share links cannot read reminder or record photos',
        $shareRecordPhotos === [] && $shareReminderPhotos === []
            && count($shareFeaturePhotos) === 1 && (int) $shareFeaturePhotos[0]['id'] === (int) $shareFeaturePhoto['id']
            && in_array((int) $shareFeaturePhoto['id'], $shareAllIds, true)
            && !in_array((int) $ownerPhoto['id'], $shareAllIds, true)
            && !in_array((int) $restoredIssuePhotos[0]['id'], $shareAllIds, true),
        json_encode([count($shareRecordPhotos), count($shareReminderPhotos), $shareAllIds]),
    );

    /* Deleting, purging and unlinking photos remove the files and links. */
    $photoCount = static function (string $type, int $entityId) use ($pdo, $prefix): int {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$prefix}photos` WHERE entity_type = ? AND entity_id = ?");
        $stmt->execute([$type, $entityId]);
        return (int) $stmt->fetchColumn();
    };
    $storedFilePath = static function (string $publicPath) use ($uploadDir): string {
        return str_starts_with($publicPath, 'uploads/photos/')
            ? $uploadDir . '/photos/' . substr($publicPath, strlen('uploads/photos/')) : '';
    };
    $dropRecord = $store->createRecord([
        'feature_id' => (int) $restoredIssue['feature_id'], 'kind' => 'issue', 'record_date' => '2026-12-20',
        'note' => 'Drop issue ' . $suffix, 'issue_type' => 'Weed', 'severity' => 'low', 'issue_status' => 'open',
    ]);
    $store->createPhoto([
        'entity_type' => 'record', 'entity_id' => $dropRecord['id'], 'data_url' => $pixel,
        'caption' => 'Drop issue photo',
    ]);
    $dropRecordPhotoPath = (string) ($store->photos('record', (int) $dropRecord['id'])[0]['data_url'] ?? '');
    $dropRecordFile = $storedFilePath($dropRecordPhotoPath);
    $dropRecordFileExisted = $dropRecordFile !== '' && is_file($dropRecordFile);
    $store->deleteRecord((int) $dropRecord['id']);
    $recordPhotosGone = $photoCount('record', (int) $dropRecord['id']) === 0
        && $dropRecordFile !== '' && !is_file($dropRecordFile);
    $store->purgeRecord((int) $dropRecord['id']);
    $check(
        'deleting a record removes its photos and files, and purge keeps them gone',
        $dropRecordFileExisted && $recordPhotosGone && $photoCount('record', (int) $dropRecord['id']) === 0,
        json_encode([$dropRecordFileExisted, $dropRecordPhotoPath, $recordPhotosGone]),
    );

    $dropReminder = $store->createReminder([
        'title' => 'Drop task ' . $suffix, 'kind' => 'maintenance', 'due_on' => '2026-12-24',
    ]);
    $dropProof = $store->createPhoto([
        'entity_type' => 'reminder', 'entity_id' => $dropReminder['id'], 'data_url' => $pixel,
        'caption' => 'Drop proof',
    ]);
    $store->updateReminder((int) $dropReminder['id'], [
        'proof_photo_id' => $dropProof['id'], 'base_version' => $dropReminder['version'],
    ]);
    $dropProofPath = (string) ($store->photos('reminder', (int) $dropReminder['id'])[0]['data_url'] ?? '');
    $dropProofFile = $storedFilePath($dropProofPath);
    $dropProofExisted = $dropProofFile !== '' && is_file($dropProofFile);
    $store->deleteReminder((int) $dropReminder['id']);
    $binStmt = $pdo->prepare("SELECT proof_photo_id, deleted_at FROM `{$prefix}reminders` WHERE id = ?");
    $binStmt->execute([(int) $dropReminder['id']]);
    $binReminder = $binStmt->fetch();
    $restoredDrop = $store->restoreReminder((int) $dropReminder['id']);
    $store->deleteReminder((int) $dropReminder['id']);
    $store->purgeReminder((int) $dropReminder['id']);
    $check(
        'deleting a reminder removes its proof photo, clears the link and purge keeps it gone',
        $dropProofExisted && $binReminder !== false && $binReminder['deleted_at'] !== null
            && $binReminder['proof_photo_id'] === null && $photoCount('reminder', (int) $dropReminder['id']) === 0
            && !is_file($dropProofFile) && ($restoredDrop['proof_photo_id'] ?? null) === null,
        json_encode([$dropProofExisted, $binReminder, $restoredDrop['proof_photo_id'] ?? null]),
    );

    $unlinkReminder = $store->createReminder([
        'title' => 'Unlink task ' . $suffix, 'kind' => 'maintenance', 'due_on' => '2026-12-24',
    ]);
    $unlinkPhoto = $store->createPhoto([
        'entity_type' => 'reminder', 'entity_id' => $unlinkReminder['id'], 'data_url' => $pixel,
        'caption' => 'Unlink proof',
    ]);
    $store->updateReminder((int) $unlinkReminder['id'], [
        'proof_photo_id' => $unlinkPhoto['id'], 'base_version' => $unlinkReminder['version'],
    ]);
    $store->deletePhoto((int) $unlinkPhoto['id']);
    $unlinked = null;
    foreach ($store->reminders() as $row) {
        if ((int) $row['id'] === (int) $unlinkReminder['id']) {
            $unlinked = $row;
        }
    }
    $store->deleteReminder((int) $unlinkReminder['id']);
    $store->purgeReminder((int) $unlinkReminder['id']);
    $check(
        'deleting a proof photo clears the reminder proof link',
        $unlinked !== null && ($unlinked['proof_photo_id'] ?? null) === null,
        json_encode($unlinked['proof_photo_id'] ?? null),
    );

    /* OpenWeatherMap key and alerts. */
    $store->setWeatherApiKey('');
    $settingsBefore = $store->weatherSettings();
    $badKey = '';
    try {
        $store->setWeatherApiKey('bad key!');
    } catch (FarmStoreError $error) {
        $badKey = $error->getMessage();
    }
    $check(
        'the weather key needs a valid value and starts empty',
        !$settingsBefore['configured'] && str_contains($badKey, 'API key'),
        json_encode([$settingsBefore, $badKey]),
    );
    $saved = $store->setWeatherApiKey('testkey123456');
    $check(
        'a valid weather key is saved and is not sent back',
        $saved['configured'] === true && $saved['source'] === 'saved' && ($saved['mode'] ?? '') === 'forecast'
            && !array_key_exists('api_key', $saved) && !str_contains(json_encode($saved), 'testkey123456'),
        json_encode($saved),
    );
    $firstFarmId = $store->farmId();
    $keyStmt = $pdo->prepare("SELECT value FROM `{$prefix}meta` WHERE name = ?");
    $keyStmt->execute(['openweather_api_key']);
    $storedWeatherKey = (string) $keyStmt->fetchColumn();
    $backupWithWeatherKey = json_encode($store->backup());
    $check(
        'a saved weather key is encrypted at rest and stays out of backups',
        str_starts_with($storedWeatherKey, 'FARMENC1:') && !str_contains($storedWeatherKey, 'testkey123456')
            && !str_contains((string) $backupWithWeatherKey, 'testkey123456')
            && !str_contains((string) $backupWithWeatherKey, 'FARMENC1:'),
        substr($storedWeatherKey, 0, 24),
    );
    $weatherFarm = $store->createFarm(['name' => 'Weather farm ' . $suffix]);
    $store->setFarm((int) $weatherFarm['id']);
    $emptyOtherSettings = $store->weatherSettings();
    $store->setWeatherApiKey('secondkey123456');
    $secondSettings = $store->weatherSettings();
    $store->setFarm($firstFarmId);
    $firstSettings = $store->weatherSettings();
    $check(
        'a saved weather key applies to every farm',
        $emptyOtherSettings['configured'] === true && $emptyOtherSettings['source'] === 'saved'
            && $secondSettings['configured'] === true && $secondSettings['source'] === 'saved'
            && $firstSettings['configured'] === true && $firstSettings['source'] === 'saved',
        json_encode([$emptyOtherSettings, $secondSettings, $firstSettings]),
    );
    $forecastResult = $store->weatherForecast(-37.65, 144.75);
    $current = $forecastResult['current'] ?? [];
    $check(
        'the weather response builds current conditions from one forecast call',
        ($current['name'] ?? '') === 'Melbourne'
            && (float) ($current['temp_c'] ?? 0) === 19.4
            && (float) ($current['feels_like_c'] ?? 0) === 18.0
            && ($current['description'] ?? '') === 'heavy rain'
            && ($current['humidity'] ?? 0) === 82 && ($current['pressure_hpa'] ?? 0) === 1008
            && ($current['wind_kmh'] ?? 0) === 43 && ($current['gust_kmh'] ?? 65)
            && (float) ($current['rain_mm'] ?? 0) === 12.5 && ($current['clouds'] ?? 0) === 90
            && (float) ($current['visibility_km'] ?? 0) === 9.0
            && !empty($current['sunrise']) && !empty($current['sunset'])
            && count($forecastResult['items'] ?? []) === 2,
        json_encode(['current' => $current, 'items' => count($forecastResult['items'] ?? [])]),
    );
    $alertTypes = array_map(static fn (array $alert): string => (string) ($alert['type'] ?? ''), $forecastResult['alerts'] ?? []);
    $alertTitles = array_map(static fn (array $alert): string => (string) ($alert['title'] ?? ''), $forecastResult['alerts'] ?? []);
    $firstItem = $forecastResult['items'][0] ?? [];
    $check(
        'the forecast turns rain and wind into alerts',
        in_array('rain', $alertTypes, true) && in_array('wind', $alertTypes, true)
            && in_array('Rain likely', $alertTitles, true) && in_array('Wind watch', $alertTitles, true)
            && (float) ($firstItem['rain_mm'] ?? 0) === 12.5 && (float) ($firstItem['temp_c'] ?? 0) === 19.4
            && !empty($forecastResult['alerts'][0]['until'] ?? null),
        json_encode($forecastResult['alerts'] ?? []),
    );
    $keyTest = $store->testWeatherKey('testkey123456');
    $rejectedKeyMessage = '';
    try {
        $store->testWeatherKey('badkey123456');
    } catch (FarmStoreError $error) {
        $rejectedKeyMessage = $error->getMessage();
    }
    $check(
        'testing a weather key reports success and provider rejection',
        ($keyTest['ok'] ?? false) === true && ($keyTest['place'] ?? '') === 'Melbourne'
            && str_contains($rejectedKeyMessage, 'rejected the API key'),
        json_encode([$keyTest, $rejectedKeyMessage]),
    );
    $savedTown = $store->setWeatherLocation('Hobart');
    $notFoundTown = '';
    try {
        $store->setWeatherLocation('Nowhere');
    } catch (FarmStoreError $error) {
        $notFoundTown = $error->getMessage();
    }
    $badPin = '';
    try {
        $store->setWeatherLocation('95,147');
    } catch (FarmStoreError $error) {
        $badPin = $error->getMessage();
    }
    $richmondMatches = $store->searchWeatherLocations('Richmond')['matches'] ?? [];
    $pickedLocation = $store->setWeatherLocation('Richmond, Victoria, AU', -37.8183, 145.0);
    $pinLocation = $store->setWeatherLocation('-42.9, 147.3');
    $clearedLocation = $store->setWeatherLocation('');
    $check(
        'a weather location can be a town, coordinates or empty for the farm centre',
        str_contains((string) ($savedTown['location']['label'] ?? ''), 'Hobart')
            && abs((float) ($savedTown['location']['lat'] ?? 0) + 42.8821) < 0.001
            && str_contains($notFoundTown, 'Town not found') && str_contains($badPin, 'valid latitude')
            && ($pinLocation['location']['label'] ?? '') === '-42.9000, 147.3000'
            && array_key_exists('location', $clearedLocation) && $clearedLocation['location'] === null,
        json_encode([$savedTown['location'] ?? null, $notFoundTown, $badPin, $pinLocation['location'] ?? null, $clearedLocation['location'] ?? null]),
    );
    $check(
        'town search returns several matches and saves a picked match',
        count($richmondMatches) === 2
            && ($richmondMatches[1]['label'] ?? '') === 'Richmond, Victoria, AU'
            && abs((float) ($richmondMatches[1]['lat'] ?? 0) + 37.8183) < 0.001
            && ($pickedLocation['location']['label'] ?? '') === 'Richmond, Victoria, AU'
            && abs((float) ($pickedLocation['location']['lng'] ?? 0) - 145.0) < 0.001,
        json_encode(['matches' => $richmondMatches, 'picked' => $pickedLocation['location'] ?? null]),
    );
    $locationFarm = $store->createFarm(['name' => 'Weather location farm ' . $suffix]);
    $store->setFarm((int) $locationFarm['id']);
    $store->setWeatherApiKey('testkey123456');
    $noAreaMessage = '';
    try {
        $store->weatherForecast();
    } catch (FarmStoreError $error) {
        $noAreaMessage = $error->getMessage();
    }
    $store->setWeatherLocation('Hobart');
    $townForecast = $store->weatherForecast();
    $store->setFarm($firstFarmId);
    $check(
        'a farm without an area uses its saved weather town',
        str_contains($noAreaMessage, 'Set a weather location or draw an area first')
            && ($townForecast['current']['name'] ?? '') === 'Melbourne',
        json_encode([$noAreaMessage, $townForecast['current']['name'] ?? null]),
    );
    $grouped = FarmStore::normalizeOpenWeather([
        'city' => ['timezone' => 36000],
        'list' => [
            ['dt' => 1766400000, 'main' => ['temp' => 20], 'weather' => [['description' => 'rain', 'icon' => '10d']], 'rain' => ['3h' => 12], 'pop' => 0.8, 'wind' => ['speed' => 1.0, 'gust' => 2.0]],
            ['dt' => 1766400000 + 10800, 'main' => ['temp' => 21], 'weather' => [['description' => 'rain', 'icon' => '10d']], 'rain' => ['3h' => 26], 'pop' => 0.9, 'wind' => ['speed' => 1.0, 'gust' => 2.0]],
            ['dt' => 1766400000 + 86400, 'main' => ['temp' => 22], 'weather' => [['description' => 'rain', 'icon' => '10d']], 'rain' => ['3h' => 11], 'pop' => 0.8, 'wind' => ['speed' => 1.0, 'gust' => 2.0]],
        ],
    ], -37.65, 144.75);
    $groupedAlerts = $grouped['alerts'] ?? [];
    $check(
        'same-day rain alerts are grouped by local day and keep the forecast timezone',
        ($grouped['timezone_offset'] ?? null) === 36000 && count($groupedAlerts) === 2
            && ($groupedAlerts[0]['level'] ?? '') === 'high' && ($groupedAlerts[0]['periods'] ?? 0) === 2
            && ($groupedAlerts[0]['title'] ?? '') === 'Heavy rain likely'
            && str_contains((string) ($groupedAlerts[0]['detail'] ?? ''), 'Up to 26 mm over 2 periods, 90% chance.')
            && ($groupedAlerts[0]['until'] ?? '') > ($groupedAlerts[0]['at'] ?? '')
            && ($groupedAlerts[1]['periods'] ?? 0) === 1,
        json_encode($groupedAlerts),
    );
    $extremeAdvice = FarmStore::normalizeOpenWeather([
        'city' => ['timezone' => 0],
        'list' => [
            ['dt' => 1766400000, 'main' => ['temp' => -1], 'weather' => [['description' => 'clear', 'icon' => '01n']], 'wind' => ['speed' => 10.0, 'gust' => 15.0], 'rain' => ['3h' => 5], 'pop' => 0.8],
            ['dt' => 1766400000 + 10800, 'main' => ['temp' => 36], 'weather' => [['description' => 'clear', 'icon' => '01d']], 'wind' => ['speed' => 10.0, 'gust' => 15.0], 'rain' => ['3h' => 5], 'pop' => 0.8],
        ],
    ], -37.65, 144.75);
    $extremeTitles = array_column($extremeAdvice['alerts'] ?? [], 'title');
    $extremeLevels = array_column($extremeAdvice['alerts'] ?? [], 'level', 'title');
    $sprayAdvice = FarmStore::normalizeOpenWeather([
        'city' => ['timezone' => 0],
        'list' => [
            ['dt' => 1766400000, 'main' => ['temp' => 18], 'weather' => [['description' => 'clear', 'icon' => '01d']], 'wind' => ['speed' => 5.0, 'gust' => 9.0], 'pop' => 0.0],
            ['dt' => 1766400000 + 10800, 'main' => ['temp' => 19], 'weather' => [['description' => 'clear', 'icon' => '01d']], 'wind' => ['speed' => 5.0, 'gust' => 9.0], 'pop' => 0.0],
        ],
    ], -37.65, 144.75);
    $sprayTitles = array_column($sprayAdvice['alerts'] ?? [], 'title');
    $check(
        'forecast data adds frost, heat and poor spray window advice',
        in_array('Frost risk', $extremeTitles, true) && in_array('Heat stress', $extremeTitles, true)
            && ($extremeLevels['Frost risk'] ?? '') === 'high' && ($extremeLevels['Heat stress'] ?? '') === 'high'
            && in_array('Poor spray window', $sprayTitles, true)
            && !in_array('Poor spray window', $extremeTitles, true),
        json_encode(['extreme' => $extremeTitles, 'levels' => $extremeLevels, 'spray' => $sprayTitles]),
    );
    $sprayRows = static function (array $specs): array {
        $rows = [];
        foreach ($specs as [$offset, $kind]) {
            $rows[] = [
                'dt' => 1766400000 + $offset, 'main' => ['temp' => 18],
                'weather' => [['description' => 'clear', 'icon' => '01d']],
                'wind' => $kind === 'calm'
                    ? ['speed' => 3.0, 'gust' => 5.0]
                    : ($kind === 'rain' ? ['speed' => 1.0, 'gust' => 2.0] : ['speed' => 5.0, 'gust' => 9.0]),
                'rain' => ['3h' => $kind === 'rain' ? 12.0 : 0],
                'pop' => $kind === 'rain' ? 0.8 : 0.0,
            ];
        }
        return $rows;
    };
    $oneCalm = FarmStore::normalizeOpenWeather([
        'city' => ['timezone' => 0],
        'list' => $sprayRows([[0, 'calm'], [10800, 'bad'], [21600, 'bad'], [32400, 'bad']]),
    ], -37.65, 144.75);
    $twoCalm = FarmStore::normalizeOpenWeather([
        'city' => ['timezone' => 0],
        'list' => $sprayRows([[0, 'calm'], [10800, 'calm'], [21600, 'bad'], [32400, 'bad']]),
    ], -37.65, 144.75);
    $farRain = FarmStore::normalizeOpenWeather([
        'city' => ['timezone' => 0],
        'list' => $sprayRows([
            [0, 'bad'], [10800, 'bad'], [21600, 'bad'], [32400, 'bad'], [43200, 'calm'],
            [172800, 'rain'], [180000, 'rain'],
        ]),
    ], -37.65, 144.75);
    $oneCalmTitles = array_column($oneCalm['alerts'] ?? [], 'title');
    $twoCalmTitles = array_column($twoCalm['alerts'] ?? [], 'title');
    $farRainTitles = array_column($farRain['alerts'] ?? [], 'title');
    $check(
        'spray advice needs two calm slots and ignores rain alerts after the next 24 hours',
        in_array('Poor spray window', $oneCalmTitles, true)
            && !in_array('Poor spray window', $twoCalmTitles, true)
            && in_array('Poor spray window', $farRainTitles, true)
            && in_array('Rain likely', $farRainTitles, true),
        json_encode(['oneCalm' => $oneCalmTitles, 'twoCalm' => $twoCalmTitles, 'farRain' => $farRainTitles]),
    );
    $alertStart = strtotime('2025-12-22 00:00:00 UTC');
    $manyOfficial = [];
    foreach ([5000, 1000, 4000, 2000, 3000] as $offset) {
        $manyOfficial[] = [
            'event' => 'Warning ' . $offset, 'description' => 'Official warning.',
            'start' => $alertStart + $offset, 'end' => $alertStart + $offset + 7200,
        ];
    }
    $manyHourly = [];
    for ($hour = 0; $hour < 72; $hour += 1) {
        $manyHourly[] = [
            'dt' => $alertStart + $hour * 3600, 'temp' => 20,
            'weather' => [['description' => 'rain', 'icon' => '10d']],
            'wind' => ['speed' => 12.0, 'gust' => 18.0],
            'rain' => ['1h' => 3.5], 'pop' => 0.8,
        ];
    }
    $manyAlerts = FarmStore::normalizeOpenWeatherOneCall([
        'timezone' => 'UTC', 'timezone_offset' => 0, 'daily' => [],
        'hourly' => $manyHourly, 'alerts' => $manyOfficial,
    ], -37.65, 144.75);
    $manyVisible = $manyAlerts['alerts'] ?? [];
    $firstFourOfficial = count(array_filter(array_slice($manyVisible, 0, 4), static fn (array $row): bool => !empty($row['official']))) === 4;
    $officialSorted = true;
    $officialTimes = array_map(static fn (array $row): int => (int) strtotime((string) ($row['at'] ?? '')), array_slice($manyVisible, 0, 4));
    $restTimes = array_map(static fn (array $row): int => (int) strtotime((string) ($row['at'] ?? '')), array_slice($manyVisible, 4));
    foreach ([$officialTimes, $restTimes] as $times) {
        $sorted = $times;
        sort($sorted);
        if ($times !== $sorted) {
            $officialSorted = false;
        }
    }
    $check(
        'official alerts come first in time order and the total keeps hidden rows',
        ($manyAlerts['alert_total'] ?? 0) > 8 && count($manyVisible) === 8
            && $firstFourOfficial && $officialSorted,
        json_encode(['total' => $manyAlerts['alert_total'] ?? null, 'visible' => array_map(static fn (array $row): string => (string) ($row['title'] ?? ''), $manyVisible)]),
    );
    $store->setFarm($firstFarmId);
    $store->weatherForecast(-37.65, 144.75);
    $changedForecast = $forecast;
    $changedForecast['list'][0]['main']['temp'] = 31.5;
    $changedForecast['list'][0]['weather'][0]['description'] = 'clear sky';
    $changedForecast['list'][0]['rain']['3h'] = 0;
    $changedForecast['list'][0]['wind']['speed'] = 1.0;
    file_put_contents($weatherRoot . '/data/2.5/forecast', json_encode($changedForecast));
    $cachedForecast = $store->weatherForecast(-37.65, 144.75);
    $check(
        'the weather forecast cache is reused before it expires',
        ($cachedForecast['cached'] ?? false) === true && ($cachedForecast['stale'] ?? true) === false
            && (float) ($cachedForecast['items'][0]['temp_c'] ?? 0) === 19.4,
        json_encode(['cached' => $cachedForecast['cached'] ?? null, 'temp' => $cachedForecast['items'][0]['temp_c'] ?? null]),
    );
    $sharedFarm = $store->createFarm(['name' => 'Weather shared cache farm ' . $suffix]);
    $store->setFarm((int) $sharedFarm['id']);
    $sharedForecast = $store->weatherForecast(-37.65, 144.75);
    $store->setFarm($firstFarmId);
    $check(
        'a saved forecast is shared by position across farms',
        ($sharedForecast['cached'] ?? false) === true && (float) ($sharedForecast['items'][0]['temp_c'] ?? 0) === 19.4,
        json_encode(['cached' => $sharedForecast['cached'] ?? null, 'temp' => $sharedForecast['items'][0]['temp_c'] ?? null]),
    );
    $forcedForecast = $store->weatherForecast(-37.65, 144.75, true);
    $check(
        'a forced refresh skips the saved forecast and fetches new data',
        ($forcedForecast['cached'] ?? true) === false && ($forcedForecast['stale'] ?? true) === false
            && (float) ($forcedForecast['items'][0]['temp_c'] ?? 0) === 31.5,
        json_encode(['cached' => $forcedForecast['cached'] ?? null, 'temp' => $forcedForecast['items'][0]['temp_c'] ?? null]),
    );
    $rateFarm = $store->createFarm(['name' => 'Weather rate farm ' . $suffix]);
    $store->setFarm((int) $rateFarm['id']);
    $store->setWeatherApiKey('testkey123456');
    $store->setWeatherLocation('-42.9, 147.3');
    $rateConfig = $testConfig;
    $rateConfig['weather'] = array_replace($testConfig['weather'], ['request_limit' => 2]);
    $pdo->exec("DELETE FROM `{$prefix}meta` WHERE LEFT(name, 13) = 'weather_rate:'");
    $rateStore = new FarmStore($pdo, $prefix, $rateConfig);
    $rateStore->setFarm((int) $rateFarm['id']);
    $tryWeatherCall = static function (callable $call): array {
        try {
            $call();
            return [200, '', '', 0];
        } catch (FarmStoreError $error) {
            return [
                $error->status,
                $error->getMessage(),
                $error->reason,
                (int) ($error->details['retry_after'] ?? 0),
            ];
        }
    };
    $refreshStatuses = [];
    for ($try = 0; $try < 3; $try += 1) {
        $refreshStatuses[] = $tryWeatherCall(static fn () => $rateStore->weatherForecast(-37.65, 144.75, true))[0];
    }
    $searchStatuses = [];
    for ($try = 0; $try < 3; $try += 1) {
        $searchStatuses[] = $tryWeatherCall(static fn () => $rateStore->searchWeatherLocations('Hobart'))[0];
    }
    $keyStatuses = [];
    $lastLimit = [0, '', '', 0];
    for ($try = 0; $try < 3; $try += 1) {
        $lastLimit = $tryWeatherCall(static fn () => $rateStore->testWeatherKey('testkey123456'));
        $keyStatuses[] = $lastLimit[0];
    }
    $rateStore->setFarm($firstFarmId);
    $sharedRateStatus = $tryWeatherCall(static fn () => $rateStore->weatherForecast(-37.65, 144.75, true))[0];
    $rateStore->setFarm((int) $rateFarm['id']);
    $check(
        'weather refresh, town search and key tests share a clear site rate limit',
        $refreshStatuses === [200, 200, 429] && $searchStatuses === [200, 200, 429]
            && $keyStatuses === [200, 200, 429] && $sharedRateStatus === 429
            && $lastLimit[1] !== '' && str_contains($lastLimit[1], 'Too many weather requests')
            && str_contains($lastLimit[1], 'Try again in') && $lastLimit[2] === 'weather_rate_limited'
            && $lastLimit[3] > 0,
        json_encode(['refresh' => $refreshStatuses, 'search' => $searchStatuses, 'key' => $keyStatuses, 'shared' => $sharedRateStatus, 'last' => $lastLimit]),
    );
    $store->setFarm($firstFarmId);
    $expiredConfig = $testConfig;
    $expiredConfig['weather'] = array_replace($testConfig['weather'], ['cache_seconds' => 0, 'stale_seconds' => 0]);
    $expiredStore = new FarmStore($pdo, $prefix, $expiredConfig);
    $expiredStore->setFarm($firstFarmId);
    $refreshedForecast = $expiredStore->weatherForecast(-37.65, 144.75);
    $check(
        'an expired weather cache fetches a new forecast',
        ($refreshedForecast['cached'] ?? true) === false && ($refreshedForecast['stale'] ?? true) === false
            && (float) ($refreshedForecast['items'][0]['temp_c'] ?? 0) === 31.5,
        json_encode($refreshedForecast['items'][0] ?? []),
    );
    $cacheStmt = $pdo->prepare("SELECT COUNT(*) FROM `{$prefix}meta` WHERE name LIKE ?");
    $cacheStmt->execute(['weather_cache:%']);
    $cacheBeforeNewLocation = (int) $cacheStmt->fetchColumn();
    $expiredStore->weatherForecast(-42.9, 147.3);
    $cacheStmt->execute(['weather_cache:%']);
    $cacheAfterNewLocation = (int) $cacheStmt->fetchColumn();
    $store->setWeatherLocation('-42.9, 147.3');
    $store->setWeatherLocation('');
    $cacheStmt->execute(['weather_cache:%']);
    $cacheAfterLocationChange = (int) $cacheStmt->fetchColumn();
    $check(
        'a new forecast or a farm location change keeps shared saved forecasts',
        $cacheAfterNewLocation === $cacheBeforeNewLocation + 1
            && $cacheAfterLocationChange === $cacheAfterNewLocation,
        json_encode(['before' => $cacheBeforeNewLocation, 'new' => $cacheAfterNewLocation, 'after_location' => $cacheAfterLocationChange]),
    );
    $deadWeatherPort = $freePort();
    $staleConfig = $testConfig;
    $staleConfig['weather'] = array_replace($testConfig['weather'], [
        'base_url' => 'http://127.0.0.1:' . $deadWeatherPort,
        'cache_seconds' => 0, 'stale_seconds' => 86400,
    ]);
    $staleStore = new FarmStore($pdo, $prefix, $staleConfig);
    $staleStore->setFarm($firstFarmId);
    $staleForecast = $staleStore->weatherForecast(-37.65, 144.75);
    $check(
        'a provider failure falls back to the last saved forecast with a clear warning',
        ($staleForecast['cached'] ?? false) === true && ($staleForecast['stale'] ?? false) === true
            && (float) ($staleForecast['items'][0]['temp_c'] ?? 0) === 31.5
            && str_contains((string) ($staleForecast['warning'] ?? ''), 'Showing the last saved forecast'),
        json_encode(['stale' => $staleForecast['stale'] ?? null, 'warning' => $staleForecast['warning'] ?? null]),
    );
    $noCacheConfig = $staleConfig;
    $noCacheConfig['weather'] = array_replace($staleConfig['weather'], ['stale_seconds' => 0]);
    $noCacheStore = new FarmStore($pdo, $prefix, $noCacheConfig);
    $noCacheStore->setFarm($firstFarmId);
    $noCacheError = '';
    try {
        $noCacheStore->weatherForecast(-10.0, 20.0);
    } catch (FarmStoreError $error) {
        $noCacheError = $error->getMessage();
    }
    $check(
        'a weather provider failure without a saved forecast gives a clear message',
        str_contains($noCacheError, 'Could not reach OpenWeatherMap'),
        $noCacheError,
    );
    file_put_contents($weatherRoot . '/data/2.5/forecast', json_encode($forecast));
    $expiredStore->weatherForecast(-37.65, 144.75);
    $cacheStmt->execute(['weather_cache:%']);
    $cacheBeforeKeyChange = (int) $cacheStmt->fetchColumn();
    $store->setWeatherApiKey('newkey123456');
    $cacheStmt->execute(['weather_cache:%']);
    $cacheAfterKeyChange = (int) $cacheStmt->fetchColumn();
    $check(
        'saving a new weather key clears old saved forecasts',
        $cacheBeforeKeyChange > 0 && $cacheAfterKeyChange === 0,
        json_encode(['before' => $cacheBeforeKeyChange, 'after' => $cacheAfterKeyChange]),
    );
    $store->setWeatherApiKey('');
    $configKeyStore = new FarmStore($pdo, $prefix, array_replace($testConfig, [
        'weather' => ['openweather_api_key' => 'configkey123456', 'base_url' => $weatherBase],
    ]));
    $configSettings = $configKeyStore->weatherSettings();
    $check(
        'a weather key in config.php works as a fallback',
        $configSettings['configured'] === true && $configSettings['source'] === 'config',
        json_encode($configSettings),
    );
    $oneCallStore = new FarmStore($pdo, $prefix, array_replace($testConfig, [
        'weather' => [
            'openweather_api_key' => 'testkey123456', 'base_url' => $weatherBase,
            'provider' => 'onecall', 'cache_seconds' => 0, 'stale_seconds' => 0,
        ],
    ]));
    $oneCallStore->setFarm($firstFarmId);
    $oneCallForecast = $oneCallStore->weatherForecast(-37.0, 145.0);
    $oneCallAlerts = $oneCallForecast['alerts'] ?? [];
    $oneCallKey = $oneCallStore->testWeatherKey('testkey123456');
    $check(
        'the One Call option returns 8 days, timezone data and official alerts',
        count($oneCallForecast['days'] ?? []) === 8 && count($oneCallForecast['items'] ?? []) === 16
            && ($oneCallForecast['timezone'] ?? '') === 'Australia/Melbourne'
            && ($oneCallForecast['timezone_offset'] ?? null) === 36000
            && ($oneCallForecast['current']['temp_c'] ?? null) == 16.2
            && ($oneCallStore->weatherSettings()['mode'] ?? '') === 'onecall'
            && ($oneCallAlerts[0]['official'] ?? false) === true
            && ($oneCallAlerts[0]['title'] ?? '') === 'Severe thunderstorm warning'
            && ($oneCallAlerts[0]['detail'] ?? '') === 'Storms likely in the afternoon.'
            && ($oneCallKey['ok'] ?? false) === true,
        json_encode(['days' => count($oneCallForecast['days'] ?? []), 'items' => count($oneCallForecast['items'] ?? []), 'current' => $oneCallForecast['current'] ?? null, 'alerts' => $oneCallAlerts, 'key' => $oneCallKey]),
    );
    $placeFarmA = $store->createFarm(['name' => 'Weather place A ' . $suffix]);
    $placeFarmB = $store->createFarm(['name' => 'Weather place B ' . $suffix]);
    $placeStore = new FarmStore($pdo, $prefix, array_replace($testConfig, [
        'weather' => [
            'openweather_api_key' => 'testkey123456', 'base_url' => $weatherBase,
            'provider' => 'onecall', 'cache_seconds' => 600, 'stale_seconds' => 0,
        ],
    ]));
    $placeStore->setFarm((int) $placeFarmA['id']);
    $placeStore->setWeatherProvider('onecall');
    $placeStore->setWeatherLocation('First farm label', -38.1, 146.1);
    $placeForecastA = $placeStore->weatherForecast();
    $placeStore->setFarm((int) $placeFarmB['id']);
    $placeStore->setWeatherLocation('Second farm label', -38.1, 146.1);
    $placeForecastB = $placeStore->weatherForecast();
    $check(
        'a shared One Call forecast uses the place label of the current farm',
        ($placeForecastA['current']['name'] ?? '') === 'First farm label'
            && ($placeForecastB['cached'] ?? false) === true
            && ($placeForecastB['current']['name'] ?? '') === 'Second farm label',
        json_encode(['a' => $placeForecastA['current']['name'] ?? null, 'b' => $placeForecastB['current']['name'] ?? null, 'cached' => $placeForecastB['cached'] ?? null]),
    );
    $splitHours = [];
    foreach ([0.5, 0.5, 0.5, 1.0, 1.0, 1.0] as $index => $rain) {
        $splitHours[] = [
            'dt' => $now + $index * 3600, 'temp' => 20,
            'weather' => [['description' => 'rain', 'icon' => '10d']],
            'wind' => ['speed' => 1.0, 'gust' => 2.0], 'rain' => ['1h' => $rain], 'pop' => 0.1,
        ];
    }
    $split = FarmStore::normalizeOpenWeatherOneCall([
        'timezone' => 'UTC', 'timezone_offset' => 0, 'daily' => [],
        'hourly' => $splitHours, 'alerts' => [],
    ], -37.0, 145.0);
    $check(
        'One Call 3-hour rain adds each hour in the window',
        ($split['items'][0]['rain_mm'] ?? null) == 1.5 && ($split['items'][1]['rain_mm'] ?? null) == 3.0,
        json_encode(array_column($split['items'] ?? [], 'rain_mm')),
    );
    $providerFarm = $store->createFarm(['name' => 'Weather provider farm ' . $suffix]);
    $providerFarmId = (int) $providerFarm['id'];
    $store->setFarm($providerFarmId);
    $store->setWeatherApiKey('testkey123456');
    $store->setWeatherLocation('-37.0000, 145.0000');
    $badProviderMessage = '';
    try {
        $store->setWeatherProvider('hourly');
    } catch (FarmStoreError $error) {
        $badProviderMessage = $error->getMessage();
    }
    $savedOneCall = $store->setWeatherProvider('onecall');
    $savedOneCallForecast = $store->weatherForecast(-37.0, 145.0);
    $oneCallStore->setFarm($providerFarmId);
    $savedForecastMode = $oneCallStore->setWeatherProvider('forecast');
    $savedForecastResult = $oneCallStore->weatherForecast(-37.0, 145.0);
    $oneCallStore->setWeatherProvider('onecall');
    $oneCallKeyError = '';
    try {
        $oneCallStore->testWeatherKey('fiveonly123456');
    } catch (FarmStoreError $error) {
        $oneCallKeyError = $error->getMessage();
    }
    $fiveOnlyWarning = (string) ($oneCallStore->setWeatherApiKey('fiveonly123456')['warning'] ?? '');
    $fiveOnlyForecastError = '';
    try {
        $oneCallStore->weatherForecast(-37.0, 145.0);
    } catch (FarmStoreError $error) {
        $fiveOnlyForecastError = $error->getMessage();
    }
    $oneCallWarning = (string) ($oneCallStore->setWeatherApiKey('testkey123456')['warning'] ?? '');
    $check(
        'a manager can save the forecast source and it overrides config',
        str_contains($badProviderMessage, 'Choose 5-day forecast or One Call 3.0')
            && ($savedOneCall['mode'] ?? '') === 'onecall'
            && count($savedOneCallForecast['days'] ?? []) === 8
            && ($savedForecastMode['mode'] ?? '') === 'forecast'
            && count($savedForecastResult['items'] ?? []) === 2
            && !str_contains(json_encode($savedOneCall), 'testkey123456'),
        json_encode(['bad' => $badProviderMessage, 'onecall' => $savedOneCall, 'forecast' => $savedForecastMode]),
    );
    $check(
        'a 5-day key on One Call 3.0 gives a clear message, save warning and forecast error',
        str_contains($oneCallKeyError, 'rejected the API key for One Call 3.0')
            && str_contains($oneCallKeyError, '5-day key cannot call One Call 3.0')
            && str_contains($fiveOnlyWarning, 'rejected the API key for One Call 3.0')
            && $oneCallWarning === ''
            && str_contains($fiveOnlyForecastError, 'rejected the API key for One Call 3.0'),
        json_encode(['key' => $oneCallKeyError, 'save' => $fiveOnlyWarning, 'good' => $oneCallWarning, 'forecast' => $fiveOnlyForecastError]),
    );

    /* High weather alerts and advice join the reminder digest. */
    $store->setFarm($firstFarmId);
    $store->setWeatherProvider('forecast');
    $store->setWeatherApiKey('testkey123456');
    $highForecast = $forecast;
    $highForecast['list'][0]['rain']['3h'] = 30.0;
    $highForecast['list'][1]['main']['temp'] = -1.0;
    file_put_contents($weatherRoot . '/data/2.5/forecast', json_encode($highForecast));
    @unlink($tempRoot . '/hook.log');
    $notifyConfig = $testConfig;
    $notifyConfig['notifications'] = ['webhook_url' => $weatherBase . '/hook', 'email_to' => ''];
    $notifyStore = new FarmStore($pdo, $prefix, $notifyConfig);
    $notifyStore->setFarm($firstFarmId);
    $notifyResult = $notifyStore->sendNotifications(true);
    $hookRaw = trim((string) @file_get_contents($tempRoot . '/hook.log'));
    $hookPayload = json_decode($hookRaw, true);
    $weatherDigestItems = array_values(array_filter(
        is_array($hookPayload['items'] ?? null) ? $hookPayload['items'] : [],
        static fn (array $item): bool => ($item['kind'] ?? '') === 'weather',
    ));
    $digestTitles = array_column($weatherDigestItems, 'title');
    $digestDetails = implode(' ', array_column($weatherDigestItems, 'detail'));
    $noKeyFarm = $store->createFarm(['name' => 'Weather digest farm ' . $suffix]);
    $notifyStore->setFarm((int) $noKeyFarm['id']);
    $noKeyWeatherItems = array_filter(
        $notifyStore->notificationDigest(),
        static fn (array $item): bool => ($item['kind'] ?? '') === 'weather',
    );
    $notifyStore->setFarm($firstFarmId);
    $check(
        'high weather alerts and advice join the reminder digest and the webhook',
        ($notifyResult['sent'] ?? false) === true
            && in_array('Weather advice: Heavy rain likely', $digestTitles, true)
            && in_array('Weather advice: Frost risk', $digestTitles, true)
            && str_contains($digestDetails, 'Forecast advice, not an official warning.')
            && !in_array('Weather advice: Wind watch', $digestTitles, true)
            && count($noKeyWeatherItems) === 0,
        json_encode(['titles' => $digestTitles, 'detail' => $digestDetails, 'noKey' => count($noKeyWeatherItems)]),
    );
    /* Alert options on user accounts send email and webhooks per farm. */
    $userNotifyConfig = $testConfig;
    $userNotifyConfig['mail'] = array_replace(
        is_array($testConfig['mail'] ?? null) ? $testConfig['mail'] : [],
        ['log_file' => $tempRoot . '/notify-mail.log']
    );
    $userNotifyConfig['notifications'] = ['webhook_url' => '', 'email_to' => ''];
    @unlink($tempRoot . '/notify-mail.log');
    $otherNotifyFarm = $store->createFarm(['name' => 'Other notify farm ' . $suffix]);
    $otherNotifyFarmId = (int) $otherNotifyFarm['id'];
    $notifyAccounts = new FarmAccounts($pdo, $prefix, $userNotifyConfig);
    $notifyUser = $notifyAccounts->createUser([
        'username' => 'notifyuser' . $suffix,
        'name' => 'Notify User',
        'email' => 'notify-user@example.test',
        'password' => 'NotifyPass123',
        'role' => 'viewer',
        'farms' => [$firstFarmId],
        'notify' => [(string) $firstFarmId => ['email']],
        'webhook_url' => '',
    ]);
    $notifyAccounts->createUser([
        'username' => 'othernotify' . $suffix,
        'name' => 'Other Farm User',
        'email' => 'other-farm@example.test',
        'password' => 'NotifyPass123',
        'role' => 'viewer',
        'farms' => '*',
        'notify' => [(string) $otherNotifyFarmId => ['email']],
        'webhook_url' => '',
    ]);
    $webhookRejected = false;
    try {
        $notifyAccounts->createUser([
            'username' => 'badwebhook' . $suffix,
            'name' => 'Bad Webhook',
            'email' => 'bad-webhook@example.test',
            'password' => 'NotifyPass123',
            'role' => 'viewer',
            'farms' => [$firstFarmId],
            'notify' => [(string) $firstFarmId => ['webhook']],
            'webhook_url' => '',
        ]);
    } catch (InvalidArgumentException $error) {
        $webhookRejected = str_contains($error->getMessage(), 'webhook URL');
    }
    $emailNotifyStore = new FarmStore($pdo, $prefix, $userNotifyConfig);
    $emailNotifyStore->setFarm($firstFarmId);
    $emailNotifyStatus = $emailNotifyStore->notificationStatus();
    $emailNotifyResult = $emailNotifyStore->sendNotifications(true);
    $emailLog = (string) @file_get_contents($tempRoot . '/notify-mail.log');
    $check(
        'a user email alert option sends the digest to that user email only',
        ($notifyUser['notify'][(string) $firstFarmId] ?? []) === ['email']
            && $webhookRejected
            && ($emailNotifyStatus['configured'] ?? false) === true
            && ($emailNotifyStatus['email'] ?? false) === true
            && ($emailNotifyStatus['webhook'] ?? true) === false
            && (int) ($emailNotifyStatus['email_recipients'] ?? 0) === 1
            && ($emailNotifyResult['sent'] ?? false) === true
            && ($emailNotifyResult['channels']['email']['status'] ?? '') === 'sent'
            && ($emailNotifyResult['channels']['webhook']['status'] ?? '') === 'skipped'
            && str_contains($emailLog, 'To: notify-user@example.test')
            && !str_contains($emailLog, 'other-farm@example.test'),
        json_encode(['status' => $emailNotifyStatus, 'sent' => $emailNotifyResult, 'log' => $emailLog]),
    );
    $notifyAccounts->createUser([
        'username' => 'inactivenotify' . $suffix,
        'name' => 'Inactive Notify',
        'email' => 'inactive-notify@example.test',
        'password' => 'NotifyPass123',
        'role' => 'viewer',
        'active' => false,
        'farms' => [$firstFarmId],
        'notify' => [(string) $firstFarmId => ['email']],
    ]);
    $noAccessNotifyUser = $notifyAccounts->createUser([
        'username' => 'noaccessnotify' . $suffix,
        'name' => 'No Access Notify',
        'email' => 'no-access-notify@example.test',
        'password' => 'NotifyPass123',
        'role' => 'viewer',
        'farms' => [$otherNotifyFarmId],
        'notify' => [(string) $firstFarmId => ['email']],
    ]);
    $excludeStatus = $emailNotifyStore->notificationStatus();
    $check(
        'inactive users and users without farm access are not alert recipients',
        (int) ($excludeStatus['email_recipients'] ?? 0) === 1
            && ($noAccessNotifyUser['notify'] ?? []) === [],
        json_encode(['status' => $excludeStatus, 'noAccessUser' => $noAccessNotifyUser]),
    );
    $duplicateNotifyConfig = $userNotifyConfig;
    $duplicateNotifyConfig['notifications']['email_to'] = 'notify-user@example.test';
    $duplicateNotifyStore = new FarmStore($pdo, $prefix, $duplicateNotifyConfig);
    $duplicateNotifyStore->setFarm($firstFarmId);
    $duplicateStatus = $duplicateNotifyStore->notificationStatus();
    $check(
        'the alert status counts a repeated email recipient once',
        (int) ($duplicateStatus['email_recipients'] ?? 0) === 1,
        json_encode($duplicateStatus),
    );
    @unlink($tempRoot . '/hook.log');
    $notifyAccounts->createUser([
        'username' => 'hookuser' . $suffix,
        'name' => 'Hook User',
        'email' => 'hook-user@example.test',
        'password' => 'NotifyPass123',
        'role' => 'viewer',
        'farms' => [$firstFarmId],
        'notify' => [(string) $firstFarmId => ['webhook']],
        'webhook_url' => $weatherBase . '/hook',
    ]);
    $previousAllowPrivate = getenv('FARM_WEBHOOK_ALLOW_PRIVATE');
    putenv('FARM_WEBHOOK_ALLOW_PRIVATE=1');
    $webhookNotifyResult = $emailNotifyStore->sendNotifications(true);
    if ($previousAllowPrivate === false) {
        putenv('FARM_WEBHOOK_ALLOW_PRIVATE');
    } else {
        putenv('FARM_WEBHOOK_ALLOW_PRIVATE=' . $previousAllowPrivate);
    }
    $hookUserPayload = json_decode(trim((string) @file_get_contents($tempRoot . '/hook.log')), true);
    $check(
        'a user webhook alert option posts the digest to that user webhook URL',
        ($webhookNotifyResult['sent'] ?? false) === true
            && ($webhookNotifyResult['channels']['webhook']['status'] ?? '') === 'sent'
            && is_array($hookUserPayload)
            && (int) ($hookUserPayload['farm_id'] ?? 0) === $firstFarmId
            && ($hookUserPayload['recipient'] ?? '') === 'Hook User',
        json_encode(['sent' => $webhookNotifyResult, 'payload' => $hookUserPayload]),
    );
    $deadNotifyPort = $freePort();
    $cacheNotifyConfig = $testConfig;
    $cacheNotifyConfig['weather'] = array_replace($testConfig['weather'], [
        'base_url' => 'http://127.0.0.1:' . $deadNotifyPort,
        'cache_seconds' => 600, 'stale_seconds' => 0,
    ]);
    $cacheNotifyStore = new FarmStore($pdo, $prefix, $cacheNotifyConfig);
    $cacheNotifyStore->setFarm($firstFarmId);
    $plainDigestWeather = array_filter(
        $cacheNotifyStore->notificationDigest(),
        static fn (array $item): bool => ($item['kind'] ?? '') === 'weather',
    );
    $cachedDigestWeather = array_filter(
        $cacheNotifyStore->notificationDigest(null, 'cache'),
        static fn (array $item): bool => ($item['kind'] ?? '') === 'weather',
    );
    $notifyStatus = $cacheNotifyStore->notificationStatus();
    $statusWeatherItems = array_filter(
        is_array($notifyStatus['digest'] ?? null) ? $notifyStatus['digest'] : [],
        static fn (array $item): bool => ($item['kind'] ?? '') === 'weather',
    );
    $check(
        'the alerts status list uses only a fresh saved forecast and never calls the provider',
        count($plainDigestWeather) === 0
            && count($cachedDigestWeather) >= 1
            && count($statusWeatherItems) === count($cachedDigestWeather)
            && in_array('Weather advice: Heavy rain likely', array_column($cachedDigestWeather, 'title'), true),
        json_encode(['plain' => count($plainDigestWeather), 'cache' => count($cachedDigestWeather), 'status' => count($statusWeatherItems)]),
    );
    file_put_contents($weatherRoot . '/data/2.5/forecast', json_encode($forecast));

    /* HTTP API check on a temporary server and database. */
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
    $port = $freePort();
    $env = array_merge($_ENV, [
        'FARM_DSN' => $tempDsn,
        'FARM_DB_USER' => (string) $config['user'],
        'FARM_DB_PASSWORD' => (string) $config['password'],
        'FARM_TABLE_PREFIX' => $prefix,
        'FARM_UPLOAD_DIR' => $uploadDir,
        'FARM_BACKUP_DIR' => $tempRoot . '/backup',
        'FARM_OPENWEATHER_API_KEY' => '',
        'FARM_OPENWEATHER_BASE_URL' => $weatherBase,
        'FARM_AUTH_MODE' => 'login',
        'FARM_AUTH_USERS' => json_encode([
            'check-manager' => [
                'name' => 'Check Manager',
                'password_hash' => password_hash('check-pass-123', PASSWORD_DEFAULT),
                'role' => 'manager',
                'farms' => '*',
            ],
        ], JSON_UNESCAPED_SLASHES),
        'FARM_SESSION_NAME' => 'farm_newtools_check_' . $suffix,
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
    $apiIssues = $request('GET', $api . '?resource=records&farm=1&issues=1');
    $apiIssueRows = json_decode($apiIssues[1], true);
    $apiIssueNotes = is_array($apiIssueRows) ? array_column($apiIssueRows, 'note') : [];
    $check(
        'the API returns all open issues for the map',
        $ready && $apiIssues[0] === 200 && is_array($apiIssueRows)
            && in_array('Thistles by the gate ' . $suffix, $apiIssueNotes, true)
            && !in_array('Resolved thistles ' . $suffix, $apiIssueNotes, true),
        "status {$apiIssues[0]}, body " . substr($apiIssues[1], 0, 200),
    );
    $apiWithholding = $request('GET', $api . '?resource=records&farm=1&withholding=1');
    $apiWithholdingRows = json_decode($apiWithholding[1], true);
    $apiWithholdingProducts = is_array($apiWithholdingRows)
        ? array_column($apiWithholdingRows, 'product') : [];
    $apiWithholdingDatesOk = is_array($apiWithholdingRows) && count($apiWithholdingRows) > 0;
    foreach ($apiWithholdingRows ?: [] as $row) {
        if (($row['reentry_until'] ?? '') < $withholdDay(0)
            && ($row['harvest_withhold_until'] ?? '') < $withholdDay(0)) {
            $apiWithholdingDatesOk = false;
        }
    }
    $check(
        'the API returns active withholdings for the farm',
        $apiWithholding[0] === 200 && in_array('Active spray', $apiWithholdingProducts, true)
            && !in_array('Expired spray', $apiWithholdingProducts, true)
            && $apiWithholdingDatesOk,
        "status {$apiWithholding[0]}, products " . implode(',', $apiWithholdingProducts),
    );
    $apiIssueReport = $request('GET', $api . '?resource=issue-report&farm=1&type=Pest&severity=high&status=open');
    $apiIssueReportData = json_decode($apiIssueReport[1], true);
    $apiIssueReportBad = $request('GET', $api . '?resource=issue-report&farm=1&severity=extreme');
    $check(
        'the API issue report filters issues and rejects a bad filter',
        $apiIssueReport[0] === 200 && ($apiIssueReportData['totals']['total'] ?? 0) === 1
            && ($apiIssueReportData['items'][0]['note'] ?? '') === 'Thistles by the gate ' . $suffix
            && $apiIssueReportBad[0] === 400,
        "status {$apiIssueReport[0]}, report " . substr($apiIssueReport[1], 0, 160) . ", bad {$apiIssueReportBad[0]}",
    );
    $apiKml = $request('GET', $api . '?resource=geojson&farm=1&format=kml');
    $check(
        'the API exports KML when asked',
        $apiKml[0] === 200 && str_contains($apiKml[1], '<kml xmlns="http://www.opengis.net/kml/2.2">')
            && str_contains($apiKml[1], 'Scouting issue: Pest - ' . $east['name']),
        "status {$apiKml[0]}, body " . substr($apiKml[1], 0, 160),
    );
    $apiSettings = $request('GET', $api . '?resource=weather-settings&farm=1');
    $beforeData = json_decode($apiSettings[1], true);
    $check(
        'the API weather settings start with no key',
        $ready && $apiSettings[0] === 200 && ($beforeData['configured'] ?? true) === false,
        "status {$apiSettings[0]}, body {$apiSettings[1]}",
    );
    $savedApi = $request('POST', $api . '?resource=weather-settings&farm=1', ['api_key' => 'routekey123456']);
    $savedData = json_decode($savedApi[1], true);
    $check(
        'the API saves a weather key and never returns it',
        $savedApi[0] === 200 && ($savedData['configured'] ?? false) === true
            && ($savedData['mode'] ?? '') === 'forecast'
            && !str_contains($savedApi[1], 'routekey123456'),
        "status {$savedApi[0]}, body {$savedApi[1]}",
    );
    $providerApi = $request('POST', $api . '?resource=weather-settings&farm=1', ['provider' => 'onecall']);
    $providerApiData = json_decode($providerApi[1], true);
    $warnApi = $request('POST', $api . '?resource=weather-settings&farm=1', ['api_key' => 'fiveonly123456']);
    $warnData = json_decode($warnApi[1], true);
    $providerBackApi = $request('POST', $api . '?resource=weather-settings&farm=1', [
        'provider' => 'forecast', 'api_key' => 'routekey123456',
    ]);
    $providerBackData = json_decode($providerBackApi[1], true);
    $badProviderApi = $request('POST', $api . '?resource=weather-settings&farm=1', ['provider' => 'hourly']);
    $check(
        'the API saves the forecast source, warns about a 5-day key and rejects an unknown source',
        $providerApi[0] === 200 && ($providerApiData['mode'] ?? '') === 'onecall'
            && $warnApi[0] === 200 && str_contains((string) ($warnData['warning'] ?? ''), 'rejected the API key for One Call 3.0')
            && !str_contains($warnApi[1], 'fiveonly123456')
            && $providerBackApi[0] === 200 && ($providerBackData['mode'] ?? '') === 'forecast'
            && ($providerBackData['warning'] ?? '') === ''
            && $badProviderApi[0] === 400,
        "onecall {$providerApi[0]} {$providerApi[1]}, warn {$warnApi[0]} {$warnApi[1]}, back {$providerBackApi[0]} {$providerBackApi[1]}, bad {$badProviderApi[0]}",
    );
    $testApi = $request('POST', $api . '?resource=weather-test&farm=1', ['api_key' => 'routekey123456']);
    $testApiData = json_decode($testApi[1], true);
    $testBadApi = $request('POST', $api . '?resource=weather-test&farm=1', ['api_key' => 'badkey123456']);
    $check(
        'the API tests a weather key and reports a rejected key',
        $testApi[0] === 200 && ($testApiData['ok'] ?? false) === true
            && str_contains((string) ($testApiData['message'] ?? ''), 'accepted')
            && $testBadApi[0] === 502 && str_contains($testBadApi[1], 'rejected the API key'),
        "success {$testApi[0]} {$testApi[1]}, bad {$testBadApi[0]} {$testBadApi[1]}",
    );
    $searchApi = $request('POST', $api . '?resource=weather-location-search&farm=1', ['query' => 'Richmond']);
    $searchData = json_decode($searchApi[1], true);
    $searchBadApi = $request('POST', $api . '?resource=weather-location-search&farm=1', ['query' => 'Nowhere']);
    $pickedApi = $request('POST', $api . '?resource=weather-settings&farm=1', [
        'location' => 'Richmond, Victoria, AU', 'lat' => -37.8183, 'lng' => 145.0,
    ]);
    $pickedData = json_decode($pickedApi[1], true);
    $check(
        'the API finds town matches and saves a picked match',
        $searchApi[0] === 200 && count($searchData['matches'] ?? []) === 2
            && ($searchData['matches'][1]['label'] ?? '') === 'Richmond, Victoria, AU'
            && $searchBadApi[0] === 400
            && $pickedApi[0] === 200 && ($pickedData['location']['label'] ?? '') === 'Richmond, Victoria, AU'
            && abs((float) ($pickedData['location']['lat'] ?? 0) + 37.8183) < 0.001,
        "search {$searchApi[0]} {$searchApi[1]}, bad {$searchBadApi[0]}, save {$pickedApi[0]} {$pickedApi[1]}",
    );
    $locationApi = $request('POST', $api . '?resource=weather-settings&farm=1', ['location' => 'Hobart']);
    $locationData = json_decode($locationApi[1], true);
    $clearLocationApi = $request('POST', $api . '?resource=weather-settings&farm=1', ['location' => '']);
    $clearLocationData = json_decode($clearLocationApi[1], true);
    $check(
        'the API saves and clears a weather location',
        $locationApi[0] === 200 && str_contains((string) ($locationData['location']['label'] ?? ''), 'Hobart')
            && $clearLocationApi[0] === 200 && array_key_exists('location', $clearLocationData) && $clearLocationData['location'] === null,
        "save {$locationApi[0]} {$locationApi[1]}, clear {$clearLocationApi[0]} {$clearLocationApi[1]}",
    );
    $badCoordStatuses = [];
    foreach (['lat=abc&lng=144.75', 'lat=95&lng=144.75', 'lat=-37.65', 'lat=-37.65&lng=181'] as $query) {
        [$badStatus] = $request('GET', $api . '?resource=weather&farm=1&' . $query);
        $badCoordStatuses[] = $badStatus;
    }
    $check(
        'the API weather route rejects bad coordinates',
        $badCoordStatuses === [400, 400, 400, 400],
        json_encode($badCoordStatuses),
    );
    $shareCreate = $request('POST', $api . '?resource=share&farm=1', [
        'expires_days' => 30, 'label' => 'Weather share ' . $suffix,
    ]);
    $shareCreateData = json_decode($shareCreate[1], true);
    $shareToken = (string) ($shareCreateData['token'] ?? '');
    $sharedWeather = $request('GET', $api . '?resource=weather&farm=1&share=' . rawurlencode($shareToken));
    $sharedSearch = $request('POST', $api . '?resource=weather-location-search&farm=1&share=' . rawurlencode($shareToken), ['query' => 'Richmond']);
    $sharedIssueReport = $request('GET', $api . '?resource=issue-report&farm=1&share=' . rawurlencode($shareToken));
    $check(
        'share links cannot call the weather or issue report routes',
        $shareCreate[0] === 201 && $shareToken !== '' && $sharedWeather[0] === 403 && $sharedIssueReport[0] === 403
            && $sharedSearch[0] === 403,
        "create {$shareCreate[0]}, weather {$sharedWeather[0]}, search {$sharedSearch[0]}, issue report {$sharedIssueReport[0]}, body {$sharedIssueReport[1]}",
    );
    $chemical = $store->createChemical([
        'name' => 'Test spray ' . $suffix, 'active_ingredient' => 'Glyphosate', 'batch' => 'B1',
        'quantity' => 5, 'unit' => 'L', 'low_level' => 5, 'expiry_on' => '2020-01-01',
    ]);
    $updatedChemical = $store->updateChemical((int) $chemical['id'], [
        'quantity' => 8, 'low_level' => 2, 'expiry_on' => '2030-01-01', 'base_version' => $chemical['version'],
    ]);
    $lowChemical = $store->createChemical([
        'name' => 'Low drench ' . $suffix, 'quantity' => 1, 'unit' => 'L', 'low_level' => 2,
    ]);
    $digestItems = $store->notificationDigest();
    $chemicalDigest = array_filter($digestItems, static fn (array $item): bool => ($item['kind'] ?? '') === 'chemical');
    $store->deleteChemical((int) $lowChemical['id']);
    $check(
        'chemical stock saves, updates, warns and deletes',
        (float) ($chemical['quantity'] ?? 0) === 5.0 && (float) ($updatedChemical['quantity'] ?? 0) === 8.0
            && ($updatedChemical['expiry_on'] ?? '') === '2030-01-01' && count($chemicalDigest) >= 1
            && count($store->chemicals()) === 1,
        json_encode([$chemical, $updatedChemical, array_values($chemicalDigest)]),
    );
    $feed = $store->createFeedStock([
        'name' => 'Test pellets ' . $suffix, 'feed_type' => 'Pellets', 'batch' => 'F1',
        'quantity' => 2, 'unit' => 't', 'low_level' => 2, 'expiry_on' => '2020-01-01',
    ]);
    $updatedFeed = $store->updateFeedStock((int) $feed['id'], [
        'quantity' => 12, 'low_level' => 3, 'expiry_on' => '2030-01-01', 'base_version' => $feed['version'],
    ]);
    $lowFeed = $store->createFeedStock([
        'name' => 'Low hay ' . $suffix, 'feed_type' => 'Hay', 'quantity' => 1, 'unit' => 'bales', 'low_level' => 2,
    ]);
    $expiredFeed = $store->createFeedStock([
        'name' => 'Old pellets ' . $suffix, 'feed_type' => 'Pellets', 'quantity' => 3, 'unit' => 'kg', 'expiry_on' => '2020-01-01',
    ]);
    $feedDigestItems = $store->notificationDigest();
    $feedDigest = array_filter($feedDigestItems, static fn (array $item): bool => ($item['kind'] ?? '') === 'feed');
    $feedExpiredWording = false;
    foreach ($feedDigest as $item) {
        if (str_ends_with((string) ($item['title'] ?? ''), ' is past its best before date')
            && str_contains((string) ($item['detail'] ?? ''), 'best before 2020-01-01')) {
            $feedExpiredWording = true;
        }
    }
    $store->deleteFeedStock((int) $expiredFeed['id']);
    $backupFeedPayload = $store->backup();
    $store->deleteFeedStock((int) $lowFeed['id']);
    $check(
        'feed stock saves, updates, warns, backs up and deletes',
        (float) ($feed['quantity'] ?? 0) === 2.0 && (float) ($updatedFeed['quantity'] ?? 0) === 12.0
            && ($updatedFeed['unit'] ?? '') === 't' && ($updatedFeed['feed_type'] ?? '') === 'Pellets'
            && ($updatedFeed['expiry_on'] ?? '') === '2030-01-01' && count($feedDigest) >= 1
            && $feedExpiredWording
            && count(is_array($backupFeedPayload['feed_stock'] ?? null) ? $backupFeedPayload['feed_stock'] : []) === 2
            && count($store->feedStock()) === 1,
        json_encode([$feed, $updatedFeed, array_values($feedDigest), $backupFeedPayload['feed_stock'] ?? null]),
    );
    $tagAnimal = $store->createAnimal([
        'eid' => 'OLD' . $suffix, 'name' => 'Tag test ' . $suffix, 'species' => 'Cattle',
    ]);
    $retagged = $store->updateAnimal((int) $tagAnimal['id'], [
        'eid' => 'NEW' . $suffix, 'base_version' => $tagAnimal['version'],
    ]);
    $check(
        'an eID change keeps the old tag in tag history',
        count($retagged['tag_history'] ?? []) === 1 && ($retagged['tag_history'][0]['eid'] ?? '') === 'OLD' . $suffix,
        json_encode($retagged['tag_history'] ?? null),
    );
    $transportMove = $store->createAnimalMovement([
        'animal_id' => $tagAnimal['id'], 'kind' => 'sale', 'move_date' => '2026-12-20',
        'note' => 'Test sale', 'waybill' => 'NVD-123', 'truck' => 'ABC123', 'driver' => 'Sam',
    ]);
    $editedMove = $store->updateAnimalMovement((int) $transportMove['id'], [
        'waybill' => 'NVD-456', 'truck' => 'XYZ789', 'driver' => 'Alex', 'confirm_withdrawal' => true,
    ]);
    $check(
        'movements save and update waybill, truck and driver',
        ($transportMove['waybill'] ?? '') === 'NVD-123' && ($transportMove['truck'] ?? '') === 'ABC123'
            && ($transportMove['driver'] ?? '') === 'Sam' && ($editedMove['waybill'] ?? '') === 'NVD-456'
            && ($editedMove['truck'] ?? '') === 'XYZ789' && ($editedMove['driver'] ?? '') === 'Alex',
        json_encode([$transportMove, $editedMove]),
    );
    $apiWeather = $request('GET', $api . '?resource=weather&farm=1');
    $weatherData = json_decode($apiWeather[1], true);
    $apiAlertTypes = array_map(static fn (array $alert): string => (string) ($alert['type'] ?? ''), $weatherData['alerts'] ?? []);
    $check(
        'the API weather route returns the rain and wind alerts',
        $apiWeather[0] === 200 && in_array('rain', $apiAlertTypes, true) && in_array('wind', $apiAlertTypes, true)
            && count($weatherData['items'] ?? []) === 2
            && array_key_exists('alert_total', $weatherData),
        "status {$apiWeather[0]}, body {$apiWeather[1]}",
    );
    $apiFresh = $request('GET', $api . '?resource=weather&farm=1&refresh=1');
    $apiFreshData = json_decode($apiFresh[1], true);
    $check(
        'the API refresh flag skips the saved forecast',
        $apiFresh[0] === 200 && ($apiFreshData['cached'] ?? true) === false
            && ($apiFreshData['stale'] ?? true) === false,
        "status {$apiFresh[0]}, body " . substr($apiFresh[1], 0, 180),
    );
    $clearedApi = $request('DELETE', $api . '?resource=weather-settings&farm=1');
    $clearedData = json_decode($clearedApi[1], true);
    $check(
        'the API clears a saved weather key',
        $clearedApi[0] === 200 && ($clearedData['configured'] ?? true) === false,
        "status {$clearedApi[0]}, body {$clearedApi[1]}",
    );
} catch (Throwable $error) {
    $check('the new tools check runs to the end', false, $error->getMessage());
} finally {
    foreach ([$proc, $weatherProc] as $running) {
        if (is_resource($running)) {
            proc_terminate($running);
            proc_close($running);
        }
    }
    $removeDir($tempRoot);
    if ($pdo !== null) {
        $pdo = null;
        try {
            $server = new PDO($serverDsn, $config['user'], $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
        } catch (Throwable) {
            /* the database may not exist */
        }
    }
}

foreach ($checks as $line) {
    echo $line . "\n";
}
$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL ')));
echo 'NEW TOOLS CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
