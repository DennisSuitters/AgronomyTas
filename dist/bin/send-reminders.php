<?php
declare(strict_types=1);

/*
 * Send due reminder alerts outside the open editor.
 * Run from cron once a day or more: php bin/send-reminders.php
 * Optional: php bin/send-reminders.php --farm=1 --force
 * Set FARM_NOTIFY_EMAIL or FARM_NOTIFY_WEBHOOK in config or the environment.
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
            $result = $store->sendNotifications($force);
            if (!empty($result['sent'])) {
                echo $farm['name'] . ': sent ' . (int) ($result['count'] ?? 0) . " alert(s).\n";
            } else {
                echo $farm['name'] . ': ' . ($result['reason'] ?? 'nothing to send') . ".\n";
            }
            foreach (($result['errors'] ?? []) as $error) {
                fwrite(STDERR, $farm['name'] . ': ' . $error . "\n");
                $failed = true;
            }
        } catch (Throwable $error) {
            $message = $error->getMessage();
            if ($error instanceof FarmStoreError && $error->status === 400
                && str_contains($message, 'notification email or webhook')) {
                echo $farm['name'] . ": no alert channel configured.\n";
                continue;
            }
            fwrite(STDERR, $farm['name'] . ': ' . $message . "\n");
            $failed = true;
        }
    }
    exit($failed ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Could not send reminders: ' . $error->getMessage() . "\n");
    exit(1);
}
