<?php
declare(strict_types=1);

/*
 * Real-API check for merging two areas.
 * Run: php tests/merge-api-check.php
 *
 * It makes two areas that share one edge, puts animals and a record in them,
 * merges the areas and checks the result. It removes everything it created.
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
$name = 'Merge check ' . bin2hex(random_bytes(4));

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

$createdIds = [];
$animalIds = [];
$recordId = 0;
$mergedId = 0;

try {
    // Two halves of one square. The shared edge runs from north to south.
    $west = [
        [-37.6500, 144.7400],
        [-37.6500, 144.7410],
        [-37.6520, 144.7410],
        [-37.6520, 144.7400],
    ];
    $east = [
        [-37.6500, 144.7410],
        [-37.6500, 144.7420],
        [-37.6520, 144.7420],
        [-37.6520, 144.7410],
    ];
    $westId = 0;
    $eastId = 0;
    $westArea = 0.0;
    $eastArea = 0.0;
    foreach ([['West', $west], ['East', $east]] as [$side, $points]) {
        [$status, $raw] = $request('POST', "{$api}?resource=features&farm={$farm}", [
            'name' => $name . ' ' . $side,
            'category' => 'pasture',
            'crop_type' => '',
            'fence_type' => 'Electric',
            'color' => '#8a9a5b',
            'notes' => 'Temporary merge check area.',
            'points' => $points,
            'gates' => $side === 'West'
                ? [['at' => 0.1, 'width' => 3.0, 'swing' => 'in', 'hinge' => 'left']]
                : [],
        ]);
        $payload = json_decode($raw, true);
        $id = (int) ($payload['id'] ?? 0);
        $createdIds[] = $id;
        $check("the API creates the {$side} area", $status === 201 && $id > 0, "status {$status}, body {$raw}");
        if ($side === 'West') {
            $westId = $id;
            $westArea = (float) ($payload['area_sqm'] ?? 0);
        } else {
            $eastId = $id;
            $eastArea = (float) ($payload['area_sqm'] ?? 0);
        }
    }

    foreach ([['W1', $westId], ['W2', $westId], ['E1', $eastId]] as [$tag, $areaId]) {
        [$status, $raw] = $request('POST', "{$api}?resource=livestock&farm={$farm}", [
            'eid' => 'MERGE-' . $tag . '-' . bin2hex(random_bytes(3)),
            'name' => 'Merge animal ' . $tag,
            'species' => 'Cattle',
            'sex' => 'female',
            'dob' => '',
            'weight_kg' => null,
            'health' => 'healthy',
            'health_notes' => '',
            'area_id' => $areaId,
            'lat' => -37.6510,
            'lng' => 144.7410,
        ]);
        $animalIds[] = (int) (json_decode($raw, true)['id'] ?? 0);
        $check("the API puts an animal in the {$tag} area", $status === 201, "status {$status}, body {$raw}");
    }

    $stmt = $pdo->prepare(
        "INSERT INTO {$records} (farm_id, feature_id, kind, record_date, note)
         VALUES (?, ?, 'grazing', '2026-01-02', 'Merge extra check')"
    );
    $stmt->execute([$farm, $westId]);
    $recordId = (int) $pdo->lastInsertId();

    // The joined ring keeps the north and south points of the shared edge.
    $ring = [
        [-37.6500, 144.7400],
        [-37.6500, 144.7410],
        [-37.6500, 144.7420],
        [-37.6520, 144.7420],
        [-37.6520, 144.7410],
        [-37.6520, 144.7400],
    ];

    // The server must build the outline, so a shape that does not match the
    // two areas is refused.
    $wrong = $ring;
    $wrong[1][1] += 0.004;
    [$status, $raw] = $request('POST', "{$api}?resource=merge&farm={$farm}", [
        'feature_ids' => [$westId, $eastId],
        'name' => $name . ' wrong',
        'points' => $wrong,
    ]);
    $check('a mismatched outline is refused', $status === 400, "status {$status}, body {$raw}");
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$features} WHERE id IN (?, ?) AND deleted_at IS NULL");
    $stmt->execute([$westId, $eastId]);
    $check('the refused merge keeps the areas', (int) $stmt->fetchColumn() === 2);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$features} WHERE name = ?");
    $stmt->execute([$name . ' wrong']);
    $check('the refused merge adds no area', (int) $stmt->fetchColumn() === 0);

    [$status, $raw] = $request('POST', "{$api}?resource=merge&farm={$farm}", [
        'feature_ids' => [$westId, $eastId],
        'name' => $name . ' joined',
        'points' => $ring,
    ]);
    $payload = json_decode($raw, true);
    $merged = $payload['feature'] ?? null;
    $mergedId = (int) ($merged['id'] ?? 0);
    $createdIds[] = $mergedId;
    $check('the API merges two areas', $status === 201 && $mergedId > 0, "status {$status}, body {$raw}");
    $check(
        'the merged area has the combined area',
        $merged !== null && $westArea > 0 && $eastArea > 0
            && abs((float) ($merged['area_sqm'] ?? 0) - ($westArea + $eastArea)) < ($westArea + $eastArea) * 0.001,
        (string) ($merged['area_sqm'] ?? 0),
    );
    $check('the merged area keeps the name', ($merged['name'] ?? '') === $name . ' joined', (string) ($merged['name'] ?? ''));
    $check(
        'the merge reports the source ids',
        ($payload['merged_ids'] ?? []) === [$westId, $eastId],
        json_encode($payload['merged_ids'] ?? []),
    );
    $check('the merge reports the moved animals', (int) ($payload['moved_animals'] ?? 0) === 3, (string) ($payload['moved_animals'] ?? ''));

    $keptGates = is_array($merged['gates'] ?? null) ? $merged['gates'] : [];
    $check(
        'a gate keeps its place on the merged area',
        count($keptGates) === 1 && abs((float) ($keptGates[0]['width'] ?? 0) - 3.0) < 0.001,
        json_encode($keptGates),
    );

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM {$features} WHERE id IN (?, ?) AND deleted_at IS NOT NULL"
    );
    $stmt->execute([$westId, $eastId]);
    $check('the source areas move to the bin', (int) $stmt->fetchColumn() === 2);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$livestock} WHERE id IN (?, ?, ?) AND area_id = ?");
    $stmt->execute([...$animalIds, $mergedId]);
    $check('the animals move to the merged area', (int) $stmt->fetchColumn() === 3);

    $stmt = $pdo->prepare("SELECT feature_id FROM {$records} WHERE id = ?");
    $stmt->execute([$recordId]);
    $check('the records move to the merged area', (int) $stmt->fetchColumn() === $mergedId);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$history} WHERE entity_type = 'feature' AND action = 'merge' AND entity_id = ?");
    $stmt->execute([$mergedId]);
    $check('the merge is written to history once', (int) $stmt->fetchColumn() === 1);

    [$status] = $request('POST', "{$api}?resource=merge&farm={$farm}", [
        'feature_ids' => [$westId],
        'points' => $ring,
    ]);
    $check('one area cannot be merged', $status === 400, "status {$status}");

    [$status] = $request('POST', "{$api}?resource=merge&farm={$farm}", [
        'feature_ids' => [$westId, $eastId],
        'points' => $ring,
    ]);
    $check('an area in the bin cannot be merged again', $status === 404, "status {$status}");

    // Partial shared edge: one area is next to half of another area's side.
    $partialIds = [];
    foreach ([['Partial A', [[-37.6700, 144.7600], [-37.6700, 144.7640], [-37.6680, 144.7640], [-37.6680, 144.7600]]],
              ['Partial B', [[-37.6700, 144.7640], [-37.6700, 144.7660], [-37.6690, 144.7660], [-37.6690, 144.7640]]]] as [$partName, $points]) {
        [$partStatus, $partRaw] = $request('POST', "{$api}?resource=features&farm={$farm}", [
            'name' => $name . ' ' . $partName, 'category' => 'pasture', 'points' => $points,
        ]);
        $partId = (int) (json_decode($partRaw, true)['id'] ?? 0);
        $createdIds[] = $partId;
        $partialIds[] = $partId;
    }
    $partialRing = [
        [-37.6700, 144.7600], [-37.6700, 144.7640], [-37.6700, 144.7660],
        [-37.6690, 144.7660], [-37.6690, 144.7640], [-37.6680, 144.7640], [-37.6680, 144.7600],
    ];
    [$partialStatus, $partialRaw] = $request('POST', "{$api}?resource=merge&farm={$farm}", [
        'feature_ids' => $partialIds, 'name' => $name . ' partial joined', 'points' => $partialRing,
    ]);
    $partialPayload = json_decode($partialRaw, true);
    $partialMergedId = (int) ($partialPayload['feature']['id'] ?? 0);
    $createdIds[] = $partialMergedId;
    $check(
        'the API merges two areas that share only part of an edge',
        $partialStatus === 201 && $partialMergedId > 0
            && (float) ($partialPayload['feature']['area_sqm'] ?? 0) > 0,
        "status {$partialStatus}, body {$partialRaw}",
    );

    // A small gap between two areas closes when the request asks for it.
    $gapIds = [];
    $gapLat = -37.6800;
    $gapLng = 144.7700;
    foreach ([['Gap A', $gapLng], ['Gap B', $gapLng + 0.002006]] as [$gapName, $startLng]) {
        [$gapCreateStatus, $gapRaw] = $request('POST', "{$api}?resource=features&farm={$farm}", [
            'name' => $name . ' ' . $gapName, 'category' => 'pasture',
            'points' => [[$gapLat, $startLng], [$gapLat, $startLng + 0.002], [$gapLat + 0.002, $startLng + 0.002], [$gapLat + 0.002, $startLng]],
        ]);
        $gapId = (int) (json_decode($gapRaw, true)['id'] ?? 0);
        $createdIds[] = $gapId;
        $gapIds[] = $gapId;
    }
    $gapRing = [
        [$gapLat, $gapLng], [$gapLat, $gapLng + 0.002003], [$gapLat, $gapLng + 0.004006],
        [$gapLat + 0.002, $gapLng + 0.004006], [$gapLat + 0.002, $gapLng + 0.002003], [$gapLat + 0.002, $gapLng],
    ];
    [$gapStatus, $gapRaw] = $request('POST', "{$api}?resource=merge&farm={$farm}", [
        'feature_ids' => $gapIds, 'name' => $name . ' gap joined', 'points' => $gapRing, 'gap' => 1,
    ]);
    $gapPayload = json_decode($gapRaw, true);
    $gapMergedId = (int) ($gapPayload['feature']['id'] ?? 0);
    $createdIds[] = $gapMergedId;
    $check(
        'the API closes a small gap and merges the two areas',
        $gapStatus === 201 && $gapMergedId > 0 && (float) ($gapPayload['feature']['area_sqm'] ?? 0) > 0,
        "status {$gapStatus}, body {$gapRaw}",
    );

    // A fence is not an area.
    [$status, $raw] = $request('POST', "{$api}?resource=features&farm={$farm}", [
        'name' => $name . ' fence',
        'category' => 'fence',
        'crop_type' => '',
        'fence_type' => 'Electric',
        'color' => '#b06a2c',
        'notes' => '',
        'points' => [[-37.6600, 144.7500], [-37.6600, 144.7510]],
    ]);
    $fenceId = (int) (json_decode($raw, true)['id'] ?? 0);
    $createdIds[] = $fenceId;
    [$status] = $request('POST', "{$api}?resource=merge&farm={$farm}", [
        'feature_ids' => [$fenceId, $mergedId],
        'points' => $ring,
    ]);
    $check('a fence cannot be merged into an area', $status === 400, "status {$status}");
} finally {
    $ids = array_values(array_filter($createdIds));
    if ($ids) {
        $list = implode(',', array_map('intval', $ids));
        $pdo->exec("DELETE FROM {$history} WHERE entity_type = 'feature' AND entity_id IN ({$list})");
        $pdo->exec("DELETE FROM {$records} WHERE feature_id IN ({$list})");
        $pdo->exec("DELETE FROM {$photos} WHERE entity_type = 'feature' AND entity_id IN ({$list})");
        $pdo->exec("DELETE FROM {$features} WHERE id IN ({$list})");
    }
    $animalIds = array_values(array_filter($animalIds));
    if ($animalIds) {
        $list = implode(',', array_map('intval', $animalIds));
        $pdo->exec("DELETE FROM {$history} WHERE entity_type IN ('animal', 'livestock') AND entity_id IN ({$list})");
        $pdo->exec("DELETE FROM {$livestock} WHERE id IN ({$list})");
    }
    if ($recordId > 0) {
        $pdo->exec("DELETE FROM {$records} WHERE id = {$recordId}");
    }
}

$failed = array_values(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n\n";
echo 'MERGE API ', count($checks) - count($failed), '/', count($checks), $failed ? ' FAIL' : ' PASS', "\n";
exit($failed ? 1 : 0);
