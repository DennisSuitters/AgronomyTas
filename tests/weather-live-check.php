<?php
declare(strict_types=1);

/*
 * Opt-in live OpenWeatherMap check. Not part of bin/check-all.sh.
 * Run with a real key in the environment:
 *   FARM_OPENWEATHER_API_KEY=yourkey php tests/weather-live-check.php
 * Optional: FARM_WEATHER_PROVIDER=onecall, FARM_OPENWEATHER_BASE_URL=...
 * It tests the 5-day endpoint and the One Call 3.0 endpoint, reports the key
 * type, uses a temporary database, never the farm database, and prints the key
 * nowhere. It needs internet access and uses a few live API calls.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

$key = trim((string) getenv('FARM_OPENWEATHER_API_KEY'));
if ($key === '') {
    echo "SKIP weather live check: set FARM_OPENWEATHER_API_KEY to run it.\n";
    exit(0);
}

require_once dirname(__DIR__) . '/lib/FarmStore.php';

$root = dirname(__DIR__);
$config = require $root . '/core/config.php';
$dsn = (string) ($config['dsn'] ?? '');
$prefix = (string) ($config['prefix'] ?? 'farm_');
preg_match('/dbname=([^;]+)/', $dsn, $match);
$farmDb = $match[1] ?? '';
$serverDsn = trim((string) preg_replace('/dbname=[^;]*;?/', '', $dsn), ';');
$suffix = bin2hex(random_bytes(4));
$tempDb = 'pasture_weather_live_' . $suffix;
$tempRoot = sys_get_temp_dir() . '/farm-weather-live-' . $suffix;
$pdo = null;

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' :: ' . $detail);
};

try {
    if ($tempDb === $farmDb || $farmDb === '') {
        throw new RuntimeException('The live check must use a temporary database.');
    }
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
    if (!mkdir($tempRoot . '/backup', 0777, true) && !is_dir($tempRoot . '/backup')) {
        throw new RuntimeException('Could not make the temporary folder.');
    }
    $weatherBase = [
        'openweather_api_key' => $key,
        'cache_seconds' => 0, 'stale_seconds' => 0,
    ];
    $baseUrl = trim((string) getenv('FARM_OPENWEATHER_BASE_URL'));
    if ($baseUrl !== '') {
        $weatherBase['base_url'] = $baseUrl;
    }
    $makeStore = static function (string $provider) use ($pdo, $prefix, $config, $weatherBase): FarmStore {
        $testConfig = $config;
        $weather = array_replace(
            is_array($config['weather'] ?? null) ? $config['weather'] : [],
            $weatherBase,
            ['provider' => $provider],
        );
        $testConfig['weather'] = $weather;
        return new FarmStore($pdo, $prefix, $testConfig);
    };
    $forecastStore = $makeStore('forecast');
    $forecastStore->ensureSchema();
    $forecastStore->seedIfEmpty();
    $farmId = $forecastStore->farmId();
    $oneCallStore = $makeStore('onecall');
    $oneCallStore->setFarm($farmId);

    $currentOk = false;
    $currentMessage = '';
    try {
        $keyTest = $forecastStore->testWeatherKey();
        $currentOk = ($keyTest['ok'] ?? false) === true;
        $currentMessage = (string) ($keyTest['message'] ?? 'no response');
    } catch (Throwable $error) {
        $currentMessage = $error->getMessage();
    }
    $check('the live key is accepted for the current weather endpoint', $currentOk, $currentMessage);

    $matches = [];
    $searchMessage = '';
    try {
        $matches = $forecastStore->searchWeatherLocations('Hobart')['matches'] ?? [];
    } catch (Throwable $error) {
        $searchMessage = $error->getMessage();
    }
    $check('town search returns at least one match', count($matches) > 0, $searchMessage !== '' ? $searchMessage : 'no matches');

    $forecastOk = false;
    $forecastData = null;
    $forecastMessage = '';
    try {
        $forecastData = $forecastStore->weatherForecast(-42.8821, 147.3272);
        $forecastOk = true;
    } catch (Throwable $error) {
        $forecastMessage = $error->getMessage();
    }
    $check('the key works for the 5-day forecast endpoint', $forecastOk, $forecastMessage);

    $oneOk = false;
    $oneData = null;
    $oneMessage = '';
    try {
        $oneData = $oneCallStore->weatherForecast(-42.8821, 147.3272);
        $oneOk = true;
    } catch (Throwable $error) {
        $oneMessage = $error->getMessage();
    }
    $check('the key works for the One Call 3.0 endpoint', $oneOk, $oneMessage);

    if ($forecastOk && $oneOk) {
        $keyType = 'this key works for the 5-day forecast and One Call 3.0 endpoints.';
    } elseif ($forecastOk) {
        $keyType = '5-day key only. The One Call 3.0 endpoint rejected the key.';
    } elseif ($oneOk) {
        $keyType = 'One Call 3.0 key only. The 5-day forecast endpoint rejected the key.';
    } else {
        $keyType = 'neither endpoint accepted the key.';
    }
    echo 'KEY TYPE: ' . $keyType . "\n";

    $mode = getenv('FARM_WEATHER_PROVIDER') === 'onecall' ? 'onecall' : 'forecast';
    $chosenOk = $mode === 'onecall' ? $oneOk : $forecastOk;
    $chosenData = $mode === 'onecall' ? $oneData : $forecastData;
    $chosenMessage = $mode === 'onecall' ? $oneMessage : $forecastMessage;
    $current = is_array($chosenData['current'] ?? null) ? $chosenData['current'] : [];
    $items = is_array($chosenData['items'] ?? null) ? $chosenData['items'] : [];
    $days = is_array($chosenData['days'] ?? null) ? $chosenData['days'] : [];
    $alerts = is_array($chosenData['alerts'] ?? null) ? $chosenData['alerts'] : [];
    $check(
        "the live {$mode} result has current data and forecast rows",
        $chosenOk && isset($current['temp_c']) && (count($items) > 0 || count($days) > 0),
        $chosenOk ? json_encode(['current' => $current, 'items' => count($items), 'days' => count($days)]) : $chosenMessage,
    );
    $check(
        "the live {$mode} result returns alerts or advice in a valid shape",
        $chosenOk && array_reduce($alerts, static fn (bool $ok, array $alert): bool => $ok
            && isset($alert['title'], $alert['level']), true),
        $chosenOk ? json_encode(array_column($alerts, 'title')) : $chosenMessage,
    );
    echo 'WEATHER LIVE CHECK MODE: ' . $mode . ' with ' . count($items) . ' periods, ' . count($days) . ' days, '
        . count($alerts) . " alerts/advice\n";
} catch (Throwable $error) {
    $check('the weather live check runs to the end', false, $error->getMessage());
} finally {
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
    if (is_dir($tempRoot)) {
        @rmdir($tempRoot . '/backup');
        @rmdir($tempRoot);
    }
}

foreach ($checks as $line) {
    echo $line . "\n";
}
$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL ')));
echo 'WEATHER LIVE CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
