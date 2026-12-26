<?php
declare(strict_types=1);

/*
 * Update the database tables to the current schema version.
 * Run: php bin/migrate.php
 * Existing live data gets a full safety backup before the first change.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this from the command line.\n");
}

require_once dirname(__DIR__) . '/lib/FarmStore.php';

$config = require dirname(__DIR__) . '/core/config.php';
try {
    $pdo = new PDO($config['dsn'], $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $store = new FarmStore($pdo, $config['prefix'] ?? 'farm_', $config);
    $store->ensureSchema();
    $status = $store->migrationStatus();
    echo 'Schema version ' . $status['schema_version'] . ' of ' . $status['target_version'] . ".\n";
    if (!empty($status['last_backup_file'])) {
        echo 'Safety backup: ' . $status['last_backup_file'] . ' at ' . ($status['last_backup_at'] ?? '') . ".\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Could not update the database: ' . $error->getMessage() . "\n");
    exit(1);
}
