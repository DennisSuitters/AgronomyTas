<?php
declare(strict_types=1);

/*
 * Focused check for safe schema upgrades.
 * Run: php tests/migration-backup-check.php
 *
 * It makes a temporary database at one version behind, then:
 * - blocks the backup folder and checks that the upgrade stops, changes no
 *   tables and keeps the old schema version;
 * - allows the backup folder and checks that a full pre-upgrade backup is
 *   written before the new tables, then the upgrade finishes;
 * - checks the migration status after failure and after success, and checks
 *   the status output from bin/migrate.php.
 *
 * It drops the temporary database and folder at the end. It never opens the
 * farm database.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

require_once dirname(__DIR__) . '/lib/FarmStore.php';

$config = require dirname(__DIR__) . '/core/config.php';
$dsn = (string) ($config['dsn'] ?? '');
$prefix = (string) ($config['prefix'] ?? 'farm_');
preg_match('/dbname=([^;]+)/', $dsn, $match);
$farmDb = $match[1] ?? '';
$serverDsn = trim((string) preg_replace('/dbname=[^;]*;?/', '', $dsn), ';');
$root = dirname(__DIR__);
$tempDb = 'pasture_migration_check_' . bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . '/farm-migration-check-' . bin2hex(random_bytes(4));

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
        if (is_dir($path)) {
            $removeDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
};
$tableExists = static function (PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
};
$metaValue = static function (PDO $pdo, string $table, string $name): ?string {
    $stmt = $pdo->prepare("SELECT value FROM `{$table}` WHERE name = ?");
    $stmt->execute([$name]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : (string) $value;
};
$runMigrate = static function (string $dsn, string $user, string $password, string $prefix, string $backupDir) use ($tempRoot): array {
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    $env['FARM_DSN'] = $dsn;
    $env['FARM_DB_USER'] = $user;
    $env['FARM_DB_PASSWORD'] = $password;
    $env['FARM_TABLE_PREFIX'] = $prefix;
    $env['FARM_BACKUP_DIR'] = $backupDir;
    $env['FARM_BACKUP_KEY'] = '';
    $proc = proc_open(
        [PHP_BINARY, $tempRoot . '/bin/migrate.php'],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        $tempRoot,
        $env,
    );
    if (!is_resource($proc)) {
        throw new RuntimeException('Could not run bin/migrate.php.');
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out, $err];
};

$pdo = null;
$server = null;

try {
    $goodBackupDir = $tempRoot . '/backups';
    foreach ([$tempRoot . '/core', $tempRoot . '/lib', $tempRoot . '/bin', $goodBackupDir] as $folder) {
        if (!mkdir($folder, 0777, true) && !is_dir($folder)) {
            throw new RuntimeException('Could not make the temporary folder ' . $folder);
        }
    }
    foreach (['core/config.php' => $tempRoot . '/core/config.php', 'lib/FarmStore.php' => $tempRoot . '/lib/FarmStore.php', 'lib/FarmMail.php' => $tempRoot . '/lib/FarmMail.php', 'lib/geometry.php' => $tempRoot . '/lib/geometry.php', 'bin/migrate.php' => $tempRoot . '/bin/migrate.php'] as $from => $to) {
        if (!copy($root . '/' . $from, $to)) {
            throw new RuntimeException('Could not copy ' . $from);
        }
    }
    $blocker = $tempRoot . '/blocked-file';
    if (file_put_contents($blocker, 'not a folder') === false) {
        throw new RuntimeException('Could not make the backup blocker file.');
    }
    $badBackupDir = $blocker . '/private';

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

    $goodConfig = $config;
    $goodConfig['backups'] = array_merge(
        is_array($config['backups'] ?? null) ? $config['backups'] : [],
        ['dir' => $goodBackupDir, 'key' => '', 'remote_url' => '', 'remote_token' => ''],
    );
    $badConfig = $goodConfig;
    $badConfig['backups']['dir'] = $badBackupDir;

    /* -------------------------- make an old database ------------------------- */
    $setup = new FarmStore($pdo, $prefix, $goodConfig);
    $setup->ensureSchema();
    $setup->seedIfEmpty();
    $suffix = bin2hex(random_bytes(4));
    $oldName = 'Pre-upgrade farm ' . $suffix;
    $setup->updateFarm(1, ['name' => $oldName]);
    foreach (glob($goodBackupDir . '/farm-*.json') ?: [] as $autoBackup) {
        @unlink($autoBackup);
    }
    $pdo->exec(
        "DELETE FROM `{$prefix}meta` WHERE name LIKE 'auto_backup_%' OR name IN ('schema_backup_at', 'schema_backup_file')"
    );
    $oldVersion = FarmStore::SCHEMA_VERSION - 1;
    $pdo->exec("DROP TABLE `{$prefix}rainfall`");
    $migrationFeatureId = (int) $pdo->query("SELECT id FROM `{$prefix}features` ORDER BY id LIMIT 1")->fetchColumn();
    $legacyGates = json_encode([
        ['at' => 0.1, 'width' => 2.4, 'swing' => 'in', 'hinge' => 'left'],
        ['id' => 'gkeep1234', 'at' => 0.6, 'width' => 3.2, 'swing' => 'out', 'hinge' => 'right'],
    ], JSON_UNESCAPED_SLASHES);
    $pdo->prepare("UPDATE `{$prefix}features` SET gates = ? WHERE id = ?")
        ->execute([$legacyGates, $migrationFeatureId]);
    $legacyWeatherTest = json_encode(['ok' => true, 'message' => 'OpenWeatherMap accepted the key.', 'at' => '2026-12-20T00:00:00Z']);
    $legacyWeather = $pdo->prepare("INSERT INTO `{$prefix}meta` (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
    $legacyWeather->execute(['openweather_api_key:1', 'legacyweatherkey123456']);
    $legacyWeather->execute(['weather_provider:1', 'onecall']);
    $legacyWeather->execute(['weather_key_test:1', $legacyWeatherTest]);
    $legacyWeather->execute(['weather_cache:1:forecast:1.000,1.000', '{}']);
    $legacyWeather->execute(['weather_rate:1:refresh', '[1]']);
    $pdo->exec("UPDATE `{$prefix}meta` SET value = '{$oldVersion}' WHERE name = 'schema_version'");
    $check(
        'the temporary database starts one schema version behind with old data',
        $metaValue($pdo, $prefix . 'meta', 'schema_version') === (string) $oldVersion
            && !$tableExists($pdo, $prefix . 'rainfall')
            && $tableExists($pdo, $prefix . 'features')
            && (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}farms` WHERE name = " . $pdo->quote($oldName))->fetchColumn() === 1,
        'version ' . $metaValue($pdo, $prefix . 'meta', 'schema_version'),
    );

    /* ---------------------- failed pre-upgrade backup stops ------------------ */
    $failed = false;
    $failure = '';
    $badStore = new FarmStore($pdo, $prefix, $badConfig);
    try {
        $badStore->ensureSchema();
    } catch (Throwable $error) {
        $failed = true;
        $failure = $error->getMessage();
    }
    $failedStatus = $badStore->migrationStatus();
    $check(
        'a failed pre-upgrade backup stops the schema upgrade',
        $failed && str_contains($failure, 'safety backup')
            && $metaValue($pdo, $prefix . 'meta', 'schema_version') === (string) $oldVersion
            && !$tableExists($pdo, $prefix . 'rainfall'),
        $failed ? $failure : 'no error',
    );
    $failedGates = json_decode((string) $pdo->query(
        "SELECT gates FROM `{$prefix}features` WHERE id = " . $migrationFeatureId
    )->fetchColumn(), true);
    $check(
        'the failed upgrade leaves no new schema table, version or gate id',
        !$tableExists($pdo, $prefix . 'rainfall')
            && $metaValue($pdo, $prefix . 'meta', 'schema_version') === (string) $oldVersion
            && glob($goodBackupDir . '/pre-upgrade-*.json') === []
            && is_array($failedGates) && ($failedGates[0]['id'] ?? '') === ''
            && ($failedGates[1]['id'] ?? '') === 'gkeep1234',
        'version ' . $metaValue($pdo, $prefix . 'meta', 'schema_version'),
    );
    $check(
        'migration status after a failed backup reports the old version and no backup',
        $failedStatus['schema_version'] === $oldVersion
            && $failedStatus['target_version'] === FarmStore::SCHEMA_VERSION
            && $failedStatus['last_backup_file'] === null
            && $failedStatus['last_backup_at'] === null,
        json_encode($failedStatus),
    );

    /* ------------------------ successful safe upgrade ------------------------ */
    $goodStore = new FarmStore($pdo, $prefix, $goodConfig);
    $upgradeError = '';
    try {
        $goodStore->ensureSchema();
    } catch (Throwable $error) {
        $upgradeError = $error->getMessage();
    }
    $preFiles = glob($goodBackupDir . '/pre-upgrade-v' . $oldVersion . '-*.json') ?: [];
    usort($preFiles, static fn (string $a, string $b): int => filemtime($a) <=> filemtime($b));
    $preFile = $preFiles[0] ?? '';
    $prePayload = $preFile !== '' ? json_decode((string) file_get_contents($preFile), true) : null;
    $check(
        'a safe schema upgrade writes one named pre-upgrade backup',
        $upgradeError === '' && count($preFiles) === 1 && is_file($preFile)
            && preg_match('/^pre-upgrade-v' . $oldVersion . '-\d{8}-\d{6}\.json$/', basename($preFile)) === 1,
        $upgradeError !== '' ? $upgradeError : implode(', ', array_map('basename', $preFiles)),
    );
    $check(
        'the backup holds the old tables and data before the new table exists',
        is_array($prePayload)
            && ($prePayload['format'] ?? '') === 'aurora-schema-backup'
            && (int) ($prePayload['from_version'] ?? 0) === $oldVersion
            && (int) ($prePayload['to_version'] ?? 0) === FarmStore::SCHEMA_VERSION
            && !empty($prePayload['created_at'])
            && isset($prePayload['tables'][$prefix . 'farms'])
            && in_array($oldName, array_column($prePayload['tables'][$prefix . 'farms'], 'name'), true)
            && !empty($prePayload['tables'][$prefix . 'features'])
            && !isset($prePayload['tables'][$prefix . 'meta'])
            && !isset($prePayload['tables'][$prefix . 'rainfall']),
        is_array($prePayload) ? json_encode(array_keys($prePayload['tables'] ?? [])) : 'no payload',
    );
    $migratedGates = json_decode((string) $pdo->query(
        "SELECT gates FROM `{$prefix}features` WHERE id = " . $migrationFeatureId
    )->fetchColumn(), true);
    $migratedIds = is_array($migratedGates) ? array_column($migratedGates, 'id') : [];
    $check(
        'the upgrade gives old gates ids and keeps ids that are already there',
        count($migratedIds) === 2
            && is_string($migratedIds[0] ?? null) && preg_match('/^g[a-f0-9]{8}$/', $migratedIds[0]) === 1
            && ($migratedIds[1] ?? '') === 'gkeep1234'
            && ($migratedGates[0]['at'] ?? null) == 0.1
            && ($migratedGates[0]['width'] ?? null) == 2.4
            && ($migratedGates[1]['at'] ?? null) == 0.6,
        json_encode($migratedIds),
    );
    $weatherAfter = $goodStore->weatherSettings();
    $legacyWeatherRows = (int) $pdo->query(
        "SELECT COUNT(*) FROM `{$prefix}meta` WHERE name IN ('openweather_api_key:1', 'weather_provider:1', 'weather_key_test:1', 'weather_cache:1:forecast:1.000,1.000', 'weather_rate:1:refresh')"
    )->fetchColumn();
    $check(
        'the upgrade moves saved farm weather settings to the site',
        $metaValue($pdo, $prefix . 'meta', 'openweather_api_key') === 'legacyweatherkey123456'
            && $metaValue($pdo, $prefix . 'meta', 'weather_provider') === 'onecall'
            && $metaValue($pdo, $prefix . 'meta', 'weather_key_test') === $legacyWeatherTest
            && $legacyWeatherRows === 0
            && ($weatherAfter['configured'] ?? false) === true
            && ($weatherAfter['source'] ?? '') === 'saved'
            && ($weatherAfter['mode'] ?? '') === 'onecall',
        json_encode(['configured' => $weatherAfter['configured'] ?? null, 'mode' => $weatherAfter['mode'] ?? null, 'old_rows' => $legacyWeatherRows]),
    );
    $goodStatus = $goodStore->migrationStatus();
    $check(
        'the upgrade finishes after the backup and creates the new table',
        $upgradeError === ''
            && $tableExists($pdo, $prefix . 'rainfall')
            && $metaValue($pdo, $prefix . 'meta', 'schema_version') === (string) FarmStore::SCHEMA_VERSION,
        $upgradeError !== '' ? $upgradeError : 'version ' . $metaValue($pdo, $prefix . 'meta', 'schema_version'),
    );
    $check(
        'migration status after the upgrade reports the current version and backup file',
        $goodStatus['schema_version'] === FarmStore::SCHEMA_VERSION
            && $goodStatus['target_version'] === FarmStore::SCHEMA_VERSION
            && $goodStatus['last_backup_file'] === basename($preFile)
            && is_string($goodStatus['last_backup_at'])
            && strtotime($goodStatus['last_backup_at']) !== false
            && is_file($goodBackupDir . '/' . $goodStatus['last_backup_file']),
        json_encode($goodStatus),
    );

    /* ------------------------- bin/migrate.php status ------------------------ */
    [$migrateCode, $migrateOut, $migrateErr] = $runMigrate(
        $tempDsn,
        (string) $config['user'],
        (string) $config['password'],
        $prefix,
        $goodBackupDir,
    );
    $check(
        'bin/migrate.php reports the current schema version and last safety backup',
        $migrateCode === 0
            && str_contains($migrateOut, 'Schema version ' . FarmStore::SCHEMA_VERSION . ' of ' . FarmStore::SCHEMA_VERSION . '.')
            && str_contains($migrateOut, 'Safety backup: ' . basename($preFile) . ' at ')
            && trim($migrateErr) === '',
        "exit {$migrateCode}, out " . trim($migrateOut) . ', err ' . trim($migrateErr),
    );
} catch (Throwable $error) {
    $check('the migration backup check ran without an error', false, $error->getMessage());
} finally {
    if ($pdo instanceof PDO) {
        $pdo = null;
    }
    if ($server instanceof PDO && preg_match('/^pasture_migration_check_[a-f0-9]+$/', $tempDb)) {
        $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
    }
    $removeDir($tempRoot);
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'MIGRATION BACKUP CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
