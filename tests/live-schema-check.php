<?php
declare(strict_types=1);

/*
 * Repeatable check for the live farm database.
 * Run: php tests/live-schema-check.php
 *
 * It reads the farm database and compares the tables with the setup the API
 * makes today. It only runs SELECT queries on the farm database. It builds the
 * reference setup in a temporary database and drops that database at the end.
 *
 * The check fails when the farm database is missing a table, field, index or
 * key that the current code creates. In that case, open the app once (api.php
 * runs ensureSchema on each request) or run php bin/load-schema.php.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

require_once dirname(__DIR__) . '/lib/schema.php';
require_once dirname(__DIR__) . '/lib/FarmStore.php';

$config = require dirname(__DIR__) . '/core/config.php';
$dsn = (string) ($config['dsn'] ?? '');
$prefix = (string) ($config['prefix'] ?? 'farm_');

preg_match('/dbname=([^;]+)/', $dsn, $match);
$farmDb = $match[1] ?? '';
$serverDsn = trim((string) preg_replace('/dbname=[^;]*;?/', '', $dsn), ';');
$tables = SchemaTools::expectedTables($prefix);
sort($tables);

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' :: ' . $detail);
};

$tempDb = null;
$dropped = false;

try {
    $check('config.php gives a database name', $farmDb !== '', $dsn);
    $farmPdo = new PDO($dsn, $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    // Read the farm database. No INSERT, UPDATE, DELETE or DDL.
    $live = SchemaTools::snapshot($farmPdo, $farmDb, $tables);
    $missing = array_diff($tables, $live['tables']);
    $check('every expected table is present', $missing === [], implode(', ', $missing));
    // Other tables in the same database belong to other software, so ignore them.
    $live['tables'] = array_values(array_intersect($live['tables'], $tables));

    $metaTable = $prefix . 'meta';
    $version = null;
    $seeded = null;
    if (in_array($metaTable, $live['tables'], true)) {
        $stmt = $farmPdo->prepare("SELECT name, value FROM `{$metaTable}` WHERE name IN ('schema_version', 'demo_seeded')");
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$name, $value]) {
            if ($name === 'schema_version') {
                $version = (string) $value;
            }
            if ($name === 'demo_seeded') {
                $seeded = (string) $value;
            }
        }
    }
    $check(
        'the farm database has the current schema version',
        $version === (string) FarmStore::SCHEMA_VERSION,
        'version is ' . ($version ?? 'missing'),
    );
    $check('the demo data flag is set', $seeded !== null, 'demo_seeded is missing');

    // Build the reference setup in a temporary database.
    $suffix = bin2hex(random_bytes(4));
    $tempDb = 'pasture_live_check_' . $suffix;
    $check('the temporary name is not the farm database', $tempDb !== $farmDb, $farmDb);
    $server = new PDO($serverDsn, $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $server->exec("CREATE DATABASE `{$tempDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $tempDsn = preg_match('/dbname=/', $dsn)
        ? (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $tempDb, $dsn)
        : rtrim($dsn, ';') . ';dbname=' . $tempDb;
    $tempPdo = new PDO($tempDsn, $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    (new FarmStore($tempPdo, $prefix))->ensureSchema();
    $fresh = SchemaTools::snapshot($tempPdo, $tempDb, $tables);
    $fresh['tables'] = array_values(array_intersect($fresh['tables'], $tables));

    $check(
        'the table list matches the current code',
        $live['tables'] === $fresh['tables'],
        SchemaTools::firstDifference(['tables' => $live['tables']], ['tables' => $fresh['tables']]),
    );
    // Column order does not change how the app works, so compare by name.
    $byName = static function (array $columns): array {
        foreach ($columns as $table => $rows) {
            sort($rows);
            $columns[$table] = $rows;
        }
        return $columns;
    };
    $liveColumns = $byName($live['columns']);
    $freshColumns = $byName($fresh['columns']);
    $check(
        'the fields match the current code',
        $liveColumns === $freshColumns,
        SchemaTools::firstDifference($liveColumns, $freshColumns),
    );
    $check(
        'the indexes match the current code',
        $live['indexes'] === $fresh['indexes'],
        SchemaTools::firstDifference($live['indexes'], $fresh['indexes']),
    );
    $check(
        'the foreign keys match the current code',
        $live['foreign_keys'] === $fresh['foreign_keys'],
        SchemaTools::firstDifference(
            ['foreign keys' => $live['foreign_keys']],
            ['foreign keys' => $fresh['foreign_keys']],
        ),
    );
    $check(
        'the table options match the current code',
        $live['options'] === $fresh['options'],
        SchemaTools::firstDifference($live['options'], $fresh['options']),
    );
} catch (Throwable $error) {
    $check('the check ran without an error', false, $error->getMessage());
} finally {
    if (isset($server) && $server instanceof PDO && is_string($tempDb) && $tempDb !== $farmDb) {
        if (preg_match('/^pasture_live_check_[a-f0-9]+$/', $tempDb)) {
            $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
            $dropped = true;
        }
        $remaining = $server->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
        $check('the temporary database is dropped', $dropped && !in_array($tempDb, $remaining, true), $tempDb);
        $check('the farm database still exists', in_array($farmDb, $remaining, true), $farmDb);
    }
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'LIVE SCHEMA CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
