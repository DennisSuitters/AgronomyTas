<?php
declare(strict_types=1);

/*
 * Repeatable check for schema.sql.
 * Run: php tests/schema-check.php
 *
 * It makes two temporary databases. It loads schema.sql into one, and the API's
 * own table setup (FarmStore::ensureSchema) into the other. It checks the seven
 * tables, their fields, indexes and foreign keys, then compares both databases.
 * It drops both temporary databases at the end. It never opens the farm database.
 *
 * The check fails when schema.sql and the API table setup drift apart.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

require_once dirname(__DIR__) . '/lib/schema.php';

$config = require dirname(__DIR__) . '/core/config.php';
$dsn = (string) ($config['dsn'] ?? '');
$prefix = (string) ($config['prefix'] ?? 'farm_');
$schemaFile = dirname(__DIR__) . '/schema.sql';
$libFile = dirname(__DIR__) . '/lib/FarmStore.php';

preg_match('/dbname=([^;]+)/', $dsn, $match);
$farmDb = $match[1] ?? '';
$serverDsn = trim((string) preg_replace('/dbname=[^;]*;?/', '', $dsn), ';');

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' :: ' . $detail);
};

$expectedFields = SchemaTools::expectedFields();
$tableNames = SchemaTools::expectedTables($prefix);
sort($tableNames);
$expectedForeignKeys = SchemaTools::expectedForeignKeys($prefix);

$schemaDb = null;
$apiDb = null;
$migrateDb = null;
$dropped = [];

/** Drop a temporary database, but never the farm database. */
$dropDb = static function (PDO $db, ?string $name, string $farmDb): bool {
    if ($name === null || $name === '' || $name === $farmDb) {
        return false;
    }
    if (!preg_match('/^pasture_(schema|api|migrate)_check_[a-f0-9]+$/', $name)) {
        return false;
    }
    $db->exec("DROP DATABASE IF EXISTS `{$name}`");
    return true;
};

try {
    $check('config.php gives a database name', $farmDb !== '', $dsn);
    $check('schema.sql exists', is_file($schemaFile), $schemaFile);
    $check('the API table setup exists', is_file($libFile), $libFile);

    if (is_file($schemaFile) && is_file($libFile)) {
        $suffix = bin2hex(random_bytes(4));
        $schemaDb = 'pasture_schema_check_' . $suffix;
        $apiDb = 'pasture_api_check_' . $suffix;
        $migrateDb = 'pasture_migrate_check_' . $suffix;

        $check(
            'the temporary names are not the farm database',
            $schemaDb !== $farmDb && $apiDb !== $farmDb && $migrateDb !== $farmDb,
            $farmDb,
        );

        $server = new PDO($serverDsn, $config['user'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $server->exec("CREATE DATABASE `{$schemaDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $server->exec("CREATE DATABASE `{$apiDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $server->exec("CREATE DATABASE `{$migrateDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $databases = $server->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
        $check(
            'the check makes three temporary databases',
            in_array($schemaDb, $databases, true) && in_array($apiDb, $databases, true)
                && in_array($migrateDb, $databases, true),
        );

        // Load schema.sql, filled in with the temporary name and the config prefix.
        $template = (string) file_get_contents($schemaFile);
        $sql = SchemaTools::render($template, $schemaDb, $prefix);
        $loaded = true;
        $loadError = '';
        try {
            foreach (SchemaTools::statements($sql) as $statement) {
                $server->exec($statement);
            }
        } catch (PDOException $error) {
            $loaded = false;
            $loadError = $error->getMessage();
        }
        $check('schema.sql loads into a temporary database', $loaded, $loadError);

        // Build the same tables with the code the API uses.
        $apiDsn = preg_match('/dbname=/', $dsn)
            ? (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $apiDb, $dsn)
            : rtrim($dsn, ';') . ';dbname=' . $apiDb;
        $apiPdo = new PDO($apiDsn, $config['user'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        require_once $libFile;
        $apiSetup = true;
        $apiError = '';
        try {
            (new FarmStore($apiPdo, $prefix))->ensureSchema();
        } catch (Throwable $error) {
            $apiSetup = false;
            $apiError = $error->getMessage();
        }
        $check('the API table setup runs on a temporary database', $apiSetup, $apiError);

        $fromSchema = SchemaTools::snapshot($server, $schemaDb, $tableNames);
        $fromApi = SchemaTools::snapshot($apiPdo, $apiDb, $tableNames);

        // The seven tables, and nothing else.
        $check(
            'schema.sql makes the seven tables',
            $fromSchema['tables'] === $tableNames,
            implode(', ', $fromSchema['tables']),
        );
        $check(
            'the API setup makes the seven tables',
            $fromApi['tables'] === $tableNames,
            implode(', ', $fromApi['tables']),
        );

        // The fields of each table, in order.
        $fieldsOk = true;
        $fieldsDetail = '';
        foreach ($expectedFields as $suffix => $fields) {
            $table = $prefix . $suffix;
            $actual = array_map(
                static fn (string $row): string => explode('|', $row)[0],
                $fromSchema['columns'][$table] ?? [],
            );
            if ($actual !== $fields) {
                $fieldsOk = false;
                $fieldsDetail = $table . ' has ' . implode(', ', $actual);
                break;
            }
        }
        $check('schema.sql has the expected field in each table', $fieldsOk, $fieldsDetail);
        $check(
            'schema.sql has the expected foreign keys',
            $fromSchema['foreign_keys'] === $expectedForeignKeys,
            implode(' ; ', $fromSchema['foreign_keys']),
        );

        // The API setup and schema.sql must describe the same database.
        $check(
            'the table list matches the API setup',
            $fromSchema['tables'] === $fromApi['tables'],
            'schema.sql: ' . implode(', ', $fromSchema['tables']) . ' / API: ' . implode(', ', $fromApi['tables']),
        );
        $check(
            'the fields match the API setup',
            $fromSchema['columns'] === $fromApi['columns'],
            SchemaTools::firstDifference($fromSchema['columns'], $fromApi['columns']),
        );
        $check(
            'the indexes match the API setup',
            $fromSchema['indexes'] === $fromApi['indexes'],
            SchemaTools::firstDifference($fromSchema['indexes'], $fromApi['indexes']),
        );
        $check(
            'the foreign keys match the API setup',
            $fromSchema['foreign_keys'] === $fromApi['foreign_keys'],
            SchemaTools::firstDifference(
                ['foreign keys' => $fromSchema['foreign_keys']],
                ['foreign keys' => $fromApi['foreign_keys']],
            ),
        );
        $check(
            'the table options match the API setup',
            $fromSchema['options'] === $fromApi['options'],
            SchemaTools::firstDifference($fromSchema['options'], $fromApi['options']),
        );

        // The demo data must be seeded once, not whenever the map is empty.
        $store = new FarmStore($apiPdo, $prefix);
        $store->ensureSchema();
        $seedCounts = static function (string $table) use ($apiPdo, $prefix): int {
            return (int) $apiPdo->query("SELECT COUNT(*) FROM `{$prefix}{$table}`")->fetchColumn();
        };
        $before = $seedCounts('features');
        $store->seedIfEmpty();
        $seeded = $seedCounts('features');
        $seededExtras = [];
        foreach (['photos', 'share_links', 'backup_snapshots', 'api_tokens', 'webhooks', 'notification_deliveries'] as $table) {
            $seededExtras[$table] = $seedCounts($table);
        }
        $apiPdo->exec("DELETE FROM `{$prefix}features`");
        $store->seedIfEmpty();
        $afterClear = $seedCounts('features');
        $afterExtras = [];
        foreach (array_keys($seededExtras) as $table) {
            $afterExtras[$table] = $seedCounts($table);
        }
        $check(
            'the demo data and examples are seeded once, not after every empty state',
            $before === 0 && $seeded === 14 && $afterClear === 0
                && $seededExtras === [
                    'photos' => 2, 'share_links' => 2, 'backup_snapshots' => 1,
                    'api_tokens' => 1, 'webhooks' => 1, 'notification_deliveries' => 2,
                ]
                && $afterExtras === $seededExtras,
            "{$before}/{$seeded}/{$afterClear} " . json_encode($seededExtras)
                . ' after ' . json_encode($afterExtras),
        );

        // An old database without label settings gets the fields and keeps its data.
        $migratePdo = new PDO($serverDsn . ';dbname=' . $migrateDb, $config['user'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $farmsTable = $prefix . 'farms';
        $migratePdo->exec(<<<SQL
CREATE TABLE `{$farmsTable}` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(120) NOT NULL DEFAULT '',
    `area_unit` VARCHAR(12) NOT NULL DEFAULT 'acres',
    `distance_unit` VARCHAR(8) NOT NULL DEFAULT 'm',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        $migratePdo->exec(
            "INSERT INTO `{$farmsTable}` (`name`, `area_unit`, `distance_unit`) VALUES ('Old farm', 'hectares', 'ft')",
        );
        $migrateStore = new FarmStore($migratePdo, $prefix);
        $migrateStore->ensureSchema();
        $labelField = $migratePdo->query("SHOW COLUMNS FROM `{$farmsTable}` LIKE 'label_mode'")->fetch(PDO::FETCH_ASSOC);
        $oldFarm = $migratePdo->query(
            "SELECT name, area_unit, distance_unit, label_mode, label_names_only, layer_labels FROM `{$farmsTable}` WHERE id = 1",
        )->fetch(PDO::FETCH_ASSOC);
        $metaValue = $migratePdo->query(
            "SELECT value FROM `{$prefix}meta` WHERE name = 'schema_version'",
        )->fetchColumn();
        $check(
            'an old database gets the label fields with their defaults',
            is_array($labelField) && $oldFarm
                && $oldFarm['label_mode'] === 'hover'
                && (int) $oldFarm['label_names_only'] === 0
                && $oldFarm['layer_labels'] === '{}'
                && $oldFarm['name'] === 'Old farm'
                && $oldFarm['area_unit'] === 'hectares'
                && $oldFarm['distance_unit'] === 'ft',
            $oldFarm ? json_encode($oldFarm) : 'no farm row',
        );
        $migrateStore->updateFarm(1, [
            'label_names_only' => true,
            'layer_labels' => ['pasture' => true, 'fence' => false],
        ]);
        $savedFarm = $migrateStore->updateFarm(1, []);
        $check(
            'the farm keeps the names-only and per-layer label choices',
            $savedFarm['label_names_only'] === true
                && $savedFarm['layer_labels'] === ['pasture' => true, 'fence' => false],
            json_encode($savedFarm),
        );
        $badLayers = false;
        try {
            $migrateStore->updateFarm(1, ['layer_labels' => ['fence' => 'yes']]);
        } catch (FarmStoreError $error) {
            $badLayers = true;
        }
        $check('a bad layer label choice is refused', $badLayers, 'no error');
        $check(
            'an old database gets the current schema version',
            (string) $metaValue === (string) FarmStore::SCHEMA_VERSION,
            (string) $metaValue,
        );
        $oldTables = $migratePdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $reminderLink = $migratePdo->query("SHOW COLUMNS FROM `{$prefix}reminders` LIKE 'entity_id'")->fetch(PDO::FETCH_ASSOC);
        $reminderRepeat = $migratePdo->query("SHOW COLUMNS FROM `{$prefix}reminders` LIKE 'repeat_days'")->fetch(PDO::FETCH_ASSOC);
        $check(
            'an old database gets reminder links, repeat days, animal records and client ops',
            in_array($prefix . 'history', $oldTables, true)
                && in_array($prefix . 'reminders', $oldTables, true)
                && in_array($prefix . 'animal_records', $oldTables, true)
                && in_array($prefix . 'client_ops', $oldTables, true)
                && is_array($reminderLink) && is_array($reminderRepeat),
            implode(', ', $oldTables),
        );
    }
} catch (Throwable $error) {
    $check('the check ran without an error', false, $error->getMessage());
} finally {
    if (isset($server) && $server instanceof PDO) {
        foreach ([$schemaDb, $apiDb, $migrateDb] as $name) {
            if ($name !== null && $dropDb($server, $name, $farmDb)) {
                $dropped[] = $name;
            }
        }
        $remaining = $server->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
        if ($dropped) {
            $left = array_intersect($dropped, $remaining);
            $check('the temporary databases are dropped', $left === [], implode(', ', $left));
        }
        $check(
            'the farm database still exists',
            $farmDb !== '' && in_array($farmDb, $remaining, true),
            $farmDb,
        );
    }
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'SCHEMA CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
