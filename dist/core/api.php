<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/FarmStore.php';
require_once dirname(__DIR__) . '/lib/FarmAccounts.php';
require_once dirname(__DIR__) . '/lib/FarmAccess.php';
require_once dirname(__DIR__) . '/lib/FarmApi.php';

$fail = static function (string $message, Throwable $error): void {
    error_log((string) $error);
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message]);
    exit;
};

try {
    $config = require __DIR__ . '/config.php';
    try {
        $pdo = new PDO(
            $config['dsn'],
            $config['user'],
            $config['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    } catch (PDOException $error) {
        $fail('The farm database is not available. Check core/config.local.php or the environment variables.', $error);
    }

    $prefix = (string) ($config['prefix'] ?? 'farm_');
    $store = new FarmStore($pdo, $prefix, $config);
    $store->ensureSchema();
    $store->seedIfEmpty();
    $accounts = new FarmAccounts($pdo, $prefix, $config);
    $accounts->ensureDefaults();
    (new FarmApi($store, new FarmAccess($config, $accounts)))->handle();
} catch (Throwable $error) {
    $fail('The farm data could not be prepared. Check the server error log.', $error);
}
