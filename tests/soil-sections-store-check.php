<?php
declare(strict_types=1);

/*
 * Store check for soil and nutrition tracking and cross-hatched area sections.
 * Run: php tests/soil-sections-store-check.php
 *
 * It makes one temporary database and drops it at the end. It never opens the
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

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' :: ' . $detail);
};

$db = null;
$tempDb = 'pasture_soil_sections_check_' . bin2hex(random_bytes(4));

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

    $store = new FarmStore($db, $prefix);
    $store->ensureSchema();
    $square = [[-37.65, 144.75], [-37.65, 144.7512], [-37.649, 144.7512], [-37.649, 144.75]];
    $area = $store->createFeature([
        'name' => 'North paddock', 'category' => 'pasture', 'points' => $square, 'version' => 1,
    ]);
    $areaId = (int) $area['id'];
    $areaHa = round(((float) $area['area_sqm']) / 10000, 4);

    /* Monitoring sections. */
    $section = $store->createAreaSection([
        'feature_id' => $areaId, 'name' => 'Thistle patch', 'section_type' => 'pest',
        'severity' => 4, 'lat' => -37.6495, 'lng' => 144.7506,
        'width_m' => 20, 'height_m' => 10, 'rotation_deg' => 15, 'notes' => 'Check each week',
    ]);
    $check(
        'an area section stores type, grade, size, note and four map corners',
        $section['section_type'] === 'pest' && $section['severity'] === 4
            && $section['width_m'] == 20.0 && $section['height_m'] == 10.0
            && count($section['points']) === 4 && $section['feature_name'] === 'North paddock',
        json_encode($section),
    );
    $updatedSection = $store->updateAreaSection((int) $section['id'], [
        'severity' => 5, 'width_m' => 30, 'height_m' => 20, 'rotation_deg' => 30,
        'section_type' => 'bad_soil', 'notes' => 'Spread east', 'base_version' => $section['version'],
    ]);
    $check(
        'an area section can grow and change grade and type as a patch worsens',
        $updatedSection['severity'] === 5 && $updatedSection['width_m'] == 30.0
            && $updatedSection['height_m'] == 20.0 && $updatedSection['section_type'] === 'bad_soil'
            && $updatedSection['version'] === $section['version'] + 1
            && $updatedSection['points'] !== $section['points'],
        json_encode($updatedSection),
    );
    $historyRows = $updatedSection['history'] ?? [];
    $check(
        'section history lists the newest edit first even when rows share a second',
        count($historyRows) >= 2 && ($historyRows[0]['action'] ?? '') === 'updated'
            && ((string) $historyRows[0]['created_at'] > (string) $historyRows[1]['created_at']
                || ((string) $historyRows[0]['created_at'] === (string) $historyRows[1]['created_at']
                    && (int) $historyRows[0]['id'] > (int) $historyRows[1]['id'])),
        json_encode($historyRows),
    );
    $outsideRejected = false;
    try {
        $store->createAreaSection([
            'feature_id' => $areaId, 'section_type' => 'problem_weed', 'severity' => 2,
            'lat' => -37.648, 'lng' => 144.7506, 'width_m' => 10, 'height_m' => 10,
        ]);
    } catch (FarmStoreError) {
        $outsideRejected = true;
    }
    $check('a section outside the area is rejected', $outsideRejected);
    $tooLargeRejected = false;
    try {
        $store->createAreaSection([
            'feature_id' => $areaId, 'section_type' => 'problem_weed', 'severity' => 2,
            'lat' => -37.6495, 'lng' => 144.7506, 'width_m' => 400, 'height_m' => 400,
        ]);
    } catch (FarmStoreError) {
        $tooLargeRejected = true;
    }
    $check('a section whose corners leave the area is rejected', $tooLargeRejected);
    $badTypeRejected = false;
    try {
        $store->createAreaSection([
            'feature_id' => $areaId, 'section_type' => 'other', 'severity' => 2,
            'lat' => -37.6495, 'lng' => 144.7506, 'width_m' => 10, 'height_m' => 10,
        ]);
    } catch (FarmStoreError) {
        $badTypeRejected = true;
    }
    $check('a section type must be pest, bad soil or problem weed', $badTypeRejected);

    /* Soil lab tests and depth profiles. */
    $test = $store->createSoilTest([
        'feature_id' => $areaId, 'lab_name' => 'Tas Soil Lab', 'sample_ref' => 'A-101',
        'sampled_on' => '2026-04-12', 'received_on' => '2026-04-20', 'notes' => 'Top paddock',
        'depths' => [
            ['depth_from_cm' => 10, 'depth_to_cm' => 20, 'ph' => 5.8, 'lime_requirement_t_ha' => 2.5, 'note' => 'Subsoil'],
            ['depth_from_cm' => 0, 'depth_to_cm' => 10, 'ph' => 5.2, 'organic_carbon_pct' => 3.4, 'phosphorus' => 18, 'lime_requirement_t_ha' => 4.0, 'note' => 'Topsoil'],
        ],
    ]);
    $check(
        'a soil test saves two depth rows in depth order',
        count($test['depths']) === 2 && $test['depths'][0]['depth_to_cm'] === 10
            && $test['depths'][0]['ph'] == 5.2 && $test['depths'][1]['lime_requirement_t_ha'] == 2.5
            && $test['feature_name'] === 'North paddock',
        json_encode($test),
    );
    $updatedTest = $store->updateSoilTest((int) $test['id'], [
        'lab_name' => 'Tas Soil Lab', 'base_version' => $test['version'],
        'depths' => [
            ['depth_from_cm' => 0, 'depth_to_cm' => 15, 'ph' => 5.6, 'lime_requirement_t_ha' => 3.0],
        ],
    ]);
    $check(
        'a soil test edit replaces depth rows and keeps the area',
        count($updatedTest['depths']) === 1 && $updatedTest['depths'][0]['depth_to_cm'] === 15
            && $updatedTest['depths'][0]['ph'] == 5.6 && (int) $updatedTest['feature_id'] === $areaId
            && $updatedTest['version'] === $test['version'] + 1,
        json_encode($updatedTest),
    );
    $badDepthRejected = false;
    try {
        $store->createSoilTest([
            'feature_id' => $areaId, 'lab_name' => 'Bad depth lab',
            'depths' => [['depth_from_cm' => 20, 'depth_to_cm' => 10]],
        ]);
    } catch (FarmStoreError) {
        $badDepthRejected = true;
    }
    $check('a depth row must end deeper than its start', $badDepthRejected);

    /* Lime and fertiliser balances and yield against inputs. */
    $lime = $store->createSoilApplication([
        'feature_id' => $areaId, 'applied_on' => '2026-05-01', 'kind' => 'lime',
        'product' => 'Fine lime', 'quantity' => 2, 'unit' => 't', 'lime_equivalent_pct' => 80,
    ]);
    $fert = $store->createSoilApplication([
        'feature_id' => $areaId, 'applied_on' => '2026-08-15', 'kind' => 'fertiliser',
        'product' => 'Mix', 'quantity' => 100, 'unit' => 'kg', 'n_pct' => 20, 'p_pct' => 10, 'k_pct' => 5,
    ]);
    $store->createRecord([
        'feature_id' => $areaId, 'kind' => 'harvest', 'record_date' => '2026-12-01',
        'yield_amount' => 500, 'yield_unit' => 'kg', 'note' => 'Silage',
    ]);
    $summary = $store->soilNutritionSummary();
    $balance = null;
    foreach ($summary['balances'] as $row) {
        if ((int) $row['feature_id'] === $areaId) {
            $balance = $row;
            break;
        }
    }
    $expectedLime = round(3.0 * $areaHa, 3);
    $check(
        'lime and fertiliser totals use area hectares and nutrient percent',
        is_array($balance)
            && abs($balance['area_ha'] - $areaHa) < 0.0001
            && abs($balance['lime_recommended_t'] - $expectedLime) < 0.002
            && abs($balance['lime_applied_t'] - 2.0) < 0.001
            && abs($balance['lime_equivalent_t'] - 1.6) < 0.001
            && abs($balance['lime_balance_t'] - ($expectedLime - 1.6)) < 0.002
            && abs($balance['fertiliser_kg'] - 100.0) < 0.001
            && abs($balance['n_kg'] - 20.0) < 0.001
            && abs($balance['p_kg'] - 10.0) < 0.001
            && abs($balance['k_kg'] - 5.0) < 0.001,
        json_encode($balance),
    );
    $yieldRow = null;
    foreach ($summary['yield_inputs'] as $row) {
        if ((int) $row['feature_id'] === $areaId && (string) $row['year'] === '2026') {
            $yieldRow = $row;
            break;
        }
    }
    $check(
        'yield against inputs groups harvest and applications by area and year',
        is_array($yieldRow) && $yieldRow['harvest_count'] === 1
            && abs($yieldRow['yield_total'] - 500.0) < 0.01 && $yieldRow['yield_unit'] === 'kg'
            && abs($yieldRow['input_kg'] - 2100.0) < 0.01
            && abs($yieldRow['fertiliser_kg'] - 100.0) < 0.01
            && abs($yieldRow['lime_t'] - 1.6) < 0.001
            && abs($yieldRow['n_kg'] - 20.0) < 0.001
            && abs($yieldRow['yield_per_input'] - round(500 / 2100, 4)) < 0.0002,
        json_encode($yieldRow),
    );
    $sectionId = (int) $section['id'];
    $linkedRecord = $store->createRecord([
        'feature_id' => $areaId, 'section_id' => $sectionId, 'kind' => 'issue', 'issue_type' => 'weed',
        'record_date' => '2026-06-02', 'note' => 'Weed patch', 'pest_name' => 'Thistle',
    ]);
    $sectionReminder = $store->createReminder([
        'title' => 'Check section task', 'kind' => 'pest', 'due_on' => '2026-05-01',
        'note' => 'Check thistle patch', 'entity_type' => 'section', 'entity_id' => $sectionId,
    ]);
    $check(
        'pest records and reminders save a section link',
        (int) ($linkedRecord['section_id'] ?? 0) === $sectionId
            && ($sectionReminder['entity_type'] ?? '') === 'section'
            && (int) ($sectionReminder['entity_id'] ?? 0) === $sectionId,
        json_encode([$linkedRecord, $sectionReminder]),
    );
    $backup = $store->backup();
    $check(
        'backup export includes monitoring sections, soil tests and soil inputs',
        count($backup['area_sections'] ?? []) === 1
            && count($backup['soil_tests'] ?? []) === 1
            && count($backup['soil_tests'][0]['depths'] ?? []) === 1
            && count($backup['soil_applications'] ?? []) === 2,
        json_encode(array_intersect_key($backup, array_flip(['area_sections', 'soil_tests', 'soil_applications']))),
    );
    $preview = $store->previewBackup($backup);
    $check(
        'backup preview counts monitoring sections, soil tests and soil inputs',
        (int) ($preview['area_sections'] ?? -1) === 1
            && (int) ($preview['soil_tests'] ?? -1) === 1
            && (int) ($preview['soil_applications'] ?? -1) === 2
            && (int) ($preview['changes']['area_sections']['backup'] ?? -1) === 1
            && (int) ($preview['changes']['soil_tests']['backup'] ?? -1) === 1
            && (int) ($preview['changes']['soil_applications']['backup'] ?? -1) === 2,
        json_encode($preview),
    );
    $store->deleteSoilTest((int) $test['id']);
    $store->deleteSoilApplication((int) $fert['id']);
    $store->deleteSoilApplication((int) $lime['id']);
    $store->deleteAreaSection((int) $section['id']);
    $check(
        'soil tests, soil inputs and sections delete cleanly',
        count($store->soilTests()) === 0 && count($store->soilApplications()) === 0
            && count($store->areaSections()) === 0,
    );

    $store->restoreBackup($backup);
    $restoredArea = null;
    foreach ($store->features() as $feature) {
        if ($feature['name'] === 'North paddock') {
            $restoredArea = $feature;
            break;
        }
    }
    $restoredAreaId = (int) ($restoredArea['id'] ?? 0);
    $restoredSections = $store->areaSections();
    $restoredTests = $store->soilTests();
    $restoredApps = $store->soilApplications();
    $restoredLime = null;
    $restoredFert = null;
    foreach ($restoredApps as $app) {
        if ($app['product'] === 'Fine lime') {
            $restoredLime = $app;
        }
        if ($app['product'] === 'Mix') {
            $restoredFert = $app;
        }
    }
    $check(
        'restoring a backup puts monitoring sections back on the restored area',
        $restoredAreaId > 0 && count($restoredSections) === 1
            && (int) $restoredSections[0]['feature_id'] === $restoredAreaId
            && $restoredSections[0]['section_type'] === 'bad_soil'
            && (int) $restoredSections[0]['severity'] === 5
            && (float) $restoredSections[0]['width_m'] === 30.0
            && (float) $restoredSections[0]['height_m'] === 20.0
            && (float) $restoredSections[0]['rotation_deg'] === 30.0
            && $restoredSections[0]['notes'] === 'Spread east'
            && count($restoredSections[0]['points']) === 4,
        json_encode([$restoredAreaId, $restoredSections]),
    );
    $check(
        'restoring a backup puts soil tests and depth rows back',
        count($restoredTests) === 1
            && (int) $restoredTests[0]['feature_id'] === $restoredAreaId
            && $restoredTests[0]['lab_name'] === 'Tas Soil Lab'
            && count($restoredTests[0]['depths']) === 1
            && (int) $restoredTests[0]['depths'][0]['depth_to_cm'] === 15
            && (float) $restoredTests[0]['depths'][0]['ph'] === 5.6
            && (float) $restoredTests[0]['depths'][0]['lime_requirement_t_ha'] === 3.0,
        json_encode($restoredTests),
    );
    $check(
        'restoring a backup puts lime and fertiliser inputs back on the restored area',
        count($restoredApps) === 2 && is_array($restoredLime) && is_array($restoredFert)
            && (int) $restoredLime['feature_id'] === $restoredAreaId
            && $restoredLime['kind'] === 'lime' && (float) $restoredLime['quantity'] === 2.0
            && $restoredLime['unit'] === 't' && (float) $restoredLime['lime_equivalent_pct'] === 80.0
            && (int) $restoredFert['feature_id'] === $restoredAreaId
            && $restoredFert['kind'] === 'fertiliser' && (float) $restoredFert['quantity'] === 100.0
            && $restoredFert['unit'] === 'kg' && (float) $restoredFert['n_pct'] === 20.0
            && (float) $restoredFert['p_pct'] === 10.0 && (float) $restoredFert['k_pct'] === 5.0,
        json_encode($restoredApps),
    );
    $restoredSectionId = (int) ($restoredSections[0]['id'] ?? 0);
    $restoredRecords = $store->records($restoredAreaId);
    $restoredLinkedRecord = null;
    foreach ($restoredRecords as $row) {
        if (($row['note'] ?? '') === 'Weed patch' && $restoredSectionId > 0) {
            $restoredLinkedRecord = $row;
            break;
        }
    }
    $restoredReminder = null;
    foreach ($store->reminders() as $row) {
        if (($row['title'] ?? '') === 'Check section task' && $restoredSectionId > 0) {
            $restoredReminder = $row;
            break;
        }
    }
    $check(
        'restoring a backup keeps section links on records and section reminders',
        $restoredSectionId > 0 && is_array($restoredLinkedRecord)
            && (int) ($restoredLinkedRecord['section_id'] ?? 0) === $restoredSectionId
            && is_array($restoredReminder) && ($restoredReminder['entity_type'] ?? '') === 'section'
            && (int) ($restoredReminder['entity_id'] ?? 0) === $restoredSectionId,
        json_encode([$restoredSectionId, $restoredLinkedRecord, $restoredReminder]),
    );
    $restoredSummary = $store->soilNutritionSummary();
    $restoredBalance = null;
    foreach ($restoredSummary['balances'] as $row) {
        if ((int) $row['feature_id'] === $restoredAreaId) {
            $restoredBalance = $row;
            break;
        }
    }
    $restoredHa = $restoredAreaId > 0 ? (float) $restoredArea['area_sqm'] / 10000 : 0.0;
    $check(
        'restored soil data feeds the lime and nutrient summary again',
        $restoredAreaId > 0 && is_array($restoredBalance)
            && abs((float) $restoredBalance['lime_recommended_t'] - round(3.0 * $restoredHa, 3)) < 0.002
            && abs((float) $restoredBalance['lime_equivalent_t'] - 1.6) < 0.001
            && abs((float) $restoredBalance['fertiliser_kg'] - 100.0) < 0.001
            && abs((float) $restoredBalance['n_kg'] - 20.0) < 0.001,
        json_encode($restoredBalance),
    );

    $shapeRejected = false;
    try {
        $store->updateFeature($restoredAreaId, array_merge($restoredArea, [
            'points' => [[-37.65, 144.7508], [-37.65, 144.7512], [-37.649, 144.7512], [-37.649, 144.7508]],
            'base_version' => $restoredArea['version'],
        ]));
    } catch (FarmStoreError) {
        $shapeRejected = true;
    }
    $check('an area shape change that leaves a monitoring section outside is rejected', $shapeRejected);

    $store->deleteFeature($restoredAreaId);
    $hidden = count($store->areaSections()) === 0 && count($store->soilTests()) === 0 && count($store->soilApplications()) === 0;
    $store->restoreFeature($restoredAreaId);
    $shown = count($store->areaSections()) === 1 && count($store->soilTests()) === 1 && count($store->soilApplications()) === 2;
    $check('a soft-deleted area hides its sections and soil records until it is restored', $hidden && $shown, json_encode([$hidden, $shown]));

    $store->createRecord([
        'feature_id' => $restoredAreaId, 'kind' => 'harvest', 'record_date' => '2027-01-10',
        'yield_amount' => 100, 'yield_unit' => 'kg', 'note' => 'Early cut',
    ]);
    $store->createRecord([
        'feature_id' => $restoredAreaId, 'kind' => 'harvest', 'record_date' => '2027-02-10',
        'yield_amount' => 2, 'yield_unit' => 't', 'note' => 'Late cut',
    ]);
    $mixedRow = null;
    foreach ($store->soilNutritionSummary()['yield_inputs'] as $row) {
        if ((int) $row['feature_id'] === $restoredAreaId && (string) $row['year'] === '2027') {
            $mixedRow = $row;
            break;
        }
    }
    $check(
        'mixed harvest units are reported as a summary and not added into one total',
        is_array($mixedRow) && $mixedRow['yield_total'] === null && $mixedRow['yield_unit'] === ''
            && $mixedRow['yield_summary'] === '100 kg + 2 t' && $mixedRow['yield_per_input'] === null,
        json_encode($mixedRow),
    );

    $store->deleteFeature($restoredAreaId);
    $store->purgeFeature($restoredAreaId);
    $depthCount = (int) $db->query("SELECT COUNT(*) FROM `{$prefix}soil_test_depths`")->fetchColumn();
    $check(
        'purging an area removes its sections, soil tests, depth rows and inputs',
        count($store->areaSections()) === 0 && count($store->soilTests()) === 0
            && count($store->soilApplications()) === 0 && $depthCount === 0,
        json_encode([count($store->areaSections()), count($store->soilTests()), count($store->soilApplications()), $depthCount]),
    );
} catch (Throwable $error) {
    $check('store check ran without an error', false, get_class($error) . ': ' . $error->getMessage());
} finally {
    if ($db !== null) {
        $db = null;
        try {
            $server = new PDO($serverDsn, $config['user'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
        } catch (Throwable) {
        }
    }
}

$failures = 0;
foreach ($checks as $line) {
    echo $line . "\n";
    if (str_starts_with($line, 'FAIL ')) {
        $failures++;
    }
}
if ($failures > 0) {
    echo "{$failures} check(s) failed.\n";
    exit(1);
}
echo 'All ' . count($checks) . " soil and section checks passed.\n";
