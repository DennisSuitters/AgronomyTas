<?php
declare(strict_types=1);

/*
 * Store check for the ten gate and pest follow-ups: chemical stock subtraction
 * and restore, chemical presets, editable gate inspection data, gate service
 * date, multiple record photos, pest pressure data, bulk pest updates, issue
 * report filters, overdue follow-up tasks and gates on areas and fence lines.
 * Run: php tests/gate-pest-followups-store-check.php
 *
 * It makes one temporary database and one temporary upload folder. It drops
 * both at the end. It never opens the farm database.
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

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' :: ' . $detail);
};

$db = null;
$tempDb = 'pasture_gate_pest_check_' . bin2hex(random_bytes(4));
$uploadDir = sys_get_temp_dir() . '/farm-gate-pest-uploads-' . bin2hex(random_bytes(4));
$oldUpload = getenv('FARM_UPLOAD_DIR');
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

try {
    $check('the temporary database is not the farm database', $tempDb !== $farmDb && $farmDb !== '', $farmDb);
    $server = new PDO($serverDsn, $config['user'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $server->exec("CREATE DATABASE `{$tempDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $tempDsn = preg_match('/dbname=/', $dsn)
        ? (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $tempDb, $dsn)
        : rtrim($dsn, ';') . ';dbname=' . $tempDb;
    $db = new PDO($tempDsn, $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    putenv('FARM_UPLOAD_DIR=' . $uploadDir);

    $store = new FarmStore($db, $prefix);
    $store->ensureSchema();
    $square = [[-37.65, 144.75], [-37.65, 144.751], [-37.651, 144.751], [-37.651, 144.75]];
    $pasture = $store->createFeature([
        'name' => 'Pest paddock',
        'category' => 'pasture',
        'points' => $square,
        'version' => 1,
    ]);

    /* Chemical stock presets and stock subtraction and restore. */
    $chemical = $store->createChemical([
        'name' => 'Preset spray', 'active_ingredient' => 'Metsulfuron',
        'quantity' => 10, 'unit' => 'L',
        'default_rate' => '2 L/ha', 'reentry_days' => 3, 'withhold_days' => 7,
    ]);
    $check(
        'a chemical stores default rate, re-entry days and withholding days',
        $chemical['default_rate'] === '2 L/ha'
            && $chemical['reentry_days'] === 3
            && $chemical['withhold_days'] === 7,
        json_encode($chemical),
    );
    $chemical = $store->updateChemical((int) $chemical['id'], [
        'default_rate' => '2.5 L/ha', 'reentry_days' => 4, 'withhold_days' => 10,
        'base_version' => $chemical['version'],
    ]);
    $check(
        'a chemical edit updates the treatment presets',
        $chemical['default_rate'] === '2.5 L/ha'
            && $chemical['reentry_days'] === 4
            && $chemical['withhold_days'] === 10,
        json_encode($chemical),
    );
    $quantityOf = static function () use ($store, $chemical): float {
        foreach ($store->chemicals() as $row) {
            if ((int) $row['id'] === (int) $chemical['id']) {
                return (float) $row['quantity'];
            }
        }
        return -1.0;
    };
    $pest = $store->createRecord([
        'feature_id' => $pasture['id'], 'kind' => 'issue', 'record_date' => '2026-12-20',
        'note' => 'Thistles by the gate', 'issue_type' => 'Weed', 'severity' => 'high',
        'issue_status' => 'open', 'pest_name' => 'Scotch thistle',
        'chemical_id' => $chemical['id'], 'chemical_qty' => 2.5,
    ]);
    $afterCreate = $quantityOf();
    $pest = $store->updateRecord((int) $pest['id'], [
        'chemical_qty' => 1.5, 'base_version' => $pest['version'],
    ]);
    $afterEdit = $quantityOf();
    $store->deleteRecord((int) $pest['id']);
    $afterDelete = $quantityOf();
    $check(
        'a pest treatment subtracts used stock and edit or delete restores it',
        abs($afterCreate - 7.5) < 0.001
            && abs($afterEdit - 8.5) < 0.001
            && abs($afterDelete - 10.0) < 0.001,
        json_encode([$afterCreate, $afterEdit, $afterDelete]),
    );
    $smallUse = $store->createRecord([
        'feature_id' => $pasture['id'], 'kind' => 'issue', 'record_date' => '2026-12-20',
        'note' => 'Small use', 'issue_type' => 'Weed', 'severity' => 'low',
        'issue_status' => 'open', 'pest_name' => 'Small weed',
        'chemical_id' => $chemical['id'], 'chemical_qty' => 1,
    ]);
    $overuseBlocked = false;
    try {
        $store->updateRecord((int) $smallUse['id'], [
            'chemical_qty' => 11, 'base_version' => $smallUse['version'],
        ]);
    } catch (Throwable $error) {
        $overuseBlocked = str_contains($error->getMessage(), 'Not enough');
    }
    $stockAfterReject = $quantityOf();
    $store->deleteRecord((int) $smallUse['id']);
    $check(
        'a treatment cannot use more stock than is available',
        $overuseBlocked && abs($stockAfterReject - 9.0) < 0.001 && abs($quantityOf() - 10.0) < 0.001,
        json_encode([$overuseBlocked, $stockAfterReject, $quantityOf()]),
    );

    /* Multiple photos, pressure data, bulk update and filters. */
    $pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    $photoRecord = $store->createRecord([
        'feature_id' => $pasture['id'], 'kind' => 'issue', 'record_date' => '2026-12-21',
        'note' => 'Blackberry at the fence', 'issue_type' => 'Weed', 'severity' => 'high',
        'issue_status' => 'open', 'pest_name' => 'Blackberry', 'affected_pct' => 30,
    ]);
    $store->createPhoto([
        'entity_type' => 'record', 'entity_id' => $photoRecord['id'],
        'caption' => 'Before treatment', 'data_url' => $pixel, 'thumb_url' => $pixel,
    ]);
    $store->createPhoto([
        'entity_type' => 'record', 'entity_id' => $photoRecord['id'],
        'caption' => 'After treatment', 'data_url' => $pixel, 'thumb_url' => $pixel,
    ]);
    $photoBack = null;
    foreach ($store->records((int) $pasture['id']) as $row) {
        if ((int) $row['id'] === (int) $photoRecord['id']) {
            $photoBack = $row;
            break;
        }
    }
    $photos = is_array($photoBack['photos'] ?? null) ? $photoBack['photos'] : [];
    $check(
        'a pest record keeps each linked photo in order',
        count($photos) === 2
            && ($photos[0]['caption'] ?? '') === 'Before treatment'
            && ($photos[1]['caption'] ?? '') === 'After treatment'
            && ($photoBack['photo_thumb'] ?? '') !== '',
        json_encode($photoBack),
    );

    $trendOne = $store->createRecord([
        'feature_id' => $pasture['id'], 'kind' => 'issue', 'record_date' => '2026-12-01',
        'note' => 'Gorse early', 'issue_type' => 'Invasive weed', 'severity' => 'medium',
        'issue_status' => 'open', 'pest_name' => 'Gorse', 'affected_pct' => 10,
    ]);
    $trendTwo = $store->createRecord([
        'feature_id' => $pasture['id'], 'kind' => 'issue', 'record_date' => '2026-12-08',
        'note' => 'Gorse later', 'issue_type' => 'Invasive weed', 'severity' => 'medium',
        'issue_status' => 'open', 'pest_name' => 'Gorse', 'affected_pct' => 25,
    ]);
    $gorseRows = array_values(array_filter($store->records((int) $pasture['id']),
        static fn (array $row): bool => ($row['pest_name'] ?? '') === 'Gorse'));
    $check(
        'pest pressure records keep their dates and measures for trends',
        count($gorseRows) === 2
            && ($gorseRows[0]['record_date'] ?? '') === '2026-12-08'
            && abs((float) ($gorseRows[0]['affected_pct'] ?? 0) - 25) < 0.01
            && ($gorseRows[1]['record_date'] ?? '') === '2026-12-01'
            && abs((float) ($gorseRows[1]['affected_pct'] ?? 0) - 10) < 0.01,
        json_encode($gorseRows),
    );

    $bulkOne = $store->createRecord([
        'feature_id' => $pasture['id'], 'kind' => 'issue', 'record_date' => '2026-12-18',
        'note' => 'Rabbit one', 'issue_type' => 'Animal pest', 'severity' => 'low',
        'issue_status' => 'open', 'pest_name' => 'Rabbit', 'pest_count' => 3,
    ]);
    $bulkTwo = $store->createRecord([
        'feature_id' => $pasture['id'], 'kind' => 'issue', 'record_date' => '2026-12-19',
        'note' => 'Rabbit two', 'issue_type' => 'Animal pest', 'severity' => 'low',
        'issue_status' => 'open', 'pest_name' => 'Rabbit', 'pest_count' => 6,
    ]);
    $bulkUpdated = [];
    foreach ([$bulkOne, $bulkTwo] as $row) {
        $bulkUpdated[] = $store->updateRecord((int) $row['id'], [
            'issue_status' => 'in_progress', 'severity' => 'high',
            'base_version' => $row['version'],
        ]);
    }
    $check(
        'a bulk pest update changes status and severity on every selected record',
        count($bulkUpdated) === 2 && array_reduce($bulkUpdated,
            static fn (bool $ok, array $row): bool => $ok
                && ($row['issue_status'] ?? '') === 'in_progress'
                && ($row['severity'] ?? '') === 'high', true),
        json_encode($bulkUpdated),
    );

    $animalReport = $store->issueReport(null, null, 'Animal pest', 'high', 'in_progress', (int) $pasture['id']);
    $weedReport = $store->issueReport(null, null, 'Weed', 'high', 'open', (int) $pasture['id']);
    $check(
        'the issue report filters by pest type, severity, status and area',
        count($animalReport['items']) === 2
            && array_reduce($animalReport['items'],
                static fn (bool $ok, array $row): bool => $ok
                    && ($row['issue_type'] ?? '') === 'Animal pest'
                    && ($row['severity'] ?? '') === 'high'
                    && ($row['issue_status'] ?? '') === 'in_progress'
                    && (int) ($row['feature_id'] ?? 0) === (int) $pasture['id'], true)
            && count($weedReport['items']) === 1
            && ($weedReport['items'][0]['pest_name'] ?? '') === 'Blackberry',
        json_encode([$animalReport['items'], $weedReport['items']]),
    );

    /* Overdue follow-up task data, editable inspection data and gate service date. */
    $overdue = $store->createRecord([
        'feature_id' => $pasture['id'], 'kind' => 'issue', 'record_date' => '2019-12-20',
        'note' => 'Old rabbit warren', 'issue_type' => 'Animal pest', 'severity' => 'high',
        'issue_status' => 'open', 'pest_name' => 'Rabbit', 'follow_up_on' => '2020-01-01',
    ]);
    $overdueReminder = null;
    foreach ($store->reminders() as $row) {
        if ((int) $row['id'] === (int) ($overdue['follow_up_reminder_id'] ?? 0)) {
            $overdueReminder = $row;
            break;
        }
    }
    $check(
        'an overdue pest check keeps its date and linked open task',
        ($overdue['follow_up_on'] ?? '') === '2020-01-01'
            && $overdueReminder !== null
            && ($overdueReminder['kind'] ?? '') === 'pest'
            && ($overdueReminder['due_on'] ?? '') === '2020-01-01'
            && empty($overdueReminder['done']),
        json_encode([$overdue, $overdueReminder]),
    );

    $gatePhoto = $store->createPhoto([
        'entity_type' => 'feature', 'entity_id' => $pasture['id'],
        'caption' => 'Gate hinge', 'data_url' => $pixel, 'thumb_url' => $pixel,
    ]);
    $gate = [
        'id' => 'g-report', 'at' => 0.1, 'width' => 2.4, 'swing' => 'in', 'hinge' => 'left',
        'name' => 'Yard gate', 'notes' => '', 'gate_type' => '', 'hinge_type' => '',
        'lock_type' => '', 'condition' => 'Good', 'condition_log' => [],
        'service_on' => '', 'service_days' => null,
    ];
    $freshPasture = $store->feature((int) $pasture['id']);
    $gateSaved = $store->updateFeature((int) $pasture['id'], [
        'gates' => [$gate], 'base_version' => $freshPasture['version'],
    ]);
    $gateSaved = $store->updateFeature((int) $pasture['id'], [
        'gates' => [[
            ...$gate,
            'condition' => 'Needs repair',
            'notes' => 'Hinge loose',
            'condition_log' => [[
                'on' => '2026-12-29', 'status' => 'Needs repair',
                'note' => 'Hinge loose', 'photo_id' => $gatePhoto['id'],
            ]],
            'service_on' => '2026-12-20', 'service_days' => 30,
        ]],
        'base_version' => $gateSaved['version'],
    ]);
    $savedGate = $gateSaved['gates'][0] ?? [];
    $gateLog = $store->gateHistory((int) $pasture['id'], 'g-report');
    $check(
        'an editable gate report saves condition, notes, photo link and service date',
        ($savedGate['condition'] ?? '') === 'Needs repair'
            && ($savedGate['notes'] ?? '') === 'Hinge loose'
            && (int) ($savedGate['condition_log'][0]['photo_id'] ?? 0) === (int) $gatePhoto['id']
            && ($savedGate['service_on'] ?? '') === '2026-12-20'
            && (int) ($savedGate['service_days'] ?? 0) === 30
            && count($gateLog) >= 2
            && ($gateLog[0]['after']['condition'] ?? '') === 'Needs repair',
        json_encode([$savedGate, $gateLog]),
    );

    $fence = $store->createFeature([
        'name' => 'North fence', 'category' => 'fence', 'geometry_type' => 'line',
        'points' => [[-37.64, 144.74], [-37.64, 144.75]],
    ]);
    $fence = $store->updateFeature((int) $fence['id'], [
        'gates' => [[...$gate, 'id' => 'g-fence', 'name' => 'Lane gate', 'at' => 0.5]],
        'base_version' => $fence['version'],
    ]);
    $fenceGate = $fence['gates'][0] ?? [];
    $check(
        'a fence line and an area both keep gates for map connections',
        ($fence['geometry_type'] ?? '') === 'line'
            && ($fenceGate['id'] ?? '') === 'g-fence'
            && ($fenceGate['name'] ?? '') === 'Lane gate'
            && count($gateSaved['gates'] ?? []) === 1,
        json_encode([$fence, $gateSaved['gates'] ?? []]),
    );
} catch (Throwable $error) {
    $check('the check completes', false, $error->getMessage());
} finally {
    if ($oldUpload === false) {
        putenv('FARM_UPLOAD_DIR');
    } else {
        putenv('FARM_UPLOAD_DIR=' . $oldUpload);
    }
    $removeDir($uploadDir);
    if ($db !== null) {
        $db = null;
    }
    if (isset($server) && $server instanceof PDO && preg_match('/^pasture_gate_pest_check_[a-f0-9]+$/', $tempDb)) {
        $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
        $remaining = $server->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
        $check('the temporary database is dropped', !in_array($tempDb, $remaining, true), $tempDb);
    }
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'GATE PEST STORE ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
