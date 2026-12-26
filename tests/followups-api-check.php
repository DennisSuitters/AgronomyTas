<?php
declare(strict_types=1);

/*
 * Real-API check for the follow-up features.
 * Run: php tests/followups-api-check.php
 *
 * It calls the running API for replay safety, bulk animal records, repeating
 * reminders, maintenance records, CSV export/import and conflict checks, then
 * removes every row it created.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

require_once __DIR__ . '/api-login.php';

$config = require dirname(__DIR__) . '/core/config.php';
$prefix = $config['prefix'] ?? 'farm_';
$pdo = new PDO($config['dsn'], $config['user'], $config['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$base = rtrim(getenv('FARM_URL') ?: 'http://127.0.0.1:8790', '/');
$api = $base . '/api.php';
$authCookie = '';
$authCsrf = '';
$checkUser = (string) getenv('FARM_CHECK_USER');
$checkPassword = (string) getenv('FARM_CHECK_PASSWORD');
if ($checkUser !== '' && $checkPassword !== '') {
    $login = farmApiLogin($base, $checkUser, $checkPassword);
    $authCookie = $login['cookie'];
    $authCsrf = $login['csrf'];
}
$farm = 1;
$suffix = bin2hex(random_bytes(4));
$opId = 'api-op-' . $suffix;
$opEid = 'API-OP-' . $suffix;
$secondEid = 'API-BULK-' . $suffix;
$csvEid = 'API-CSV-' . $suffix;
$badEid = 'API-BAD-' . $suffix;
$csvAreaName = 'API Paddock ' . $suffix;
$geoAreaName = 'API geo area ' . $suffix;
$reminderTitle = 'API repeat ' . $suffix;
$waterNote = 'API pump ' . $suffix;
$bulkNote = 'API bulk ' . $suffix;

$tables = [];
foreach (['livestock', 'animal_records', 'reminders', 'records', 'features', 'client_ops', 'history', 'farms'] as $name) {
    $tables[$name] = "`{$prefix}{$name}`";
}

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' :: ' . $detail);
};

$request = static function (string $method, string $url, ?array $body = null, array $headers = []) use (&$authCookie, &$authCsrf): array {
    $headerText = "Content-Type: application/json\r\nX-Farm-Request: 1\r\n";
    if ($authCookie !== '') {
        $headerText .= 'Cookie: ' . $authCookie . "\r\n";
    }
    if ($authCsrf !== '') {
        $headerText .= 'X-Farm-CSRF: ' . $authCsrf . "\r\n";
    }
    foreach ($headers as $key => $value) {
        $headerText .= $key . ': ' . $value . "\r\n";
    }
    $options = [
        'http' => [
            'method' => $method,
            'header' => $headerText,
            'ignore_errors' => true,
            'timeout' => 10,
        ],
    ];
    if ($body !== null) {
        $options['http']['content'] = json_encode($body, JSON_UNESCAPED_SLASHES);
    }
    $raw = @file_get_contents($url, false, stream_context_create($options));
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $match)) {
            $status = (int) $match[1];
            break;
        }
    }
    return [$status, $raw === false ? '' : $raw, $http_response_header ?? []];
};

$featureId = 0;
$historyBaseline = 0;
$historyWatermark = 0;
$countsBefore = [];
$farmRestore = null;
$farmViewsBefore = [];

try {
    foreach ($tables as $name => $table) {
        $countsBefore[$name] = (int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }
    $historyWatermark = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM {$tables['history']}")->fetchColumn();

    /* --------------------------- replay-safe create ------------------------- */
    $animalBody = ['eid' => $opEid, 'name' => 'API op animal', 'species' => 'Cattle'];
    [$status, $raw] = $request('POST', "{$api}?resource=livestock&farm={$farm}", $animalBody, ['X-Farm-Op' => $opId]);
    $created = json_decode($raw, true);
    $opAnimalId = (int) ($created['id'] ?? 0);
    $check('the API creates an animal with an operation id', $status === 201 && $opAnimalId > 0, "status {$status}, body {$raw}");

    [$repeatStatus, $repeatRaw] = $request('POST', "{$api}?resource=livestock&farm={$farm}", $animalBody, ['X-Farm-Op' => $opId]);
    $repeated = json_decode($repeatRaw, true);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$tables['livestock']} WHERE farm_id = ? AND eid = ?");
    $stmt->execute([$farm, $opEid]);
    $opCount = (int) $stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$tables['client_ops']} WHERE farm_id = ? AND op_id = ?");
    $stmt->execute([$farm, $opId]);
    $opSaved = (int) $stmt->fetchColumn();
    $check(
        'a repeated operation id returns the first result and adds no second row',
        $repeatStatus === 201 && (int) ($repeated['id'] ?? 0) === $opAnimalId
            && $opCount === 1 && $opSaved === 1 && $raw === $repeatRaw,
        "status {$repeatStatus}, count {$opCount}, saved {$opSaved}",
    );

    [$dupStatus, $dupRaw] = $request('POST', "{$api}?resource=livestock&farm={$farm}", $animalBody);
    $duplicate = json_decode($dupRaw, true);
    $check(
        'a duplicate eID is refused with its own error code',
        $dupStatus === 409 && ($duplicate['code'] ?? '') === 'duplicate_eid',
        "status {$dupStatus}, body {$dupRaw}",
    );

    [$status, $raw] = $request('PATCH', "{$api}?resource=livestock&farm={$farm}&id={$opAnimalId}", [
        'name' => 'Stale move',
        'base_version' => 999999,
    ]);
    $staleAnimal = json_decode($raw, true);
    $stmt = $pdo->prepare("SELECT name FROM {$tables['livestock']} WHERE id = ?");
    $stmt->execute([$opAnimalId]);
    $check(
        'a stale animal move is refused with a conflict and keeps the old row',
        $status === 409 && ($staleAnimal['code'] ?? '') === 'stale_version'
            && (string) $stmt->fetchColumn() === 'API op animal',
        "status {$status}, body {$raw}",
    );

    [$badStatus, $badRaw] = $request('POST', "{$api}?resource=livestock&farm={$farm}", ['eid' => $badEid, 'species' => 'Cattle'], ['X-Farm-Op' => 'bad id!']);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$tables['livestock']} WHERE farm_id = ? AND eid = ?");
    $stmt->execute([$farm, $badEid]);
    $check(
        'an operation id with bad characters is refused',
        $badStatus === 400 && (int) $stmt->fetchColumn() === 0,
        "status {$badStatus}, body {$badRaw}",
    );

    /* ---------------------------- bulk treatment ---------------------------- */
    [$status, $raw] = $request('POST', "{$api}?resource=livestock&farm={$farm}", ['eid' => $secondEid, 'name' => 'API bulk animal', 'species' => 'Sheep']);
    $second = json_decode($raw, true);
    $secondId = (int) ($second['id'] ?? 0);
    $check('the API creates a second animal for the bulk treatment', $status === 201 && $secondId > 0, "status {$status}");

    [$status, $raw] = $request('POST', "{$api}?resource=animal-records&farm={$farm}", [
        'animal_ids' => [$opAnimalId, $secondId],
        'kind' => 'treatment',
        'record_date' => '2026-11-20',
        'note' => $bulkNote,
    ]);
    $bulk = json_decode($raw, true);
    [$listStatus, $listRaw] = $request('GET', "{$api}?resource=animal-records&farm={$farm}&animal={$secondId}");
    $listed = json_decode($listRaw, true);
    $check(
        'a bulk treatment adds one record to every chosen animal',
        $status === 201 && (int) ($bulk['count'] ?? 0) === 2
            && $listStatus === 200 && is_array($listed) && count($listed) === 1
            && ($listed[0]['note'] ?? '') === $bulkNote && ($listed[0]['animal_id'] ?? 0) === $secondId,
        "status {$status}, body {$raw}",
    );

    /* -------------------- repeating reminder and maintenance ----------------- */
    [$status, $raw] = $request('POST', "{$api}?resource=reminders&farm={$farm}", [
        'title' => $reminderTitle,
        'kind' => 'other',
        'due_on' => '2026-12-20',
        'repeat_days' => 7,
    ]);
    $reminder = json_decode($raw, true);
    $reminderId = (int) ($reminder['id'] ?? 0);
    $check(
        'the API saves a repeating reminder',
        $status === 201 && $reminderId > 0 && ($reminder['repeat_days'] ?? null) === 7
            && ($reminder['version'] ?? 0) === 1,
        "status {$status}, body {$raw}",
    );

    [$status, $raw] = $request('PATCH', "{$api}?resource=reminders&farm={$farm}&id={$reminderId}", [
        'done' => true,
        'base_version' => $reminder['version'],
    ]);
    $advanced = json_decode($raw, true);
    $check(
        'the API moves a repeating reminder to its next due date when done',
        $status === 200 && ($advanced['done'] ?? null) === false && ($advanced['due_on'] ?? '') === '2026-12-27'
            && ($advanced['version'] ?? 0) === 2,
        "status {$status}, body {$raw}",
    );

    [$status, $raw] = $request('PATCH', "{$api}?resource=reminders&farm={$farm}&id={$reminderId}", [
        'title' => 'Stale reminder',
        'base_version' => $reminder['version'],
    ]);
    $staleReminder = json_decode($raw, true);
    $stmt = $pdo->prepare("SELECT title, version FROM {$tables['reminders']} WHERE id = ?");
    $stmt->execute([$reminderId]);
    $reminderRow = $stmt->fetch();
    $check(
        'a stale reminder change is refused with a conflict and keeps the old row',
        $status === 409 && ($staleReminder['code'] ?? '') === 'stale_version'
            && is_array($reminderRow) && $reminderRow['title'] === $reminderTitle
            && (int) $reminderRow['version'] === 2,
        "status {$status}, body {$raw}",
    );

    [$status, $raw] = $request('DELETE', "{$api}?resource=reminders&farm={$farm}&id={$reminderId}");
    $check('the API deletes the reminder', $status === 204, "status {$status}, body {$raw}");

    $featuresRaw = $request('GET', "{$api}?resource=features&farm={$farm}")[1];
    $featuresList = json_decode($featuresRaw, true);
    foreach ($featuresList ?: [] as $item) {
        if (($item['geometry_type'] ?? '') === 'polygon') {
            $featureId = (int) $item['id'];
            break;
        }
    }
    $check('the farm has an area for the maintenance record', $featureId > 0);

    [$status, $raw] = $request('POST', "{$api}?resource=records&farm={$farm}", [
        'feature_id' => $featureId,
        'kind' => 'water',
        'record_date' => '2026-11-21',
        'note' => $waterNote,
    ]);
    $record = json_decode($raw, true);
    $recordId = (int) ($record['id'] ?? 0);
    [$listStatus, $listRaw] = $request('GET', "{$api}?resource=records&farm={$farm}&feature={$featureId}");
    $recordsList = json_decode($listRaw, true);
    $listedRecord = array_values(array_filter($recordsList ?: [], static fn (array $item): bool => (int) $item['id'] === $recordId));
    $check(
        'the API saves a water maintenance record',
        $status === 201 && $recordId > 0 && ($record['kind'] ?? '') === 'water'
            && $listStatus === 200 && count($listedRecord) === 1,
        "status {$status}, body {$raw}",
    );

    [$status, $raw] = $request('DELETE', "{$api}?resource=records&farm={$farm}&id={$recordId}");
    [$listStatus, $listRaw] = $request('GET', "{$api}?resource=records&farm={$farm}&feature={$featureId}");
    $recordsAfter = json_decode($listRaw, true);
    $stillListed = array_filter($recordsAfter ?: [], static fn (array $item): bool => (int) $item['id'] === $recordId);
    $check('the API deletes the maintenance record', $status === 204 && $listStatus === 200 && !$stillListed, "status {$status}");

    /* ------------------------------ CSV import ------------------------------- */
    $points = [[-37.7, 144.7], [-37.7, 144.71], [-37.71, 144.71], [-37.71, 144.7]];
    [$status, $raw] = $request('POST', "{$api}?resource=import&farm={$farm}", [
        'features' => [[
            'name' => $csvAreaName,
            'category' => 'pasture',
            'points' => $points,
            'notes' => 'Imported API check',
        ]],
        'animals' => [[
            'eid' => $csvEid,
            'name' => 'API csv cow',
            'species' => 'Cattle',
            'area_name' => $csvAreaName,
        ]],
    ]);
    $import = json_decode($raw, true);
    $stmt = $pdo->prepare("SELECT id FROM {$tables['features']} WHERE farm_id = ? AND name = ?");
    $stmt->execute([$farm, $csvAreaName]);
    $csvAreaId = (int) $stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT id, area_id FROM {$tables['livestock']} WHERE farm_id = ? AND eid = ?");
    $stmt->execute([$farm, $csvEid]);
    $csvAnimal = $stmt->fetch();
    $check(
        'the API imports an area and an animal and links the animal to the area',
        $status === 200 && ($import['features'] ?? 0) === 1 && ($import['animals'] ?? 0) === 1
            && ($import['errors'] ?? null) === [] && $csvAreaId > 0 && is_array($csvAnimal)
            && (int) $csvAnimal['area_id'] === $csvAreaId,
        "status {$status}, body {$raw}",
    );

    /* ------------------------- GeoJSON and history filters ------------------ */
    [$geoGetStatus, $geoGetRaw] = $request('GET', "{$api}?resource=geojson&farm={$farm}");
    $geoCollection = json_decode($geoGetRaw, true);
    $geoFoundCsv = false;
    foreach ($geoCollection['features'] ?? [] as $geoItem) {
        if (($geoItem['properties']['name'] ?? '') === $csvAreaName) {
            $geoFoundCsv = true;
        }
    }
    $check(
        'the API exports GeoJSON as a FeatureCollection with the area',
        $geoGetStatus === 200 && ($geoCollection['type'] ?? '') === 'FeatureCollection'
            && $geoFoundCsv && is_array($geoCollection['features'] ?? null),
        "status {$geoGetStatus}, body " . substr($geoGetRaw, 0, 80),
    );

    $geoPayload = [
        'type' => 'FeatureCollection',
        'features' => [
            [
                'type' => 'Feature',
                'geometry' => ['type' => 'Polygon', 'coordinates' => [[
                    [144.70, -37.60], [144.701, -37.60], [144.701, -37.601], [144.70, -37.60],
                ]]],
                'properties' => [
                    'name' => $geoAreaName, 'category' => 'crop', 'crop_type' => 'Oats',
                    'gates' => [['at' => 0.5, 'width' => 3, 'swing' => 'in', 'hinge' => 'left']],
                ],
            ],
            [
                'type' => 'Feature',
                'geometry' => ['type' => 'Point', 'coordinates' => [144.70, -37.60]],
                'properties' => ['name' => 'Bad point'],
            ],
        ],
    ];
    [$previewStatus, $previewRaw] = $request('POST', "{$api}?resource=geojson&farm={$farm}&preview=1", $geoPayload);
    $geoPreview = json_decode($previewRaw, true);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$tables['features']} WHERE farm_id = ? AND name = ?");
    $stmt->execute([$farm, $geoAreaName]);
    $previewCount = (int) $stmt->fetchColumn();
    $check(
        'the API previews GeoJSON features without adding rows',
        $previewStatus === 200 && ($geoPreview['features'] ?? 0) === 1 && ($geoPreview['skipped'] ?? 0) === 1
            && ($geoPreview['total'] ?? 0) === 2 && $previewCount === 0,
        "status {$previewStatus}, count {$previewCount}, body {$previewRaw}",
    );

    [$geoPostStatus, $geoPostRaw] = $request('POST', "{$api}?resource=geojson&farm={$farm}", $geoPayload);
    $geoImport = json_decode($geoPostRaw, true);
    $stmt = $pdo->prepare("SELECT points, gates, category, crop_type FROM {$tables['features']} WHERE farm_id = ? AND name = ?");
    $stmt->execute([$farm, $geoAreaName]);
    $geoRow = $stmt->fetch();
    $geoPoints = is_array($geoRow) ? json_decode((string) $geoRow['points'], true) : [];
    $geoGates = is_array($geoRow) ? json_decode((string) $geoRow['gates'], true) : [];
    $check(
        'the API imports GeoJSON areas with gates and skips a bad feature',
        $geoPostStatus === 201 && ($geoImport['features'] ?? 0) === 1 && ($geoImport['skipped'] ?? 0) === 1
            && ($geoImport['import_id'] ?? 0) > 0
            && is_array($geoRow) && $geoRow['category'] === 'crop' && $geoRow['crop_type'] === 'Oats'
            && is_array($geoPoints) && count($geoPoints) === 3 && is_array($geoGates) && count($geoGates) === 1,
        "status {$geoPostStatus}, body {$geoPostRaw}",
    );
    $stmt = $pdo->prepare("SELECT id FROM {$tables['features']} WHERE farm_id = ? AND name = ? AND deleted_at IS NULL");
    $stmt->execute([$farm, $geoAreaName]);
    $geoFeatureId = (int) $stmt->fetchColumn();
    if ($geoFeatureId > 0 && $secondId > 0) {
        $pdo->prepare("UPDATE {$tables['livestock']} SET area_id = ? WHERE farm_id = ? AND id = ?")
            ->execute([$geoFeatureId, $farm, $secondId]);
    }
    [$undoStatus, $undoRaw] = $request('POST', "{$api}?resource=geojson-undo&farm={$farm}", [
        'history_id' => (int) ($geoImport['import_id'] ?? 0),
    ]);
    $geoUndo = json_decode($undoRaw, true);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$tables['features']} WHERE farm_id = ? AND name = ? AND deleted_at IS NULL");
    $stmt->execute([$farm, $geoAreaName]);
    $undoLive = (int) $stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT area_id FROM {$tables['livestock']} WHERE farm_id = ? AND id = ?");
    $stmt->execute([$farm, $secondId]);
    $undoAnimal = $stmt->fetch();
    $undoAnimalArea = is_array($undoAnimal) ? $undoAnimal['area_id'] : 'missing';
    $check(
        'the API can undo a GeoJSON import and unassign its animals in one call',
        $undoStatus === 200 && ($geoUndo['features'] ?? 0) === 1 && $undoLive === 0
            && $geoFeatureId > 0 && $undoAnimalArea === null,
        "status {$undoStatus}, live {$undoLive}, animal area " . json_encode($undoAnimalArea) . ", body {$undoRaw}",
    );

    $historyToday = date('Y-m-d');
    [$historyStatus, $historyRaw] = $request('GET', "{$api}?resource=history&farm={$farm}&from={$historyToday}&to={$historyToday}&limit=200");
    $historyList = json_decode($historyRaw, true);
    $historyDayOk = $historyStatus === 200 && is_array($historyList) && count($historyList) > 0;
    foreach ($historyList ?: [] as $historyItem) {
        if (substr((string) ($historyItem['created_at'] ?? ''), 0, 10) !== $historyToday) {
            $historyDayOk = false;
        }
    }
    [$oldStatus, $oldRaw] = $request('GET', "{$api}?resource=history&farm={$farm}&from=2000-01-01&to=2000-01-02");
    [$badHistoryStatus, $badHistoryRaw] = $request('GET', "{$api}?resource=history&farm={$farm}&from=2026-02-30");
    $check(
        'the API filters farm history by date and refuses a bad date',
        $historyDayOk && $oldStatus === 200 && json_decode($oldRaw, true) === []
            && $badHistoryStatus === 400,
        "today {$historyStatus}/" . count($historyList ?: []) . ", old {$oldStatus}, bad {$badHistoryStatus}",
    );

    $topHistory = $historyList[0] ?? null;
    [$olderStatus, $olderRaw] = $topHistory
        ? $request('GET', "{$api}?resource=history&farm={$farm}&limit=1&before=" . (int) $topHistory['id'])
        : [0, ''];
    $olderList = json_decode($olderRaw, true);
    $check(
        'the API returns older farm history rows before a cursor id',
        $olderStatus === 200 && is_array($olderList) && count($olderList) === 1
            && (int) ($olderList[0]['id'] ?? 0) < (int) ($topHistory['id'] ?? 0),
        "status {$olderStatus}, body " . substr($olderRaw, 0, 100),
    );

    $stmt = $pdo->prepare("SELECT version FROM {$tables['features']} WHERE id = ?");
    $stmt->execute([$csvAreaId]);
    $csvAreaVersion = (int) $stmt->fetchColumn();
    [$status, $raw] = $request('PATCH', "{$api}?resource=features&farm={$farm}&id={$csvAreaId}", [
        'notes' => 'API preview note',
        'base_version' => $csvAreaVersion,
    ]);
    $editedForHistory = json_decode($raw, true);
    [$entryStatus, $entryRaw] = $request('GET', "{$api}?resource=history&farm={$farm}&entity_type=feature&entity={$csvAreaId}&limit=10");
    $entryRows = json_decode($entryRaw, true);
    $restoreEntry = null;
    foreach ($entryRows ?: [] as $entryRow) {
        if (($entryRow['can_restore'] ?? false) && ($entryRow['action'] ?? '') === 'update') {
            $restoreEntry = $entryRow;
            break;
        }
    }
    $restoreEntryId = (int) ($restoreEntry['id'] ?? 0);
    [$previewStatus, $previewRaw] = $restoreEntryId > 0
        ? $request('GET', "{$api}?resource=history&farm={$farm}&preview=1&id={$restoreEntryId}")
        : [0, ''];
    $restorePreview = json_decode($previewRaw, true);
    [$restoreStatus, $restoreRaw] = $restoreEntryId > 0
        ? $request('POST', "{$api}?resource=history&farm={$farm}", ['id' => $restoreEntryId])
        : [0, ''];
    $restoredHistory = json_decode($restoreRaw, true);
    $undoEntryId = (int) ($restoredHistory['undo_entry_id'] ?? 0);
    [$undoRestoreStatus, $undoRestoreRaw] = $undoEntryId > 0
        ? $request('POST', "{$api}?resource=history&farm={$farm}", ['id' => $undoEntryId])
        : [0, ''];
    $undoneHistory = json_decode($undoRestoreRaw, true);
    $restoredBackRow = null;
    if ($undoRestoreStatus === 200) {
        $stmt = $pdo->prepare("SELECT notes FROM {$tables['features']} WHERE id = ?");
        $stmt->execute([$csvAreaId]);
        $restoredBackRow = $stmt->fetch();
    }
    $check(
        'the API previews a history restore and can undo it',
        $status === 200 && $entryStatus === 200 && $previewStatus === 200
            && ($restorePreview['can_restore'] ?? false) === true
            && ($restorePreview['changes'][0]['label'] ?? '') === 'Notes'
            && $restoreStatus === 200 && $undoRestoreStatus === 200
            && is_array($restoredBackRow) && $restoredBackRow['notes'] === 'API preview note',
        "status {$status}, preview {$previewStatus}, restore {$restoreStatus}, undo {$undoRestoreStatus}, row " . json_encode($restoredBackRow),
    );
    [$historyCsvStatus, $historyCsvRaw, $historyCsvHeaders] = $request('GET', "{$api}?resource=export&farm={$farm}&type=history&entity_type=feature&entity={$csvAreaId}");
    $historyCsvHeaderText = is_array($historyCsvHeaders) ? implode(' ', $historyCsvHeaders) : (string) $historyCsvHeaders;
    $check(
        'the API exports farm history as CSV',
        $historyCsvStatus === 200 && str_contains($historyCsvRaw, 'date,type,action,summary,user')
            && str_contains($historyCsvRaw, 'Changed notes') && stripos($historyCsvHeaderText, 'text/csv') !== false,
        "status {$historyCsvStatus}, body " . substr($historyCsvRaw, 0, 100),
    );

    /* --------------------------- conflict and export ------------------------- */
    [$status, $raw] = $request('PATCH', "{$api}?resource=features&farm={$farm}&id={$csvAreaId}", [
        'name' => $csvAreaName . ' changed',
        'base_version' => 999999,
    ]);
    $stmt = $pdo->prepare("SELECT name FROM {$tables['features']} WHERE id = ?");
    $stmt->execute([$csvAreaId]);
    $stale = json_decode($raw, true);
    $check(
        'a stale area change is refused with a conflict and keeps the old row',
        $status === 409 && ($stale['code'] ?? '') === 'stale_version'
            && (string) $stmt->fetchColumn() === $csvAreaName,
        "status {$status}, body {$raw}",
    );

    [$status, $raw] = $request('GET', "{$api}?resource=farms&farm={$farm}");
    $farmsBefore = json_decode($raw, true);
    $farmBefore = is_array($farmsBefore) && $farmsBefore ? $farmsBefore[0] : null;
    if (is_array($farmBefore)) {
        [$status, $raw] = $request('PATCH', "{$api}?resource=farms&farm={$farm}&id=" . (int) $farmBefore['id'], [
            'area_unit' => 'sqm',
            'base_version' => 999999,
        ]);
        $staleFarm = json_decode($raw, true);
        $farmsAfter = json_decode($request('GET', "{$api}?resource=farms&farm={$farm}")[1], true);
        $farmAfter = is_array($farmsAfter) && $farmsAfter ? $farmsAfter[0] : null;
        $check(
            'a stale farm settings change is refused with a conflict and keeps the old unit',
            $status === 409 && ($staleFarm['code'] ?? '') === 'stale_version'
                && is_array($farmAfter) && $farmAfter['area_unit'] === $farmBefore['area_unit']
                && (int) $farmAfter['version'] === (int) $farmBefore['version'],
            "status {$status}, body {$raw}",
        );

        $farmViewsBefore = is_array($farmBefore['saved_views'] ?? null) ? $farmBefore['saved_views'] : [];
        $farmRestore = ['id' => (int) $farmBefore['id'], 'version' => (int) $farmBefore['version'], 'saved_views' => $farmViewsBefore];
        $unicodeViewName = str_repeat('田', 60);
        $viewBody = [
            'saved_views' => [
                ['id' => 'api-view-' . $suffix, 'name' => 'API view', 'lat' => -37.7, 'lng' => 144.7, 'zoom' => 15],
                ['id' => 'api-view-two-' . $suffix, 'name' => $unicodeViewName, 'lat' => -37.7, 'lng' => 144.7, 'zoom' => 15],
            ],
            'base_version' => (int) $farmBefore['version'],
        ];
        [$status, $raw] = $request('PATCH', "{$api}?resource=farms&farm={$farm}&id=" . (int) $farmBefore['id'], $viewBody);
        $savedViewFarm = json_decode($raw, true);
        $farmsWithView = json_decode($request('GET', "{$api}?resource=farms&farm={$farm}")[1], true);
        $farmWithView = is_array($farmsWithView) && $farmsWithView ? $farmsWithView[0] : null;
        $savedViews = is_array($farmWithView['saved_views'] ?? null) ? $farmWithView['saved_views'] : [];
        [$badViewStatus, $badViewRaw] = $request('PATCH', "{$api}?resource=farms&farm={$farm}&id=" . (int) $farmBefore['id'], [
            'saved_views' => [['name' => 'Bad', 'lat' => 99, 'lng' => 0, 'zoom' => 12]],
            'base_version' => (int) ($savedViewFarm['version'] ?? 0),
        ]);
        $check(
            'the API saves map views with long Unicode names and refuses a bad position',
            $status === 200 && count($savedViews) === 2 && ($savedViews[0]['name'] ?? '') === 'API view'
                && ($savedViews[1]['name'] ?? '') === $unicodeViewName
                && abs((float) ($savedViews[0]['lat'] ?? 0) + 37.7) < 1e-9
                && (int) ($savedViews[0]['zoom'] ?? 0) === 15 && $badViewStatus === 400,
            "status {$status}, views " . count($savedViews) . ", bad {$badViewStatus}, body {$badViewRaw}",
        );
    } else {
        $check('a stale farm settings change is refused with a conflict and keeps the old unit', false, 'no farm found');
    }

    [$status, $raw] = $request('GET', "{$api}?resource=export&farm={$farm}&type=animals");
    $check(
        'the API exports animals as CSV',
        $status === 200 && str_contains($raw, 'eid,name,species') && str_contains($raw, $csvEid),
        "status {$status}, body " . substr($raw, 0, 80),
    );
    [$status, $raw] = $request('GET', "{$api}?resource=export&farm={$farm}&type=areas");
    $check(
        'the API exports areas as CSV',
        $status === 200 && str_contains($raw, 'name,category,geometry_type') && str_contains($raw, $csvAreaName),
        "status {$status}, body " . substr($raw, 0, 80),
    );
    [$status, $raw] = $request('GET', "{$api}?resource=export&farm={$farm}&type=reminders");
    $check(
        'the API exports reminders with repeat days as CSV',
        $status === 200 && str_contains($raw, 'title,kind,due_on,repeat_days'),
        "status {$status}, body " . substr($raw, 0, 80),
    );
    [$status, $raw, $headers] = $request('GET', "{$api}?resource=export&farm={$farm}&type=calendar");
    $headerText = is_array($headers) ? implode(' ', $headers) : (string) $headers;
    $check(
        'the API exports a calendar file for reminders',
        $status === 200 && str_contains($raw, 'BEGIN:VCALENDAR') && str_contains($raw, 'END:VCALENDAR')
            && stripos($headerText, 'text/calendar') !== false,
        "status {$status}, body " . substr($raw, 0, 80),
    );
} catch (Throwable $error) {
    $check('the check completes', false, $error->getMessage());
} finally {
    $pdo->prepare("DELETE FROM {$tables['animal_records']} WHERE farm_id = ? AND (note = ? OR animal_id IN (SELECT id FROM {$tables['livestock']} WHERE farm_id = ? AND eid IN (?, ?)))")
        ->execute([$farm, $bulkNote, $farm, $opEid, $secondEid]);
    $pdo->prepare("DELETE FROM {$tables['reminders']} WHERE farm_id = ? AND title = ?")->execute([$farm, $reminderTitle]);
    $pdo->prepare("DELETE FROM {$tables['records']} WHERE farm_id = ? AND note = ?")->execute([$farm, $waterNote]);
    $pdo->prepare("DELETE FROM {$tables['livestock']} WHERE farm_id = ? AND eid IN (?, ?, ?, ?)")
        ->execute([$farm, $opEid, $secondEid, $csvEid, $badEid]);
    $pdo->prepare("DELETE FROM {$tables['features']} WHERE farm_id = ? AND name = ?")->execute([$farm, $csvAreaName]);
    $pdo->prepare("DELETE FROM {$tables['features']} WHERE farm_id = ? AND name = ?")
        ->execute([$farm, $csvAreaName . ' changed']);
    $pdo->prepare("DELETE FROM {$tables['features']} WHERE farm_id = ? AND name = ?")->execute([$farm, $geoAreaName]);
    if (is_array($farmRestore)) {
        $pdo->prepare("UPDATE {$tables['farms']} SET saved_views = ?, version = ? WHERE id = ?")
            ->execute([
                json_encode($farmRestore['saved_views'], JSON_UNESCAPED_SLASHES),
                $farmRestore['version'],
                $farmRestore['id'],
            ]);
    }
    $pdo->prepare("DELETE FROM {$tables['client_ops']} WHERE farm_id = ? AND op_id = ?")->execute([$farm, $opId]);
    $pdo->prepare("DELETE FROM {$tables['history']} WHERE farm_id = ? AND id > ?")->execute([$farm, $historyWatermark]);

    foreach ($tables as $name => $table) {
        $after = (int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        $check(
            "the check leaves the {$name} count unchanged",
            $after === $countsBefore[$name],
            "before {$countsBefore[$name]}, after {$after}",
        );
    }
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'FOLLOWUPS API ', count($checks) - $failed, '/', count($checks), ' ', $failed ? 'FAIL' : 'PASS', "\n";
exit($failed ? 1 : 0);
