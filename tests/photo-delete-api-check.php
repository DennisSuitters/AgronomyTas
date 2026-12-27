<?php
declare(strict_types=1);

/*
 * Real-API check for photo delete.
 * Run: php tests/photo-delete-api-check.php
 *
 * It adds one photo through the HTTP API, deletes it through the API, checks
 * the row and history, then removes everything it created.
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

$photos = "`{$prefix}photos`";
$history = "`{$prefix}history`";
$livestock = "`{$prefix}livestock`";
$features = "`{$prefix}features`";
$createdId = 0;
$historyBaseline = 0;
$historyWatermark = 0;
$photoBaseline = 0;
$caption = 'API delete check';

try {
    $historyBaseline = (int) $pdo->query("SELECT COUNT(*) FROM {$history}")->fetchColumn();
    $historyWatermark = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM {$history}")->fetchColumn();
    $photoBaseline = (int) $pdo->query("SELECT COUNT(*) FROM {$photos}")->fetchColumn();

    $entityId = $pdo->query("SELECT id FROM {$livestock} WHERE farm_id = {$farm} AND deleted_at IS NULL ORDER BY id LIMIT 1")->fetchColumn();
    $entityType = 'animal';
    if ($entityId === false) {
        $entityId = $pdo->query("SELECT id FROM {$features} WHERE farm_id = {$farm} AND deleted_at IS NULL ORDER BY id LIMIT 1")->fetchColumn();
        $entityType = 'feature';
    }
    if ($entityId === false) {
        throw new RuntimeException('No area or animal is available for the check.');
    }
    $entityId = (int) $entityId;

    $dataUrl = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    [$status, $raw] = $request('POST', "{$api}?resource=photos&farm={$farm}", [
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'caption' => $caption,
        'data_url' => $dataUrl,
        'thumb_url' => $dataUrl,
    ]);
    $payload = json_decode($raw, true);
    $createdId = (int) ($payload['id'] ?? 0);
    $check(
        'the API adds a photo',
        $status === 201 && $createdId > 0 && ($payload['version'] ?? 0) === 1,
        "status {$status}, body {$raw}",
    );

    $row = $createdId > 0
        ? $pdo->query("SELECT id, entity_type, entity_id, caption, thumb_url FROM {$photos} WHERE id = {$createdId}")->fetch()
        : false;
    $check('the photo row is stored', is_array($row), 'row not found');
    $check('the caption and thumbnail are stored', is_array($row) && $row['caption'] === $caption && str_starts_with((string) $row['thumb_url'], 'data:image/jpeg;base64,'));

    $entityQuery = http_build_query([
        'resource' => 'photos',
        'farm' => $farm,
        'entity_type' => $entityType,
        'entity' => $entityId,
    ]);
    [$status, $raw] = $request('GET', "{$api}?{$entityQuery}");
    $list = json_decode($raw, true);
    $listed = is_array($list) && array_filter($list, static fn (array $item): bool => (int) $item['id'] === $createdId);
    $check('the API lists the new photo', $status === 200 && (bool) $listed, "status {$status}");

    $stmt = $pdo->prepare("SELECT summary FROM {$history} WHERE id > ? AND entity_type = 'photo' AND entity_id = ? AND action = 'photo' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$historyWatermark, $createdId]);
    $summary = (string) $stmt->fetchColumn();
    $check('the add is written to history', str_starts_with($summary, 'Added a photo'), $summary);

    [$status, $raw] = $request('PATCH', "{$api}?resource=photos&farm={$farm}&id={$createdId}", [
        'caption' => 'Stale caption',
        'base_version' => 999999,
    ]);
    $stalePhoto = json_decode($raw, true);
    $captionRow = $pdo->query("SELECT caption, version FROM {$photos} WHERE id = {$createdId}")->fetch();
    $check(
        'a stale photo caption is refused with a conflict and keeps the old caption',
        $status === 409 && ($stalePhoto['code'] ?? '') === 'stale_version'
            && is_array($captionRow) && $captionRow['caption'] === $caption
            && (int) $captionRow['version'] === 1,
        "status {$status}, body {$raw}",
    );

    [$status, $raw] = $request('PATCH', "{$api}?resource=photos&farm={$farm}&id={$createdId}", [
        'caption' => 'Updated caption',
        'base_version' => 1,
    ]);
    $captionUpdate = json_decode($raw, true);
    $captionRow = $pdo->query("SELECT caption, version FROM {$photos} WHERE id = {$createdId}")->fetch();
    $check(
        'a photo caption saves with its base version',
        $status === 200 && ($captionUpdate['caption'] ?? '') === 'Updated caption'
            && ($captionUpdate['version'] ?? 0) === 2
            && is_array($captionRow) && $captionRow['caption'] === 'Updated caption'
            && (int) $captionRow['version'] === 2,
        "status {$status}, body {$raw}",
    );

    $storedPath = $pdo->query("SELECT file_path FROM {$photos} WHERE id = {$createdId}")->fetchColumn();
    $storedFile = is_string($storedPath) && str_starts_with($storedPath, 'uploads/photos/')
        ? dirname(__DIR__) . '/' . $storedPath : '';
    [$status, $raw] = $request('DELETE', "{$api}?resource=photos&farm={$farm}&id={$createdId}");
    $check('the API deletes the photo', $status === 204, "status {$status}, body {$raw}");

    $rowCount = (int) $pdo->query("SELECT COUNT(*) FROM {$photos} WHERE id = {$createdId}")->fetchColumn();
    $check(
        'deleting the photo removes its row and file',
        $rowCount === 0 && $storedFile !== '' && !is_file($storedFile),
        json_encode(['rows' => $rowCount, 'file' => $storedFile, 'exists' => $storedFile !== '' && is_file($storedFile)]),
    );

    $stmt = $pdo->prepare("SELECT summary FROM {$history} WHERE id > ? AND entity_type = 'photo' AND entity_id = ? AND action = 'photo-delete' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$historyWatermark, $createdId]);
    $summary = (string) $stmt->fetchColumn();
    $check('the delete is written to history', $summary === 'Deleted a photo.', $summary);

    [$status, $raw] = $request('GET', "{$api}?{$entityQuery}");
    $list = json_decode($raw, true);
    $listed = is_array($list) && array_filter($list, static fn (array $item): bool => (int) $item['id'] === $createdId);
    $check('the API no longer lists the photo', $status === 200 && !$listed, "status {$status}");
} catch (Throwable $error) {
    $check('the check completes', false, $error->getMessage());
} finally {
    if ($createdId > 0) {
        $storedPath = $pdo->query("SELECT file_path FROM {$photos} WHERE id = {$createdId}")->fetchColumn();
        if (is_string($storedPath) && str_starts_with($storedPath, 'uploads/photos/')) {
            $storedFile = dirname(__DIR__) . '/' . $storedPath;
            if (is_file($storedFile)) {
                @unlink($storedFile);
            }
        }
        $pdo->prepare("DELETE FROM {$photos} WHERE id = ?")->execute([$createdId]);
    }
    $pdo->prepare(
        "DELETE FROM {$history} WHERE id > ? AND entity_type = 'photo' AND entity_id = ?"
    )->execute([$historyWatermark, $createdId]);
    $photoCount = (int) $pdo->query("SELECT COUNT(*) FROM {$photos}")->fetchColumn();
    $historyCount = (int) $pdo->query("SELECT COUNT(*) FROM {$history}")->fetchColumn();
    $check('the photo count is unchanged', $photoCount === $photoBaseline, "before {$photoBaseline}, after {$photoCount}");
    $check('the check leaves no history rows', $historyCount === $historyBaseline, "before {$historyBaseline}, after {$historyCount}");
}

$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL')));
echo implode("\n", $checks), "\n";
echo 'PHOTO DELETE API ', count($checks) - $failed, '/', count($checks), ' ', $failed ? 'FAIL' : 'PASS', "\n";
exit($failed ? 1 : 0);
