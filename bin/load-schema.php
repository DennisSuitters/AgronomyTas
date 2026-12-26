<?php
declare(strict_types=1);

/*
 * Load schema.sql into a database.
 *
 * Run: php bin/load-schema.php
 *      php bin/load-schema.php --database=farm --prefix=farm_
 *
 * Without flags it reads core/config.php, so it uses the same database and prefix as
 * the app. It creates the database when it is missing, then creates the tables.
 * It is safe to run more than once.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this script from the command line.\n");
}

require_once dirname(__DIR__) . '/lib/schema.php';

$config = require dirname(__DIR__) . '/core/config.php';
$options = getopt('', ['database:', 'prefix:']);

preg_match('/dbname=([^;]+)/', (string) $config['dsn'], $match);
$database = (string) ($options['database'] ?? ($match[1] ?? ''));
$prefix = (string) ($options['prefix'] ?? ($config['prefix'] ?? 'farm_'));

if ($database === '') {
    fwrite(STDERR, "Give a database name with --database=NAME or in core/config.local.php.\n");
    exit(1);
}

try {
    $serverDsn = trim((string) preg_replace('/dbname=[^;]*;?/', '', (string) $config['dsn']), ';');
    $pdo = new PDO($serverDsn, $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $template = (string) file_get_contents(dirname(__DIR__) . '/schema.sql');
    $sql = SchemaTools::render($template, $database, $prefix);
    foreach (SchemaTools::statements($sql) as $statement) {
        $pdo->exec($statement);
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Could not load schema.sql: ' . $error->getMessage() . "\n");
    exit(1);
}

echo "Loaded schema.sql into {$database} with prefix '{$prefix}'.\n";
