<?php
declare(strict_types=1);

/*
 * Pull readings from the saved external sensor source for due farms.
 * Run from cron every 15 minutes or more often: php bin/sync-sensors.php
 * Optional: php bin/sync-sensors.php --farm=1 --force (skips the interval check; disabled farms still skip)
 * Configure the source in Settings. Open-Meteo needs no key. Sensor.Community uses its public feed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

require_once dirname(__DIR__) . '/lib/FarmStore.php';

$config = require dirname(__DIR__) . '/core/config.php';
$options = getopt('', ['farm:', 'force']);
$onlyFarm = (int) ($options['farm'] ?? 0);
$force = array_key_exists('force', $options);

try {
    $pdo = new PDO($config['dsn'], $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $store = new FarmStore($pdo, $config['prefix'] ?? 'farm_', $config);
    $store->ensureSchema();
    $farms = $store->farms();
    $failed = false;
    foreach ($farms as $farm) {
        $farmId = (int) $farm['id'];
        if ($onlyFarm > 0 && $farmId !== $onlyFarm) {
            continue;
        }
        $store->setFarm($farmId);
        try {
            $result = $store->importSensorSource($force);
            if (!empty($result['skipped'])) {
                echo $farm['name'] . ': ' . $result['message'] . "\n";
                continue;
            }
            echo $farm['name'] . ': ' . $result['message'] . "\n";
            if (empty($result['ok'])) {
                $failed = true;
            }
        } catch (Throwable $error) {
            fwrite(STDERR, $farm['name'] . ': ' . $error->getMessage() . "\n");
            $failed = true;
        }
    }
    exit($failed ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Could not sync sensors: ' . $error->getMessage() . "\n");
    exit(1);
}
