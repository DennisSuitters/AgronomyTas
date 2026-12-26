<?php
declare(strict_types=1);

/*
 * Real-API check for an atomic area split.
 * Run: php tests/area-divide-api-check.php
 *
 * It creates a temporary area, checks a failed split, then divides the area.
 * It verifies the parts, their areas and the history, and removes everything
 * it created.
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
$features = "`{$prefix}features`";
$livestock = "`{$prefix}livestock`";
$history = "`{$prefix}history`";
$records = "`{$prefix}records`";
$photos = "`{$prefix}photos`";
$name = 'Atomic divide check ' . bin2hex(random_bytes(4));
$createdId = 0;
$recordId = 0;
$photoId = 0;

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' :: ' . $detail);
};

$request = static function (string $method, string $url, ?array $body = null) use (&$authCookie, &$authCsrf): array {
    $headerText = "Content-Type: application/json\r\nX-Farm-Request: 1\r\n";
    if ($authCookie !== '') {
        $headerText .= 'Cookie: ' . $authCookie . "\r\n";
    }
    if ($authCsrf !== '') {
        $headerText .= 'X-Farm-CSRF: ' . $authCsrf . "\r\n";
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
    return [$status, $raw === false ? '' : $raw];
};

$featureCount = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM {$features}")->fetchColumn();
$animalCount = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM {$livestock}")->fetchColumn();
$historyCount = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM {$history}")->fetchColumn();

try {
    $baselineFeatures = $featureCount();
    $baselineAnimals = $animalCount();
    $baselineHistory = $historyCount();
    $animalIds = [];
    $points = [
        [-37.6500, 144.7400],
        [-37.6500, 144.7420],
        [-37.6520, 144.7420],
        [-37.6520, 144.7400],
    ];
    $left = [
        [-37.6500, 144.7400],
        [-37.6500, 144.7410],
        [-37.6520, 144.7410],
        [-37.6520, 144.7400],
    ];

    [$status, $raw] = $request('POST', "{$api}?resource=features&farm={$farm}", [
        'name' => $name,
        'category' => 'pasture',
        'crop_type' => '',
        'fence_type' => 'Electric',
        'color' => '#8a9a5b',
        'notes' => 'Temporary check area.',
        'points' => $points,
        'gates' => [['at' => 0.25, 'width' => 2.4, 'swing' => 'in', 'hinge' => 'left']],
    ]);
    $payload = json_decode($raw, true);
    $createdId = (int) ($payload['id'] ?? 0);
    $originalArea = (float) ($payload['area_sqm'] ?? 0);
    $check('the API creates a temporary area', $status === 201 && $createdId > 0, "status {$status}, body {$raw}");
    $check('the temporary area has an area', $originalArea > 0, (string) $originalArea);
    $check('the area keeps its boundary fence type', ($payload['fence_type'] ?? '') === 'Electric', (string) ($payload['fence_type'] ?? ''));
    $stmt = $pdo->prepare("SELECT fence_type FROM {$features} WHERE id = ?");
    $stmt->execute([$createdId]);
    $check('the boundary fence type is stored', $stmt->fetchColumn() === 'Electric');
    $historyAfterCreate = $historyCount();
    $historyAfterCreateId = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM {$history}")->fetchColumn();
    $check('the temporary area is active', $createdId > 0 && $featureCount() === $baselineFeatures + 1);

    [$status, $raw] = $request('POST', "{$api}?resource=divide&farm={$farm}", [
        'feature_id' => $createdId,
        'pieces' => [
            [
                'name' => $name . ' 1',
                'category' => 'pasture',
                'crop_type' => '',
                'fence_type' => '',
                'color' => '#8a9a5b',
                'notes' => '',
                'points' => $left,
            ],
            [
                'name' => $name . ' 2',
                'category' => 'pasture',
                'crop_type' => '',
                'fence_type' => '',
                'color' => '#8a9a5b',
                'notes' => '',
                'points' => [[-37.6500, 144.7410], [-37.6520, 144.7420]],
            ],
        ],
    ]);
    $check('an invalid part fails the split', $status === 400, "status {$status}, body {$raw}");

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$features} WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$createdId]);
    $check('the original area stays active', (int) $stmt->fetchColumn() === 1);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$features} WHERE name LIKE ?");
    $stmt->execute([$name . ' %']);
    $check('no parts are created', (int) $stmt->fetchColumn() === 0);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$features} WHERE name LIKE ? AND deleted_at IS NOT NULL");
    $stmt->execute([$name . ' %']);
    $check('no parts are left in the bin', (int) $stmt->fetchColumn() === 0);
    $check('the failed split adds no history', $historyCount() === $historyAfterCreate, "before {$historyAfterCreate}, after " . $historyCount());

    $insideEid = 'ATOMIC-' . bin2hex(random_bytes(3)) . '-IN';
    $outsideEid = 'ATOMIC-' . bin2hex(random_bytes(3)) . '-OUT';
    foreach ([
        [$insideEid, 'Inside animal', -37.6510, 144.7405],
        [$outsideEid, 'Outside animal', -37.6600, 144.7500],
    ] as [$eid, $animalName, $lat, $lng]) {
        [$status, $raw] = $request('POST', "{$api}?resource=livestock&farm={$farm}", [
            'eid' => $eid,
            'name' => $animalName,
            'species' => 'Cattle',
            'sex' => 'female',
            'dob' => '',
            'weight_kg' => null,
            'health' => 'healthy',
            'health_notes' => '',
            'area_id' => $createdId,
            'lat' => $lat,
            'lng' => $lng,
        ]);
        $animal = json_decode($raw, true);
        $animalIds[] = (int) ($animal['id'] ?? 0);
        $check('the API creates ' . $animalName, $status === 201 && (int) ($animal['id'] ?? 0) > 0, "status {$status}, body {$raw}");
    }

    // A record and a photo have no position. They must follow the first part.
    $stmt = $pdo->prepare(
        "INSERT INTO {$records} (farm_id, feature_id, kind, record_date, note)
         VALUES (?, ?, 'grazing', '2026-01-02', 'Divide extra check')"
    );
    $stmt->execute([$farm, $createdId]);
    $recordId = (int) $pdo->lastInsertId();
    $stmt = $pdo->prepare(
        "INSERT INTO {$photos} (farm_id, entity_type, entity_id, caption, data_url)
         VALUES (?, 'feature', ?, 'Divide photo check', ?)"
    );
    $stmt->execute([$farm, $createdId, 'data:image/png;base64,iVBORw0KGgo=']);
    $photoId = (int) $pdo->lastInsertId();

    [$status, $raw] = $request('POST', "{$api}?resource=divide&farm={$farm}", [
        'feature_id' => $createdId,
        'pieces' => [
            [
                'name' => $name . ' 1',
                'category' => 'pasture',
                'crop_type' => '',
                'fence_type' => '',
                'color' => '#8a9a5b',
                'notes' => '',
                'points' => $left,
            ],
            [
                'name' => $name . ' 2',
                'category' => 'pasture',
                'crop_type' => '',
                'fence_type' => '',
                'color' => '#8a9a5b',
                'notes' => '',
                'points' => [
                    [-37.6500, 144.7410],
                    [-37.6500, 144.7420],
                    [-37.6520, 144.7420],
                    [-37.6520, 144.7410],
                ],
            ],
        ],
    ]);
    $split = json_decode($raw, true);
    $pieces = is_array($split['features'] ?? null) ? $split['features'] : [];
    $check('a valid split commits', $status === 201 && count($pieces) === 2, "status {$status}, body {$raw}");

    $stmt = $pdo->prepare("SELECT deleted_at FROM {$features} WHERE id = ?");
    $stmt->execute([$createdId]);
    $check('the original moves to the bin', $stmt->fetchColumn() !== null);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$features} WHERE name LIKE ? AND deleted_at IS NULL");
    $stmt->execute([$name . ' %']);
    $check('two parts are active', (int) $stmt->fetchColumn() === 2);

    $pieceIds = array_map(static fn (array $piece): int => (int) $piece['id'], $pieces);
    $pieceNames = array_map(static fn (array $piece): string => (string) $piece['name'], $pieces);
    $pieceAreas = array_map(static fn (array $piece): float => (float) $piece['area_sqm'], $pieces);
    $piecePoints = array_map(static fn (array $piece): array => is_array($piece['points'] ?? null) ? $piece['points'] : [], $pieces);
    $check('the parts have the expected names', $pieceNames === [$name . ' 1', $name . ' 2'], implode(', ', $pieceNames));
    $check(
        'every part has a polygon',
        count($piecePoints) === 2 && count($piecePoints[0]) >= 3 && count($piecePoints[1]) >= 3,
        json_encode(array_map('count', $piecePoints)),
    );
    $check(
        'every part has an area',
        count($pieceAreas) === 2 && $pieceAreas[0] > 0 && $pieceAreas[1] > 0,
        implode(', ', $pieceAreas),
    );
    $check(
        'the parts keep the original area',
        abs(array_sum($pieceAreas) - $originalArea) <= max(1, $originalArea * 0.005),
        'original ' . $originalArea . ', parts ' . array_sum($pieceAreas),
    );
    $half = $originalArea / 2;
    $check(
        'each part has half of the original area',
        count($pieceAreas) === 2
            && abs($pieceAreas[0] - $half) <= max(1, $half * 0.02)
            && abs($pieceAreas[1] - $half) <= max(1, $half * 0.02),
        'half ' . $half . ', parts ' . implode(', ', $pieceAreas),
    );

    $stmt = $pdo->prepare("SELECT id, name, area_sqm, deleted_at FROM {$features} WHERE id IN (?, ?)");
    $stmt->execute($pieceIds);
    $stored = [];
    foreach ($stmt->fetchAll() as $row) {
        $stored[(int) $row['id']] = $row;
    }
    $storedOk = count($stored) === 2;
    foreach ($pieceIds as $index => $pieceId) {
        $row = $stored[$pieceId] ?? null;
        if (!$row || $row['deleted_at'] !== null || $row['name'] !== $pieceNames[$index]) {
            $storedOk = false;
            break;
        }
        if (abs((float) $row['area_sqm'] - $pieceAreas[$index]) > 0.01) {
            $storedOk = false;
            break;
        }
    }
    $check('the parts are stored with their areas', $storedOk, json_encode($stored));

    $partGates = array_map(
        static fn (array $piece): array => is_array($piece['gates'] ?? null) ? $piece['gates'] : [],
        $pieces,
    );
    $keptGates = array_merge([], ...$partGates);
    $check(
        'a gate stays with a part of the split',
        count($keptGates) === 1 && abs((float) ($keptGates[0]['width'] ?? 0) - 2.4) < 0.001,
        json_encode($partGates),
    );

    $historyIds = array_merge([$createdId], $pieceIds);
    $placeholders = implode(',', array_fill(0, count($historyIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT entity_id, action, summary FROM {$history}
         WHERE id > ? AND entity_type = 'feature' AND entity_id IN ({$placeholders})
         ORDER BY id"
    );
    $stmt->execute(array_merge([$historyAfterCreateId], $historyIds));
    $featureHistory = $stmt->fetchAll();
    $check('the split writes two feature history rows', count($featureHistory) === 2, json_encode($featureHistory));
    $deleteSummary = '';
    $divideSummary = '';
    $pieceCreateRows = 0;
    foreach ($featureHistory as $row) {
        if ((int) $row['entity_id'] === $createdId && $row['action'] === 'delete') {
            $deleteSummary = (string) $row['summary'];
        }
        if ((int) $row['entity_id'] === $createdId && $row['action'] === 'divide') {
            $divideSummary = (string) $row['summary'];
        }
        if (in_array((int) $row['entity_id'], $pieceIds, true) && $row['action'] === 'create') {
            $pieceCreateRows += 1;
        }
    }
    $check(
        'the original delete is written to history',
        str_starts_with($deleteSummary, 'Moved area ' . $name . ' to the bin'),
        $deleteSummary,
    );
    $check(
        'the split writes one divide row',
        $divideSummary === 'Divided ' . $name . ' into 2 parts.',
        $divideSummary,
    );
    $check('the parts do not add their own create rows', $pieceCreateRows === 0, (string) $pieceCreateRows);
    $check('the split adds history', $historyCount() > $historyAfterCreate);

    $firstPartId = (int) ($pieceIds[0] ?? 0);
    $stmt = $pdo->prepare("SELECT feature_id FROM {$records} WHERE id = ?");
    $stmt->execute([$recordId]);
    $check('a record moves to the first part', (int) $stmt->fetchColumn() === $firstPartId, (string) $firstPartId);
    $stmt = $pdo->prepare("SELECT entity_id FROM {$photos} WHERE id = ?");
    $stmt->execute([$photoId]);
    $check('a photo moves to the first part', (int) $stmt->fetchColumn() === $firstPartId, (string) $firstPartId);
    $stmt = $pdo->prepare("SELECT eid, area_id FROM {$livestock} WHERE eid IN (?, ?)");
    $stmt->execute([$insideEid, $outsideEid]);
    $byEid = [];
    foreach ($stmt->fetchAll() as $row) {
        $byEid[$row['eid']] = $row;
    }
    $check(
        'an animal inside a part moves to it',
        isset($byEid[$insideEid]) && in_array((int) $byEid[$insideEid]['area_id'], $pieceIds, true),
        json_encode($byEid[$insideEid] ?? null),
    );
    $check(
        'an animal outside all parts is unassigned',
        isset($byEid[$outsideEid]) && $byEid[$outsideEid]['area_id'] === null,
        json_encode($byEid[$outsideEid] ?? null),
    );
    $check(
        'the split reports the moved and unassigned counts',
        ($split['moved_animals'] ?? null) === 1 && ($split['unassigned_animals'] ?? null) === 1,
        json_encode(['moved' => $split['moved_animals'] ?? null, 'unassigned' => $split['unassigned_animals'] ?? null]),
    );
} catch (Throwable $error) {
    $check('the check completes', false, $error->getMessage());
} finally {
    if ($recordId > 0) {
        $pdo->exec("DELETE FROM {$records} WHERE id = {$recordId}");
    }
    if ($photoId > 0) {
        $pdo->exec("DELETE FROM {$photos} WHERE id = {$photoId}");
    }
    $animalIds = array_values(array_filter($animalIds, static fn (int $id): bool => $id > 0));
    if ($animalIds) {
        $list = implode(',', $animalIds);
        $pdo->exec("DELETE FROM {$history} WHERE entity_type = 'animal' AND entity_id IN ({$list})");
        $pdo->exec("DELETE FROM {$livestock} WHERE id IN ({$list})");
    }
    $stmt = $pdo->prepare("SELECT id FROM {$features} WHERE name LIKE ?");
    $stmt->execute([$name . '%']);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    if ($ids) {
        $list = implode(',', $ids);
        $pdo->exec("DELETE FROM {$history} WHERE entity_type = 'feature' AND entity_id IN ({$list})");
        $pdo->exec("DELETE FROM {$features} WHERE id IN ({$list})");
    }
    $check('the feature count is unchanged', $featureCount() === $baselineFeatures, "before {$baselineFeatures}, after " . $featureCount());
    $check('the animal count is unchanged', $animalCount() === $baselineAnimals, "before {$baselineAnimals}, after " . $animalCount());
    $check('the check leaves no history rows', $historyCount() === $baselineHistory, "before {$baselineHistory}, after " . $historyCount());
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'AREA DIVIDE API ', count($checks) - $failed, '/', count($checks), ' ', $failed ? 'FAIL' : 'PASS', "\n";
exit($failed ? 1 : 0);
