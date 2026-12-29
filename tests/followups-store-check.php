<?php
declare(strict_types=1);

/*
 * Repeatable check for the follow-up store work: water/farm assets, history
 * restore, reminders and file-backed photos.
 * Run: php tests/followups-store-check.php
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
$tempDb = 'pasture_followups_check_' . bin2hex(random_bytes(4));
$uploadDir = sys_get_temp_dir() . '/farm-followups-uploads-' . bin2hex(random_bytes(4));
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

    $water = $store->createFeature([
        'name' => 'House dam',
        'category' => 'water',
        'asset_type' => 'Dam',
        'points' => $square,
    ]);
    $check(
        'a water asset saves its type and category',
        $water['category'] === 'water' && $water['asset_type'] === 'Dam',
        json_encode([$water['category'], $water['asset_type'] ?? null]),
    );

    $updated = $store->updateFeature($water['id'], ['asset_type' => 'Tank']);
    $check('a water asset changes to a water tank', $updated['asset_type'] === 'Water tank', (string) $updated['asset_type']);
    $entry = null;
    foreach ($store->history(20, 'feature', $water['id']) as $row) {
        if ($row['can_restore'] && str_contains($row['summary'], 'asset type')) {
            $entry = $row;
            break;
        }
    }
    $check('the change has a restoreable history entry', $entry !== null);
    if ($entry) {
        $restored = $store->restoreHistory((int) $entry['id']);
        $check(
            'restoring history puts the earlier asset type back',
            ($restored['entity']['asset_type'] ?? '') === 'Dam',
            (string) ($restored['entity']['asset_type'] ?? ''),
        );
    }

    $mains = $store->createFeature([
        'name' => 'Mains water point',
        'category' => 'water',
        'asset_type' => 'Mains water',
        'points' => $square,
    ]);
    $irrigator = $store->createFeature([
        'name' => 'Pivot one',
        'category' => 'irrigator',
        'asset_type' => 'Pivot',
        'points' => $square,
    ]);
    $check(
        'a mains water supply and an irrigator save their types',
        $mains['category'] === 'water' && $mains['asset_type'] === 'Mains water'
            && $irrigator['category'] === 'irrigator' && $irrigator['asset_type'] === 'Pivot',
        json_encode([$mains['asset_type'] ?? null, $irrigator['category'] ?? null, $irrigator['asset_type'] ?? null]),
    );

    $pasture = $store->createFeature(['name' => 'Home paddock', 'category' => 'pasture', 'points' => $square]);
    $animal = $store->createAnimal([
        'eid' => 'CHECK-ANIMAL-1',
        'name' => 'Bess',
        'species' => 'Cattle',
        'health' => 'healthy',
        'area_id' => $pasture['id'],
    ]);
    $store->updateAnimal($animal['id'], ['health' => 'sick', 'base_version' => $animal['version']]);
    $animalEntry = null;
    foreach ($store->history(20, 'animal', $animal['id']) as $row) {
        if ($row['can_restore']) {
            $animalEntry = $row;
            break;
        }
    }
    $check('an animal change has a restoreable history entry', $animalEntry !== null);
    if ($animalEntry) {
        $restoredAnimal = $store->restoreHistory((int) $animalEntry['id']);
        $check(
            'restoring history puts the earlier animal health back',
            ($restoredAnimal['entity']['health'] ?? '') === 'healthy',
            (string) ($restoredAnimal['entity']['health'] ?? ''),
        );
    }

    $waterNow = null;
    foreach ($store->features() as $featureRow) {
        if ($featureRow['id'] === $water['id']) {
            $waterNow = $featureRow;
        }
    }
    $staleFeature = false;
    try {
        $store->updateFeature($water['id'], ['notes' => 'Stale note', 'base_version' => $water['version']]);
    } catch (FarmStoreError $error) {
        $staleFeature = $error->status === 409 && $error->reason === 'stale_version';
    }
    $waterAfterStale = null;
    foreach ($store->features() as $featureRow) {
        if ($featureRow['id'] === $water['id']) {
            $waterAfterStale = $featureRow;
        }
    }
    $check(
        'a stale area edit is refused and keeps the saved shape and gates',
        $staleFeature && $waterNow && $waterAfterStale
            && $waterAfterStale['notes'] === $waterNow['notes']
            && $waterAfterStale['points'] === $waterNow['points']
            && $waterAfterStale['gates'] === $waterNow['gates'],
        json_encode($waterAfterStale),
    );

    $animalNow = null;
    foreach ($store->livestock() as $animalRow) {
        if ($animalRow['id'] === $animal['id']) {
            $animalNow = $animalRow;
        }
    }
    $staleAnimal = false;
    try {
        $store->updateAnimal($animal['id'], ['lat' => -37.7, 'base_version' => $animal['version']]);
    } catch (FarmStoreError $error) {
        $staleAnimal = $error->status === 409 && $error->reason === 'stale_version';
    }
    $animalAfterStale = null;
    foreach ($store->livestock() as $animalRow) {
        if ($animalRow['id'] === $animal['id']) {
            $animalAfterStale = $animalRow;
        }
    }
    $check(
        'a stale animal move is refused and keeps its saved place',
        $staleAnimal && $animalNow && $animalAfterStale && $animalAfterStale['lat'] === $animalNow['lat'],
        json_encode($animalAfterStale),
    );

    $farmRow = $store->farms()[0];
    $farmUpdated = $store->updateFarm($farmRow['id'], ['area_unit' => 'hectares', 'base_version' => $farmRow['version']]);
    $staleFarm = false;
    try {
        $store->updateFarm($farmRow['id'], ['area_unit' => 'sqm', 'base_version' => $farmRow['version']]);
    } catch (FarmStoreError $error) {
        $staleFarm = $error->status === 409 && $error->reason === 'stale_version';
    }
    $farmAfterStale = $store->farms()[0];
    $check(
        'farm settings save and refuse a stale version',
        $farmUpdated['area_unit'] === 'hectares'
            && $farmUpdated['version'] === $farmRow['version'] + 1
            && $staleFarm && $farmAfterStale['area_unit'] === 'hectares',
        json_encode($farmAfterStale),
    );
    $store->updateFarm($farmRow['id'], ['area_unit' => 'acres', 'base_version' => $farmUpdated['version']]);

    $reminder = $store->createReminder([
        'title' => 'Drench ewes',
        'kind' => 'drench',
        'due_on' => '2027-01-05',
        'note' => 'East mob',
    ]);
    $check(
        'a drench reminder is saved',
        $reminder['title'] === 'Drench ewes' && $reminder['kind'] === 'drench'
            && $reminder['due_on'] === '2027-01-05' && $reminder['done'] === false,
        json_encode($reminder),
    );
    $done = $store->updateReminder($reminder['id'], ['done' => true, 'base_version' => $reminder['version']]);
    $check(
        'a reminder can be marked done and saves a new version',
        $done['done'] === true && ($done['version'] ?? 0) === $reminder['version'] + 1,
        json_encode($done),
    );
    $staleReminder = false;
    try {
        $store->updateReminder($reminder['id'], ['done' => false, 'base_version' => $reminder['version']]);
    } catch (FarmStoreError $error) {
        $staleReminder = $error->status === 409 && $error->reason === 'stale_version';
    }
    $check(
        'a stale reminder change is refused and keeps the saved state',
        $staleReminder && $store->reminders()[0]['done'] === true,
        json_encode($store->reminders()[0] ?? null),
    );
    $check('the reminder list has the reminder', count($store->reminders()) === 1);
    $store->deleteReminder($reminder['id']);
    $check('a reminder can be deleted', $store->reminders() === []);
    $badDate = false;
    try {
        $store->createReminder(['title' => 'Bad date', 'due_on' => '2027-02-30']);
    } catch (FarmStoreError $error) {
        $badDate = $error->status === 400;
    }
    $check('a bad reminder date is refused', $badDate);

    $linkedReminder = $store->createReminder([
        'title' => 'Check the dam pump',
        'kind' => 'other',
        'due_on' => '2027-03-01',
        'note' => 'House dam',
        'entity_type' => 'feature',
        'entity_id' => $water['id'],
    ]);
    $check(
        'a reminder can link to an area',
        $linkedReminder['entity_type'] === 'feature' && $linkedReminder['entity_id'] === $water['id'],
        json_encode([$linkedReminder['entity_type'] ?? null, $linkedReminder['entity_id'] ?? null]),
    );
    $linkedDone = $store->updateReminder($linkedReminder['id'], ['done' => true]);
    $check(
        'marking a linked reminder done keeps the link',
        $linkedDone['done'] === true && $linkedDone['entity_type'] === 'feature' && $linkedDone['entity_id'] === $water['id'],
        json_encode([$linkedDone['done'], $linkedDone['entity_type'], $linkedDone['entity_id']]),
    );
    $badLink = false;
    try {
        $store->createReminder(['title' => 'Missing animal', 'entity_type' => 'animal', 'entity_id' => 999999]);
    } catch (FarmStoreError $error) {
        $badLink = $error->status === 400;
    }
    $check('a reminder link must point at an existing item', $badLink);
    $store->deleteReminder($linkedReminder['id']);

    $treatment = $store->createAnimalRecord([
        'animal_id' => $animal['id'],
        'kind' => 'treatment',
        'record_date' => '2026-10-01',
        'note' => 'Foot trim',
    ]);
    $weightRecord = $store->createAnimalRecord([
        'animal_id' => $animal['id'],
        'kind' => 'weight',
        'record_date' => '2026-10-02',
        'weight_kg' => 512.5,
        'note' => 'Autumn weigh',
    ]);
    $animalRecordList = $store->animalRecords($animal['id']);
    $check(
        'animal treatment and weight records save and list newest first',
        $treatment['kind'] === 'treatment' && $treatment['weight_kg'] === null
            && $weightRecord['kind'] === 'weight' && $weightRecord['weight_kg'] === 512.5
            && count($animalRecordList) === 2 && $animalRecordList[0]['id'] === $weightRecord['id']
            && $animalRecordList[1]['id'] === $treatment['id'] && $animalRecordList[1]['note'] === 'Foot trim',
        json_encode($animalRecordList),
    );
    $check(
        'animal records show the animal label',
        $animalRecordList[0]['animal_eid'] === 'CHECK-ANIMAL-1' && $animalRecordList[0]['animal_name'] === 'Bess',
        json_encode([$animalRecordList[0]['animal_eid'] ?? null, $animalRecordList[0]['animal_name'] ?? null]),
    );
    $badWeight = false;
    try {
        $store->createAnimalRecord([
            'animal_id' => $animal['id'],
            'kind' => 'weight',
            'record_date' => '2026-10-03',
            'weight_kg' => 0,
        ]);
    } catch (FarmStoreError $error) {
        $badWeight = $error->status === 400;
    }
    $check('a weight record needs a positive weight', $badWeight);
    $store->deleteAnimalRecord($weightRecord['id']);
    $check('deleting an animal record removes it', count($store->animalRecords($animal['id'])) === 1);

    $pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    $photo = $store->createPhoto([
        'entity_type' => 'feature',
        'entity_id' => $pasture['id'],
        'caption' => 'Water point',
        'data_url' => $pixel,
        'thumb_url' => $pixel,
    ]);
    $file = $store->photos('feature', $pasture['id']);
    $relative = substr((string) $photo['data_url'], strlen('uploads/photos/'));
    $storedFile = $uploadDir . '/photos/' . $relative;
    $row = $db->query("SELECT data_url, thumb_url, file_path FROM `{$prefix}photos` WHERE id = " . (int) $photo['id'])->fetch();
    $check('the photo is stored as a file', str_starts_with((string) $photo['data_url'], 'uploads/photos/') && is_file($storedFile));
    $check(
        'the photo row keeps the path and a small preview, not the full image',
        is_array($row) && $row['data_url'] === $photo['data_url'] && $row['file_path'] === $photo['data_url']
            && str_starts_with((string) $row['thumb_url'], 'data:image/')
            && $file[0]['data_url'] === $photo['data_url'],
        json_encode($row),
    );
    $captionUpdate = $store->updatePhotoCaption($photo['id'], 'Gate photo', ['base_version' => $photo['version']]);
    $stalePhoto = false;
    try {
        $store->updatePhotoCaption($photo['id'], 'Stale caption', ['base_version' => $photo['version']]);
    } catch (FarmStoreError $error) {
        $stalePhoto = $error->status === 409 && $error->reason === 'stale_version';
    }
    $photoRowAfterStale = $store->photos('feature', $pasture['id'])[0] ?? null;
    $check(
        'a photo caption saves and refuses a stale version',
        $captionUpdate['caption'] === 'Gate photo'
            && $captionUpdate['version'] === $photo['version'] + 1
            && $stalePhoto && ($photoRowAfterStale['caption'] ?? '') === 'Gate photo',
        json_encode($photoRowAfterStale),
    );
    $store->deletePhoto($photo['id']);
    $photoRowsLeft = (int) $db->query("SELECT COUNT(*) FROM `{$prefix}photos` WHERE id = " . (int) $photo['id'])->fetchColumn();
    $check(
        'deleting the photo removes the row and file',
        !is_file($storedFile) && $photoRowsLeft === 0 && $store->photos('feature', $pasture['id']) === []
    );

    $gate = ['at' => 0.25, 'width' => 4.5, 'swing' => 'out', 'hinge' => 'right'];
    $store->updateFeature((int) $water['id'], ['gates' => [$gate]]);
    $waterGate = $store->feature((int) $water['id'])['gates'][0] ?? [];
    $crop = $store->createFeature([
        'name' => 'North crop',
        'category' => 'crop',
        'crop_type' => 'Barley',
        'planted_on' => '2026-09-01',
        'harvest_on' => '2027-01-15',
        'irrigation_type' => 'Drip',
        'water_supply_type' => 'Mains water',
        'points' => $square,
    ]);
    $check(
        'an area saves its irrigation and water supply type',
        $crop['irrigation_type'] === 'Drip' && $crop['water_supply_type'] === 'Mains water',
        json_encode([$crop['irrigation_type'] ?? null, $crop['water_supply_type'] ?? null]),
    );
    $store->updateFeature((int) $crop['id'], ['gates' => [$gate]]);
    $cropGate = $store->feature((int) $crop['id'])['gates'][0] ?? [];
    $check(
        'saved gates get a stable id in their stored copy',
        preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/', (string) ($waterGate['id'] ?? '')) === 1
            && preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/', (string) ($cropGate['id'] ?? '')) === 1
            && array_diff_key($waterGate, ['id' => true]) === $gate
            && array_diff_key($cropGate, ['id' => true]) === $gate,
        json_encode([$waterGate, $cropGate]),
    );
    $backupReminder = $store->createReminder([
        'title' => 'Check water trough',
        'kind' => 'other',
        'due_on' => '2027-02-10',
        'note' => 'North gate',
        'done' => true,
        'entity_type' => 'feature',
        'entity_id' => $crop['id'],
    ]);
    $backup = $store->backup();
    $backupWater = null;
    $backupCrop = null;
    $backupMains = null;
    $backupIrrigator = null;
    foreach ($backup['features'] ?? [] as $feature) {
        if (($feature['name'] ?? '') === 'House dam') {
            $backupWater = $feature;
        }
        if (($feature['name'] ?? '') === 'North crop') {
            $backupCrop = $feature;
        }
        if (($feature['name'] ?? '') === 'Mains water point') {
            $backupMains = $feature;
        }
        if (($feature['name'] ?? '') === 'Pivot one') {
            $backupIrrigator = $feature;
        }
    }
    $backupReminders = array_values(array_filter(
        $backup['reminders'] ?? [],
        static fn (array $item): bool => ($item['title'] ?? '') === 'Check water trough',
    ));
    $check(
        'a backup keeps asset type, crop dates, gates and reminders',
        is_array($backupWater) && ($backupWater['asset_type'] ?? '') === 'Dam'
            && ($backupWater['gates'][0] ?? null) === $waterGate
            && is_array($backupMains) && ($backupMains['asset_type'] ?? '') === 'Mains water'
            && is_array($backupIrrigator) && ($backupIrrigator['category'] ?? '') === 'irrigator'
            && ($backupIrrigator['asset_type'] ?? '') === 'Pivot'
            && is_array($backupCrop) && ($backupCrop['planted_on'] ?? '') === '2026-09-01'
            && ($backupCrop['harvest_on'] ?? '') === '2027-01-15'
            && ($backupCrop['irrigation_type'] ?? '') === 'Drip'
            && ($backupCrop['water_supply_type'] ?? '') === 'Mains water'
            && ($backupCrop['gates'][0] ?? null) === $cropGate
            && count($backupReminders) === 1 && $backupReminders[0]['done'] === true
            && $backupReminders[0]['kind'] === 'other' && $backupReminders[0]['due_on'] === '2027-02-10'
            && $backupReminders[0]['note'] === 'North gate'
            && $backupReminders[0]['entity_type'] === 'feature'
            && $backupReminders[0]['entity_ref'] === 'North crop',
        json_encode([$backupWater, $backupCrop, $backupReminders]),
    );
    $backupAnimalRecords = array_values(array_filter(
        $backup['animal_records'] ?? [],
        static fn (array $item): bool => ($item['animal_eid'] ?? '') === 'CHECK-ANIMAL-1',
    ));
    $check(
        'a backup keeps animal treatment records',
        count($backupAnimalRecords) === 1 && $backupAnimalRecords[0]['kind'] === 'treatment'
            && $backupAnimalRecords[0]['note'] === 'Foot trim' && $backupAnimalRecords[0]['record_date'] === '2026-10-01',
        json_encode($backupAnimalRecords),
    );

    $store->updateFeature((int) $water['id'], ['asset_type' => 'Tank', 'gates' => []]);
    $store->updateFeature((int) $crop['id'], [
        'planted_on' => null,
        'harvest_on' => null,
        'irrigation_type' => '',
        'water_supply_type' => '',
        'gates' => [],
    ]);
    $store->deleteReminder((int) $backupReminder['id']);
    $store->restoreBackup($backup);
    $restoredWater = null;
    $restoredCrop = null;
    $restoredMains = null;
    $restoredIrrigator = null;
    foreach ($store->features() as $feature) {
        if ($feature['name'] === 'House dam') {
            $restoredWater = $feature;
        }
        if ($feature['name'] === 'North crop') {
            $restoredCrop = $feature;
        }
        if ($feature['name'] === 'Mains water point') {
            $restoredMains = $feature;
        }
        if ($feature['name'] === 'Pivot one') {
            $restoredIrrigator = $feature;
        }
    }
    $restoredReminders = array_values(array_filter(
        $store->reminders(),
        static fn (array $item): bool => $item['title'] === 'Check water trough',
    ));
    $check(
        'restoring a backup puts asset type, crop dates, gates and reminders back',
        is_array($restoredWater) && $restoredWater['asset_type'] === 'Dam' && $restoredWater['gates'] === [$waterGate]
            && is_array($restoredMains) && $restoredMains['asset_type'] === 'Mains water'
            && is_array($restoredIrrigator) && $restoredIrrigator['asset_type'] === 'Pivot'
            && is_array($restoredCrop) && $restoredCrop['crop_type'] === 'Barley'
            && $restoredCrop['planted_on'] === '2026-09-01' && $restoredCrop['harvest_on'] === '2027-01-15'
            && $restoredCrop['irrigation_type'] === 'Drip' && $restoredCrop['water_supply_type'] === 'Mains water'
            && $restoredCrop['gates'] === [$cropGate]
            && count($restoredReminders) === 1 && $restoredReminders[0]['done'] === true
            && $restoredReminders[0]['kind'] === 'other' && $restoredReminders[0]['due_on'] === '2027-02-10'
            && $restoredReminders[0]['note'] === 'North gate'
            && $restoredReminders[0]['entity_type'] === 'feature'
            && $restoredReminders[0]['entity_id'] === $restoredCrop['id'],
        json_encode([$restoredWater, $restoredCrop, $restoredReminders]),
    );
    $restoredBess = null;
    foreach ($store->livestock() as $animalRow) {
        if ($animalRow['eid'] === 'CHECK-ANIMAL-1') {
            $restoredBess = $animalRow;
        }
    }
    $restoredAnimalRecords = $restoredBess ? $store->animalRecords((int) $restoredBess['id']) : [];
    $check(
        'restoring a backup moves animal records to the restored animal',
        is_array($restoredBess) && count($restoredAnimalRecords) === 1
            && $restoredAnimalRecords[0]['animal_id'] === $restoredBess['id']
            && $restoredAnimalRecords[0]['note'] === 'Foot trim'
            && $restoredAnimalRecords[0]['record_date'] === '2026-10-01',
        json_encode([$restoredBess, $restoredAnimalRecords]),
    );
    $check(
        'restoring a backup replaces the reminder list',
        count($store->reminders()) === 1,
        json_encode($store->reminders()),
    );

    $repeat = $store->createReminder([
        'title' => 'Repeat drench',
        'kind' => 'drench',
        'due_on' => '2026-12-20',
        'repeat_days' => 14,
    ]);
    $advanced = $store->updateReminder((int) $repeat['id'], ['done' => true]);
    $check(
        'a repeating reminder moves to its next due date when done',
        $repeat['repeat_days'] === 14 && $advanced['done'] === false && $advanced['due_on'] === '2027-01-03',
        json_encode($advanced),
    );
    $badRepeat = false;
    try {
        $store->createReminder(['title' => 'Bad repeat', 'repeat_days' => 99999]);
    } catch (FarmStoreError $error) {
        $badRepeat = $error->status === 400;
    }
    $check('a bad repeat interval is refused', $badRepeat);
    $store->deleteReminder((int) $repeat['id']);

    $bulkAnimal = $store->createAnimal(['eid' => 'CHECK-BULK-1', 'name' => 'Bulk ewe', 'species' => 'Sheep']);
    $bulk = $store->createAnimalRecords([
        'animal_ids' => [$restoredBess['id'], $bulkAnimal['id']],
        'kind' => 'treatment',
        'record_date' => '2026-11-20',
        'note' => 'Bulk drench',
    ]);
    $bulkRecords = $store->animalRecords((int) $bulkAnimal['id']);
    $check(
        'a bulk treatment adds one record to every chosen animal',
        $bulk['count'] === 2 && count($bulk['records']) === 2
            && count($bulkRecords) === 1 && $bulkRecords[0]['note'] === 'Bulk drench',
        json_encode($bulk),
    );
    $batchId = (string) ($bulk['batch_id'] ?? '');
    $batchRows = array_values(array_filter($store->history(100), static fn (array $row): bool =>
        $row['batch_id'] === $batchId));
    $batchRestored = $batchId !== '' && count($batchRows) === 2 ? $store->restoreHistoryBatch($batchId) : [];
    $afterBatchUndo = $store->animalRecords((int) $bulkAnimal['id']);
    $check(
        'a bulk treatment shares one batch and the whole batch can be restored',
        $batchId !== '' && count($batchRows) === 2
            && count(array_filter($batchRows, static fn (array $row): bool => ($row['batch_restorable'] ?? false) === true)) === 2
            && ($batchRestored['restored'] ?? 0) === 2 && count($afterBatchUndo) === 0,
        json_encode(['batch' => $batchId, 'rows' => count($batchRows), 'result' => $batchRestored, 'left' => count($afterBatchUndo)]),
    );

    $waterRecord = $store->createRecord([
        'feature_id' => $restoredWater['id'], 'kind' => 'water', 'record_date' => '2026-11-21', 'note' => 'Checked pump',
    ]);
    $irrigationRecord = $store->createRecord([
        'feature_id' => $restoredCrop['id'], 'kind' => 'irrigation', 'record_date' => '2026-11-22', 'note' => 'Flushed drip line',
    ]);
    $check(
        'water and irrigation maintenance records save',
        $waterRecord['kind'] === 'water' && $irrigationRecord['kind'] === 'irrigation',
        json_encode([$waterRecord, $irrigationRecord]),
    );

    $areasCsv = $store->exportCsv('areas');
    $animalsCsv = $store->exportCsv('animals');
    $recordsCsv = $store->exportCsv('records');
    $remindersCsv = $store->exportCsv('reminders');
    $check(
        'CSV export gives headers and rows for areas, animals, records and reminders',
        str_contains($areasCsv['csv'], "name,category,geometry_type") && str_contains($areasCsv['csv'], 'House dam')
            && str_contains($animalsCsv['csv'], "eid,name,species") && str_contains($animalsCsv['csv'], 'CHECK-BULK-1')
            && str_contains($recordsCsv['csv'], "feature_name,kind,record_date,note") && str_contains($recordsCsv['csv'], 'Flushed drip line')
            && str_contains($remindersCsv['csv'], "title,kind,due_on,repeat_days") && str_contains($remindersCsv['csv'], 'Check water trough'),
        substr($areasCsv['csv'], 0, 80) . ' / ' . substr($remindersCsv['csv'], 0, 80),
    );

    $imported = $store->importRows([
        'features' => [[
            'name' => 'CSV paddock',
            'category' => 'pasture',
            'points' => json_encode($square),
            'notes' => 'Imported, with comma',
        ]],
        'animals' => [
            ['eid' => 'CSV-ANIMAL-1', 'name' => 'Csv cow', 'area_name' => 'CSV paddock', 'health' => 'watch'],
            ['eid' => 'CHECK-ANIMAL-1', 'name' => 'Duplicate'],
        ],
    ]);
    $importedArea = null;
    foreach ($store->features() as $featureRow) {
        if ($featureRow['name'] === 'CSV paddock') {
            $importedArea = $featureRow;
        }
    }
    $importedAnimal = null;
    foreach ($store->livestock() as $animalRow) {
        if ($animalRow['eid'] === 'CSV-ANIMAL-1') {
            $importedAnimal = $animalRow;
        }
    }
    $check(
        'CSV import adds areas and animals and skips a duplicate eID',
        $imported['features'] === 1 && $imported['animals'] === 1 && count($imported['errors']) === 1
            && is_array($importedArea) && is_array($importedAnimal)
            && $importedAnimal['area_id'] === $importedArea['id'],
        json_encode($imported),
    );

    $specialNote = "Line one\nLine \"two\", end";
    $specialImport = $store->importRows([
        'features' => [[
            'name' => 'CSV gate paddock',
            'category' => 'pasture',
            'points' => json_encode($square),
            'gates' => json_encode([$gate]),
            'notes' => $specialNote,
        ]],
    ]);
    $specialFeature = null;
    foreach ($store->features() as $featureRow) {
        if ($featureRow['name'] === 'CSV gate paddock') {
            $specialFeature = $featureRow;
        }
    }
    $specialGates = is_array($specialFeature) ? ($specialFeature['gates'] ?? []) : [];
    $specialGate = is_array($specialGates) ? ($specialGates[0] ?? []) : [];
    $specialCsv = $store->exportCsv('areas');
    $check(
        'CSV import keeps quotes, newlines and gates with an id, and CSV export quotes them',
        $specialImport['features'] === 1 && is_array($specialFeature)
            && $specialFeature['notes'] === $specialNote && count($specialGates) === 1
            && preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/', (string) ($specialGate['id'] ?? '')) === 1
            && array_diff_key($specialGate, ['id' => true]) === $gate
            && $specialFeature['points'] === $square
            && str_contains($specialCsv['csv'], "\"Line one\nLine \"\"two\"\", end\"")
            && str_contains($specialCsv['csv'], (string) $specialGate['id']),
        json_encode($specialImport),
    );
    $badImport = $store->importRows([
        'features' => [['name' => '', 'points' => $square]],
        'animals' => [['eid' => 'CSV-BAD-W', 'name' => 'Bad weight', 'weight_kg' => 'abc']],
    ]);
    $check(
        'CSV import skips a blank area name and a bad weight',
        $badImport['features'] === 0 && $badImport['animals'] === 0 && count($badImport['errors']) === 2,
        json_encode($badImport),
    );
    $manyBad = [];
    for ($i = 0; $i < 55; $i++) {
        $manyBad[] = ['eid' => '', 'name' => 'Blank ' . $i];
    }
    $manyImport = $store->importRows(['animals' => $manyBad]);
    $check(
        'CSV import reports every skipped row',
        $manyImport['animals'] === 0 && count($manyImport['errors']) === 55,
        (string) count($manyImport['errors']),
    );

    $roundTrip = $store->importRows([
        'records' => [
            ['feature_name' => 'CSV paddock', 'kind' => 'spray', 'record_date' => '2026-10-01', 'note' => 'Round trip spray'],
            ['feature_name' => 'Missing area', 'kind' => 'spray', 'record_date' => '2026-10-01', 'note' => 'Nope'],
        ],
        'animal_records' => [
            ['animal_eid' => 'CSV-ANIMAL-1', 'kind' => 'weight', 'record_date' => '2026-10-02', 'weight_kg' => '412.5', 'note' => ''],
        ],
        'reminders' => [
            ['title' => 'Round trip reminder', 'kind' => 'dose', 'due_on' => '2026-12-30', 'repeat_days' => '14', 'note' => 'Check', 'entity_type' => 'feature', 'entity_ref' => 'CSV paddock', 'done' => '0'],
            ['title' => '', 'kind' => 'other'],
        ],
    ]);
    $roundTripRecord = null;
    foreach ($store->records() as $recordRow) {
        if ($recordRow['note'] === 'Round trip spray') {
            $roundTripRecord = $recordRow;
        }
    }
    $roundTripAnimalRecord = null;
    foreach ($store->animalRecords() as $animalRecordRow) {
        if ($animalRecordRow['animal_eid'] === 'CSV-ANIMAL-1' && $animalRecordRow['kind'] === 'weight') {
            $roundTripAnimalRecord = $animalRecordRow;
        }
    }
    $roundTripReminder = null;
    foreach ($store->reminders() as $reminderRow) {
        if ($reminderRow['title'] === 'Round trip reminder') {
            $roundTripReminder = $reminderRow;
        }
    }
    $animalRecordsCsv = $store->exportCsv('animal-records');
    $check(
        'CSV import adds area records, animal records and reminders by name and eID',
        $roundTrip['records'] === 1 && $roundTrip['animal_records'] === 1 && $roundTrip['reminders'] === 1
            && count($roundTrip['errors']) === 2
            && is_array($roundTripRecord) && $roundTripRecord['feature_id'] === $importedArea['id']
            && is_array($roundTripAnimalRecord) && (float) $roundTripAnimalRecord['weight_kg'] === 412.5
            && is_array($roundTripReminder) && $roundTripReminder['entity_type'] === 'feature'
            && $roundTripReminder['entity_id'] === $importedArea['id'] && $roundTripReminder['repeat_days'] === 14
            && str_contains($animalRecordsCsv['csv'], 'CSV-ANIMAL-1') && str_contains($animalRecordsCsv['csv'], '412.5'),
        json_encode($roundTrip),
    );

    $calendarReminder = $store->createReminder([
        'title' => 'Calendar, drench; check', 'kind' => 'dose', 'due_on' => '2026-12-28',
        'repeat_days' => 7, 'note' => "Line one\nLine two", 'done' => false,
    ]);
    $store->createReminder([
        'title' => 'Done calendar item', 'kind' => 'other', 'due_on' => '2026-12-29', 'done' => true,
    ]);
    $calendar = $store->exportIcs();
    $check(
        'calendar export makes a dated VEVENT with escaped text and repeat rule',
        str_ends_with($calendar['filename'], '.ics')
            && str_contains($calendar['ics'], "BEGIN:VCALENDAR")
            && str_contains($calendar['ics'], "UID:reminder-{$calendarReminder['id']}@farm-map-editor")
            && str_contains($calendar['ics'], 'DTSTART;VALUE=DATE:20261228')
            && str_contains($calendar['ics'], 'SUMMARY:Calendar\\, drench\\; check')
            && str_contains($calendar['ics'], 'DESCRIPTION:Line one Line two')
            && str_contains($calendar['ics'], 'RRULE:FREQ=DAILY;INTERVAL=7')
            && !str_contains($calendar['ics'], 'Done calendar item'),
        substr($calendar['ics'], 0, 400),
    );

    $staleConflict = null;
    try {
        $store->updateFeature($importedArea['id'], ['notes' => 'Stale write', 'base_version' => 999999]);
    } catch (FarmStoreError $error) {
        $staleConflict = $error;
    }
    $check(
        'a stale write reports the current server copy for comparison',
        $staleConflict instanceof FarmStoreError && $staleConflict->reason === 'stale_version'
            && ($staleConflict->details['current']['name'] ?? '') === 'CSV paddock',
        json_encode($staleConflict?->details),
    );

    $savedViews = [[
        'id' => 'view-check-1', 'name' => 'North gate', 'lat' => -37.65, 'lng' => 144.75, 'zoom' => 16,
    ]];
    $store->updateFarm($store->farmId(), ['saved_views' => $savedViews]);
    $farmWithViews = null;
    foreach ($store->farms() as $farmRow) {
        if ($farmRow['id'] === $store->farmId()) {
            $farmWithViews = $farmRow;
        }
    }
    $badView = false;
    try {
        $store->updateFarm($store->farmId(), ['saved_views' => [['name' => 'Bad', 'lat' => 99, 'lng' => 0, 'zoom' => 12]]]);
    } catch (FarmStoreError $error) {
        $badView = $error->status === 400;
    }
    $check(
        'saved map views save on the farm and reject a bad position',
        is_array($farmWithViews) && count($farmWithViews['saved_views']) === 1
            && $farmWithViews['saved_views'][0]['name'] === 'North gate'
            && (float) $farmWithViews['saved_views'][0]['lat'] === -37.65
            && (float) $farmWithViews['saved_views'][0]['zoom'] === 16.0 && $badView,
        json_encode($farmWithViews['saved_views'] ?? null),
    );

    $longViews = [];
    for ($i = 0; $i < 20; $i += 1) {
        $longViews[] = [
            'id' => 'view-unicode-' . $i,
            'name' => str_repeat('田', 58) . str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
            'lat' => -37.65,
            'lng' => 144.75,
            'zoom' => 16,
        ];
    }
    $store->updateFarm($store->farmId(), ['saved_views' => $longViews]);
    $unicodeFarm = null;
    foreach ($store->farms() as $farmRow) {
        if ($farmRow['id'] === $store->farmId()) {
            $unicodeFarm = $farmRow;
        }
    }
    $unicodeViews = is_array($unicodeFarm['saved_views'] ?? null) ? $unicodeFarm['saved_views'] : [];
    $check(
        'saved map views keep 20 long Unicode names',
        count($unicodeViews) === 20
            && ($unicodeViews[19]['name'] ?? '') === $longViews[19]['name']
            && mb_strlen((string) ($unicodeViews[19]['name'] ?? '')) === 60,
        json_encode(['count' => count($unicodeViews), 'name' => mb_substr((string) ($unicodeViews[19]['name'] ?? ''), 0, 4)]),
    );

    $checkDestinations = static function () use ($store): array {
        foreach ($store->farms() as $farmRow) {
            if ($farmRow['id'] === $store->farmId()) {
                return is_array($farmRow['movement_destinations'] ?? null) ? $farmRow['movement_destinations'] : [];
            }
        }
        return [];
    };
    $store->updateFarm($store->farmId(), [
        'pic' => '3AB12345', 'abn' => '12 345 678 901',
        'movement_destinations' => [
            ['name' => ' Bendigo sale yard ', 'kind' => 'sale_yard', 'pic' => '3BEN123', 'contact' => '03 1234'],
            'Bendigo Sale Yard', '', 'Shepparton abattoir',
        ],
    ]);
    $destinationEntries = $checkDestinations();
    $badDestinationLong = false;
    try {
        $store->updateFarm($store->farmId(), ['movement_destinations' => [str_repeat('a', 81)]]);
    } catch (FarmStoreError $error) {
        $badDestinationLong = $error->status === 400;
    }
    $badDestinationType = false;
    try {
        $store->updateFarm($store->farmId(), ['movement_destinations' => 'Bendigo sale yard']);
    } catch (FarmStoreError $error) {
        $badDestinationType = $error->status === 400;
    }
    $badDestinationKind = false;
    try {
        $store->updateFarm($store->farmId(), ['movement_destinations' => [['name' => 'Bad', 'kind' => 'shop']]]);
    } catch (FarmStoreError $error) {
        $badDestinationKind = $error->status === 400;
    }
    $badDestinationCount = false;
    try {
        $store->updateFarm($store->farmId(), ['movement_destinations' => array_map(static fn (int $i): string => 'Place ' . $i, range(1, 41))]);
    } catch (FarmStoreError $error) {
        $badDestinationCount = $error->status === 400;
    }
    $store->updateFarm($store->farmId(), ['name' => 'Follow-up farm']);
    $savedFarmDetails = null;
    foreach ($store->farms() as $farmRow) {
        if ($farmRow['id'] === $store->farmId()) {
            $savedFarmDetails = $farmRow;
        }
    }
    $check(
        'movement destinations keep details, accept old names and stay through other farm updates',
        $destinationEntries === [
            ['name' => 'Bendigo sale yard', 'kind' => 'sale_yard', 'pic' => '3BEN123', 'contact' => '03 1234'],
            ['name' => 'Shepparton abattoir', 'kind' => '', 'pic' => '', 'contact' => ''],
        ]
            && $checkDestinations() === $destinationEntries
            && ($savedFarmDetails['pic'] ?? '') === '3AB12345' && ($savedFarmDetails['abn'] ?? '') === '12 345 678 901'
            && $badDestinationLong && $badDestinationType && $badDestinationKind && $badDestinationCount,
        json_encode([$destinationEntries, $savedFarmDetails['pic'] ?? null, $badDestinationLong, $badDestinationType, $badDestinationKind, $badDestinationCount]),
    );

    $store->createFeature([
        'name' => 'Geo export fence', 'category' => 'fence',
        'points' => [[-37.64, 144.74], [-37.64, 144.75]],
    ]);
    $geoJson = $store->exportGeoJson();
    $geoPolygon = null;
    $geoLine = null;
    foreach ($geoJson['features'] as $featureItem) {
        if (($featureItem['properties']['name'] ?? '') === 'Home paddock') {
            $geoPolygon = $featureItem;
        }
        if (($featureItem['geometry']['type'] ?? '') === 'LineString') {
            $geoLine = $featureItem;
        }
    }
    $geoRing = $geoPolygon['geometry']['coordinates'][0] ?? [];
    $check(
        'GeoJSON export saves areas, fences, gates and closed rings',
        ($geoJson['type'] ?? '') === 'FeatureCollection' && is_array($geoPolygon) && is_array($geoLine)
            && count($geoRing) === 5 && $geoRing[0] === $geoRing[4]
            && abs($geoRing[0][0] - 144.75) < 1e-9 && abs($geoRing[0][1] + 37.65) < 1e-9,
        json_encode(['type' => $geoJson['type'] ?? null, 'ring' => count($geoRing)]),
    );

    $previewBefore = count($store->features());
    $geoPreview = $store->previewGeoJson([
        'type' => 'FeatureCollection',
        'features' => [
            [
                'type' => 'Feature',
                'geometry' => ['type' => 'Polygon', 'coordinates' => [[
                    [144.70, -37.60], [144.701, -37.60], [144.701, -37.601], [144.70, -37.60],
                ]]],
                'properties' => ['name' => 'Geo preview only', 'category' => 'crop'],
            ],
            [
                'type' => 'Feature',
                'geometry' => ['type' => 'Point', 'coordinates' => [144.70, -37.60]],
                'properties' => ['name' => 'Bad preview point'],
            ],
        ],
    ]);
    $check(
        'GeoJSON preview lists valid and bad features without adding rows',
        $geoPreview['total'] === 2 && $geoPreview['features'] === 1 && $geoPreview['skipped'] === 1
            && ($geoPreview['items'][0]['valid'] ?? false) === true
            && ($geoPreview['items'][1]['valid'] ?? true) === false
            && count($store->features()) === $previewBefore,
        json_encode($geoPreview),
    );

    $beforeGeoImport = count($store->features());
    $geoImport = $store->importGeoJson([
        'type' => 'FeatureCollection',
        'features' => [
            [
                'type' => 'Feature',
                'geometry' => ['type' => 'Polygon', 'coordinates' => [[
                    [144.70, -37.60], [144.701, -37.60], [144.701, -37.601], [144.70, -37.60],
                ]]],
                'properties' => [
                    'name' => 'Geo crop block', 'category' => 'crop', 'crop_type' => 'Oats',
                    'gates' => [['at' => 0.5, 'width' => 3, 'swing' => 'in', 'hinge' => 'left']],
                ],
            ],
            [
                'type' => 'Feature',
                'geometry' => ['type' => 'LineString', 'coordinates' => [[144.70, -37.60], [144.71, -37.60]]],
                'properties' => ['name' => 'Geo fence'],
            ],
            [
                'type' => 'Feature',
                'geometry' => ['type' => 'Point', 'coordinates' => [144.70, -37.60]],
                'properties' => ['name' => 'Bad point'],
            ],
        ],
    ]);
    $geoArea = null;
    $geoNewFence = null;
    foreach ($store->features() as $featureRow) {
        if ($featureRow['name'] === 'Geo crop block') {
            $geoArea = $featureRow;
        }
        if ($featureRow['name'] === 'Geo fence') {
            $geoNewFence = $featureRow;
        }
    }
    $check(
        'GeoJSON import adds areas and fences and skips a bad geometry',
        $geoImport['features'] === 2 && $geoImport['skipped'] === 1
            && count($store->features()) === $beforeGeoImport + 2
            && is_array($geoArea) && $geoArea['category'] === 'crop' && $geoArea['crop_type'] === 'Oats'
            && count($geoArea['points']) === 3 && count($geoArea['gates']) === 1
            && is_array($geoNewFence) && $geoNewFence['geometry_type'] === 'line' && $geoNewFence['category'] === 'fence',
        json_encode($geoImport),
    );
    $geoUndo = $store->undoGeoJsonImport((int) ($geoImport['import_id'] ?? 0));
    $remainingGeo = array_values(array_filter(
        $store->features(),
        static fn (array $featureRow): bool => in_array($featureRow['name'], ['Geo crop block', 'Geo fence'], true),
    ));
    $check(
        'undoing a GeoJSON import moves its features to the bin',
        ($geoImport['import_id'] ?? 0) > 0 && count($geoImport['feature_ids'] ?? []) === 2
            && ($geoUndo['features'] ?? 0) === 2 && $remainingGeo === [],
        json_encode($geoUndo),
    );

    $historyFeature = $store->createFeature([
        'name' => 'History check paddock',
        'category' => 'pasture',
        'points' => $square,
    ]);
    $historyRecord = $store->createRecord([
        'feature_id' => $historyFeature['id'],
        'kind' => 'grazing',
        'record_date' => '2026-11-25',
        'note' => 'History check record',
    ]);
    $recordHistory = $store->history(20, 'record', $historyFeature['id']);
    $check(
        'area record history filters by the linked area',
        count($recordHistory) === 1 && $recordHistory[0]['id'] > 0
            && $recordHistory[0]['target_type'] === 'feature'
            && $recordHistory[0]['target_id'] === $historyFeature['id']
            && str_contains($recordHistory[0]['summary'], 'History check paddock'),
        json_encode($recordHistory),
    );
    $store->setActor('Alice');
    $store->updateFeature($historyFeature['id'], ['notes' => 'Alice note']);
    $store->setActor('Bob');
    $store->updateFeature($historyFeature['id'], ['notes' => 'Bob note']);
    $aliceRows = $store->history(50, 'feature', $historyFeature['id'], null, null, 'Alice');
    $bobRows = $store->history(50, 'feature', $historyFeature['id'], null, null, 'Bob');
    $check(
        'history stores the actor and filters by user',
        count($aliceRows) === 1 && ($aliceRows[0]['actor'] ?? '') === 'Alice'
            && count($bobRows) === 1 && ($bobRows[0]['actor'] ?? '') === 'Bob'
            && $store->historyActors() === ['Alice', 'Bob'],
        json_encode($store->historyActors()),
    );
    $topRow = $store->history(1, 'feature', $historyFeature['id'])[0] ?? null;
    $olderRow = $topRow
        ? ($store->history(1, 'feature', $historyFeature['id'], null, null, null, (int) $topRow['id'])[0] ?? null)
        : null;
    $check(
        'history paging returns rows older than the cursor',
        is_array($topRow) && is_array($olderRow) && $olderRow['id'] < $topRow['id'],
        json_encode([$topRow['id'] ?? null, $olderRow['id'] ?? null]),
    );
    $historyCsv = $store->exportHistoryCsv('feature', $historyFeature['id'], null, null, 'Bob');
    $check(
        'history CSV export uses the filters and names the user column',
        str_starts_with($historyCsv['filename'], 'farm-history-')
            && str_contains($historyCsv['csv'], "date,type,action,summary,user")
            && str_contains($historyCsv['csv'], 'Changed notes.')
            && str_contains($historyCsv['csv'], ',Bob'),
        substr($historyCsv['csv'], 0, 180),
    );
    $aliceEntry = $aliceRows[0] ?? null;
    $previewOk = false;
    $undoRestoreOk = false;
    if (is_array($aliceEntry)) {
        $preview = $store->historyPreview((int) $aliceEntry['id']);
        $previewOk = ($preview['can_restore'] ?? false) === true
            && ($preview['changes'][0]['label'] ?? '') === 'Notes'
            && ($preview['changes'][0]['from'] ?? '') === 'Bob note';
        $store->setActor('Alice');
        $restored = $store->restoreHistory((int) $aliceEntry['id']);
        $undoId = (int) ($restored['undo_entry_id'] ?? 0);
        $afterRestore = $store->feature($historyFeature['id']);
        $undoRestore = $undoId > 0 ? $store->restoreHistory($undoId) : [];
        $afterUndo = $store->feature($historyFeature['id']);
        $undoRestoreOk = $undoId > 0 && ($afterRestore['notes'] ?? null) === ''
            && ($undoRestore['entity']['notes'] ?? null) === 'Bob note'
            && ($afterUndo['notes'] ?? null) === 'Bob note';
    }
    $check(
        'history preview shows the change and a restore can be undone',
        $previewOk && $undoRestoreOk,
        json_encode(['preview' => $previewOk, 'undo' => $undoRestoreOk]),
    );
    $store->setActor('');

    $historyToday = $store->history(1)[0]['created_at'] ?? '';
    $historyDay = $historyToday !== '' ? substr($historyToday, 0, 10) : '';
    $historyBadDate = false;
    try {
        $store->history(10, null, null, '2026-02-30', null);
    } catch (FarmStoreError $error) {
        $historyBadDate = $error->status === 400;
    }
    $check(
        'farm history filters by date and refuses a bad date',
        $historyDay !== '' && count($store->history(100, null, null, $historyDay, $historyDay)) > 0
            && count($store->history(100, null, null, '2000-01-01', '2000-01-02')) === 0
            && $historyBadDate,
        $historyDay,
    );

    /* -------------------- extended history restore types -------------------- */
    $farmBeforeRestore = null;
    foreach ($store->farms() as $row) {
        if ($row['id'] === $store->farmId()) {
            $farmBeforeRestore = $row;
        }
    }
    $oldUnit = $farmBeforeRestore['area_unit'] ?? 'acres';
    $newUnit = $oldUnit === 'acres' ? 'hectares' : 'acres';
    $store->updateFarm($store->farmId(), ['area_unit' => $newUnit, 'base_version' => $farmBeforeRestore['version'] ?? null]);
    $farmEntry = null;
    foreach ($store->history(20, 'farm') as $row) {
        if ($row['can_restore'] && $row['action'] === 'update') {
            $farmEntry = $row;
            break;
        }
    }
    $farmPreview = $farmEntry ? $store->historyPreview((int) $farmEntry['id']) : [];
    $farmRestoredOk = false;
    if ($farmEntry && ($farmPreview['can_restore'] ?? false)) {
        $restoredFarm = $store->restoreHistory((int) $farmEntry['id']);
        $farmRestoredOk = ($restoredFarm['entity']['area_unit'] ?? '') === $oldUnit;
    }
    $check(
        'farm settings preview and restore put the earlier unit back',
        $farmEntry !== null && ($farmPreview['can_restore'] ?? false) && $farmRestoredOk,
        json_encode(['entry' => $farmEntry['id'] ?? null, 'preview' => $farmPreview['changes'] ?? []]),
    );

    $restoreReminder = $store->createReminder([
        'title' => 'Restore reminder', 'kind' => 'dose', 'due_on' => '2027-04-01', 'note' => 'Before note',
    ]);
    $store->updateReminder((int) $restoreReminder['id'], ['note' => 'After note', 'base_version' => $restoreReminder['version']]);
    $reminderEntry = null;
    foreach ($store->history(20, 'reminder', (int) $restoreReminder['id']) as $row) {
        if ($row['can_restore'] && $row['action'] === 'update') {
            $reminderEntry = $row;
            break;
        }
    }
    $reminderRestored = $reminderEntry ? $store->restoreHistory((int) $reminderEntry['id']) : [];
    $check(
        'reminder history preview and restore put the earlier note back',
        $reminderEntry !== null && ($reminderRestored['entity']['note'] ?? '') === 'Before note'
            && count($store->history(5, 'reminder', (int) $restoreReminder['id'])) > 0,
        json_encode($reminderRestored),
    );
    $store->deleteReminder((int) $restoreReminder['id']);
    $reminderDeleteEntry = null;
    foreach ($store->history(20, 'reminder', (int) $restoreReminder['id']) as $row) {
        if ($row['can_restore'] && $row['action'] === 'delete') {
            $reminderDeleteEntry = $row;
            break;
        }
    }
    $deletedReminderRestored = $reminderDeleteEntry ? $store->restoreHistory((int) $reminderDeleteEntry['id']) : [];
    $check(
        'deleted reminder history restore puts the reminder back',
        $reminderDeleteEntry !== null && ($deletedReminderRestored['entity']['title'] ?? '') === 'Restore reminder',
        json_encode($deletedReminderRestored),
    );

    $restoreRecord = $store->createRecord([
        'feature_id' => $historyFeature['id'], 'kind' => 'other', 'record_date' => '2026-12-01', 'note' => 'Restore record note',
    ]);
    $store->deleteRecord((int) $restoreRecord['id']);
    $recordEntry = null;
    foreach ($store->history(20, 'record', (int) $historyFeature['id']) as $row) {
        if ($row['can_restore'] && $row['action'] === 'delete' && $row['entity_id'] === (int) $restoreRecord['id']) {
            $recordEntry = $row;
            break;
        }
    }
    $recordRestored = $recordEntry ? $store->restoreHistory((int) $recordEntry['id']) : [];
    $recordExists = false;
    foreach ($store->records((int) $historyFeature['id']) as $row) {
        if ($row['note'] === 'Restore record note') {
            $recordExists = true;
        }
    }
    $check(
        'deleted area record history restore puts the record back',
        $recordEntry !== null && $recordExists,
        json_encode($recordRestored),
    );

    $restorePhoto = $store->createPhoto([
        'entity_type' => 'feature', 'entity_id' => $historyFeature['id'], 'caption' => 'First caption',
        'data_url' => $pixel, 'thumb_url' => $pixel,
    ]);
    $store->updatePhotoCaption((int) $restorePhoto['id'], 'Second caption', ['base_version' => $restorePhoto['version']]);
    $photoUpdateEntry = null;
    foreach ($store->history(20, 'photo', (int) $restorePhoto['id']) as $row) {
        if ($row['can_restore'] && $row['action'] === 'update') {
            $photoUpdateEntry = $row;
            break;
        }
    }
    $photoRestored = $photoUpdateEntry ? $store->restoreHistory((int) $photoUpdateEntry['id']) : [];
    $store->deletePhoto((int) $restorePhoto['id']);
    $photoDeleteEntry = null;
    foreach ($store->history(20, 'photo', (int) $restorePhoto['id']) as $row) {
        if ($row['action'] === 'photo-delete') {
            $photoDeleteEntry = $row;
            break;
        }
    }
    $photoListNow = $store->photos('feature', (int) $historyFeature['id']);
    $check(
        'photo caption restore works and a deleted photo cannot be restored from history',
        $photoUpdateEntry !== null && ($photoRestored['entity']['caption'] ?? '') === 'First caption'
            && $photoDeleteEntry !== null && $photoDeleteEntry['can_restore'] === false
            && $photoListNow === [],
        json_encode([$photoRestored, $photoDeleteEntry]),
    );

    $historyGeoName = 'History geo ' . bin2hex(random_bytes(2));
    $historyGeo = $store->importGeoJson([
        'type' => 'FeatureCollection',
        'features' => [[
            'type' => 'Feature',
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[
                [144.72, -37.62], [144.721, -37.62], [144.721, -37.621], [144.72, -37.62],
            ]]],
            'properties' => ['name' => $historyGeoName, 'category' => 'pasture'],
        ]],
    ]);
    $importEntry = null;
    foreach ($store->history(50, 'farm') as $row) {
        if ((int) $row['id'] === (int) ($historyGeo['import_id'] ?? 0)) {
            $importEntry = $row;
            break;
        }
    }
    $importPreview = $importEntry ? $store->historyPreview((int) $importEntry['id']) : [];
    $importRestore = $importEntry ? $store->restoreHistory((int) $importEntry['id']) : [];
    $historyGeoLive = false;
    foreach ($store->features() as $row) {
        if ($row['name'] === $historyGeoName) {
            $historyGeoLive = true;
        }
    }
    $check(
        'GeoJSON import history previews and undoes the import from the log',
        $importEntry !== null && ($importPreview['can_restore'] ?? false) === true
            && ($importRestore['features'] ?? 0) === 1 && !$historyGeoLive,
        json_encode([$importPreview, $importRestore]),
    );

    /* Gate and pest follow-ups: stock link, follow-up task, pest details, history and photos. */
    $pestChemical = $store->createChemical([
        'name' => 'Thistle spray 2026', 'active_ingredient' => 'Metsulfuron', 'quantity' => 5, 'unit' => 'L',
    ]);
    $pestIssue = $store->createRecord([
        'feature_id' => $historyFeature['id'], 'kind' => 'issue', 'record_date' => '2026-12-20',
        'note' => 'Thistles by the dam', 'issue_type' => 'Weed', 'severity' => 'high', 'issue_status' => 'open',
        'pest_name' => 'Scotch thistle', 'pest_count' => 12, 'affected_pct' => 4.5,
        'chemical_id' => $pestChemical['id'], 'rate' => '2 L/ha', 'harvest_withhold_until' => '2099-01-01',
        'follow_up_on' => '2099-01-02',
    ]);
    $pestReminderId = (int) ($pestIssue['follow_up_reminder_id'] ?? 0);
    $pestReminder = null;
    foreach ($store->reminders() as $row) {
        if ((int) $row['id'] === $pestReminderId) {
            $pestReminder = $row;
            break;
        }
    }
    $held = array_values(array_filter($store->activeWithholdings(),
        static fn (array $row): bool => (int) ($row['id'] ?? 0) === (int) $pestIssue['id']));
    $check(
        'a pest treatment links chemical stock, pest score and a follow-up check task',
        (int) ($pestIssue['chemical_id'] ?? 0) === (int) $pestChemical['id']
            && ($pestIssue['product'] ?? '') === 'Thistle spray 2026'
            && ($pestIssue['pest_name'] ?? '') === 'Scotch thistle'
            && (int) ($pestIssue['pest_count'] ?? 0) === 12
            && abs((float) ($pestIssue['affected_pct'] ?? 0) - 4.5) < 0.01
            && $pestReminder !== null && ($pestReminder['kind'] ?? '') === 'pest'
            && ($pestReminder['due_on'] ?? '') === '2099-01-02'
            && count($held) === 1,
        json_encode([$pestIssue, $pestReminder, $held]),
    );
    $updatedPest = $store->updateRecord((int) $pestIssue['id'], [
        'pest_count' => 8, 'follow_up_on' => '2099-01-05', 'base_version' => $pestIssue['version'],
    ]);
    $pestReminderAfter = null;
    foreach ($store->reminders() as $row) {
        if ((int) $row['id'] === (int) ($updatedPest['follow_up_reminder_id'] ?? 0)) {
            $pestReminderAfter = $row;
            break;
        }
    }
    $check(
        'editing a pest follow-up moves the linked task and pest names suggest past records',
        (int) ($updatedPest['pest_count'] ?? 0) === 8
            && $pestReminderAfter !== null && ($pestReminderAfter['due_on'] ?? '') === '2099-01-05'
            && in_array('Scotch thistle', $store->pestNames(), true),
        json_encode([$updatedPest, $pestReminderAfter, $store->pestNames()]),
    );
    $clearedPest = $store->updateRecord((int) $pestIssue['id'], [
        'follow_up_on' => null, 'base_version' => $updatedPest['version'],
    ]);
    $pestReminderGone = true;
    foreach ($store->reminders() as $row) {
        if ((int) $row['id'] === $pestReminderId) {
            $pestReminderGone = false;
            break;
        }
    }
    $check(
        'clearing a pest follow-up date closes the linked task and clears the link',
        empty($clearedPest['follow_up_reminder_id']) && $pestReminderGone,
        json_encode([$clearedPest, $store->reminders()]),
    );
    $reopenedPest = $store->updateRecord((int) $pestIssue['id'], [
        'follow_up_on' => '2099-01-06', 'base_version' => $clearedPest['version'],
    ]);
    $reopenedReminderId = (int) ($reopenedPest['follow_up_reminder_id'] ?? 0);
    $changedPest = $store->updateRecord((int) $pestIssue['id'], [
        'kind' => 'other', 'base_version' => $reopenedPest['version'],
    ]);
    $reopenedReminderGone = true;
    foreach ($store->reminders() as $row) {
        if ((int) $row['id'] === $reopenedReminderId) {
            $reopenedReminderGone = false;
            break;
        }
    }
    $check(
        'changing a pest record to another kind closes the linked task',
        $reopenedReminderId > 0 && empty($changedPest['follow_up_reminder_id']) && $reopenedReminderGone,
        json_encode([$reopenedPest, $changedPest, $store->reminders()]),
    );
    $pestIssue = $store->updateRecord((int) $pestIssue['id'], [
        'kind' => 'issue', 'issue_type' => 'Weed', 'pest_name' => 'Scotch thistle',
        'follow_up_on' => '2099-01-02', 'base_version' => $changedPest['version'],
    ]);
    $pestReminderId = (int) ($pestIssue['follow_up_reminder_id'] ?? 0);

    $donePestRecord = $store->createRecord([
        'feature_id' => $historyFeature['id'], 'kind' => 'issue', 'record_date' => '2026-12-21',
        'note' => 'Bracken check', 'issue_type' => 'Weed', 'severity' => 'low', 'issue_status' => 'open',
        'pest_name' => 'Bracken', 'follow_up_on' => '2099-02-01',
    ]);
    $donePestReminderId = (int) ($donePestRecord['follow_up_reminder_id'] ?? 0);
    $donePestReminderVersion = 0;
    foreach ($store->reminders() as $row) {
        if ((int) $row['id'] === $donePestReminderId) {
            $donePestReminderVersion = (int) $row['version'];
            break;
        }
    }
    $store->updateReminder($donePestReminderId, ['done' => true, 'base_version' => $donePestReminderVersion]);
    $donePestCleared = $store->updateRecord((int) $donePestRecord['id'], [
        'follow_up_on' => null, 'base_version' => $donePestRecord['version'],
    ]);
    $keptDonePestReminder = null;
    foreach ($store->reminders() as $row) {
        if ((int) $row['id'] === $donePestReminderId) {
            $keptDonePestReminder = $row;
            break;
        }
    }
    $check(
        'a completed pest check with no next date stays as a done task',
        $donePestReminderId > 0 && empty($donePestCleared['follow_up_reminder_id'])
            && $keptDonePestReminder !== null && (bool) ($keptDonePestReminder['done'] ?? false),
        json_encode([$donePestCleared, $keptDonePestReminder, $store->reminders()]),
    );

    $gateA = ['id' => 'g-check', 'at' => 0.1, 'width' => 2.4, 'swing' => 'in', 'hinge' => 'left', 'name' => '', 'notes' => 'First note', 'gate_type' => '', 'hinge_type' => '', 'lock_type' => '', 'condition' => 'Good', 'condition_log' => [], 'service_on' => '', 'service_days' => null];
    $freshHistoryFeature = $store->feature((int) $historyFeature['id']);
    $gateSaved = $store->updateFeature((int) $historyFeature['id'], ['gates' => [$gateA], 'base_version' => $freshHistoryFeature['version']]);
    $gateUpdated = $store->updateFeature((int) $historyFeature['id'], [
        'gates' => [[...$gateA, 'notes' => 'Second note', 'condition' => 'Needs repair', 'condition_log' => [['on' => '2026-12-20', 'status' => 'Needs repair', 'note' => 'Loose hinge', 'photo_id' => 777]]]],
        'base_version' => $gateSaved['version'],
    ]);
    $gateLog = $store->gateHistory((int) $historyFeature['id'], 'g-check');
    $check(
        'gate history lists saved changes and keeps the condition photo link',
        count($gateLog) >= 2 && ($gateLog[0]['after']['notes'] ?? '') === 'Second note'
            && ($gateLog[0]['before']['notes'] ?? '') === 'First note'
            && (int) ($gateUpdated['gates'][0]['condition_log'][0]['photo_id'] ?? 0) === 777,
        json_encode($gateLog),
    );

    $store->deleteRecord((int) $pestIssue['id']);
    $pestReminderDeleted = true;
    foreach ($store->reminders() as $row) {
        if ((int) $row['id'] === $pestReminderId && !$row['done']) {
            $pestReminderDeleted = false;
            break;
        }
    }
    $check(
        'deleting a pest record removes its linked follow-up task',
        $pestReminderDeleted,
        json_encode($store->reminders()),
    );

    $store->saveClientOp('op-check-1', 'livestock', 201, json_encode(['id' => 42]));
    $cachedOp = $store->clientOp('op-check-1');
    $check(
        'an offline operation keeps its first result',
        is_array($cachedOp) && $cachedOp['status'] === 201 && $cachedOp['body'] === '{"id":42}',
        json_encode($cachedOp),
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
    if (isset($server) && $server instanceof PDO && preg_match('/^pasture_followups_check_[a-f0-9]+$/', $tempDb)) {
        $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
        $remaining = $server->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
        $check('the temporary database is dropped', !in_array($tempDb, $remaining, true), $tempDb);
    }
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'FOLLOWUPS STORE ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
