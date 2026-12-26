<?php
declare(strict_types=1);

/*
 * Check the API examples in EMBEDDING.md against the real PHP API.
 * Run: php tests/embedding-guide-check.php
 *
 * It reads the complete seed example, the API examples from sections 5.1 to
 * 5.12 and the browser examples from EMBEDDING.md. It runs them against a
 * temporary database and a temporary API server in login and CMS mode, plus
 * an open-mode read-only API check.
 * It checks the seed rows, the API example rows, roles, errors, API tokens,
 * backup preview and restore, links, example syntax and real browser pages.
 * It never opens the farm database and removes all temporary files.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

$root = dirname(__DIR__);
$config = require $root . '/core/config.php';
$dsn = (string) ($config['dsn'] ?? '');
$prefix = (string) ($config['prefix'] ?? 'farm_');
preg_match('/dbname=([^;]+)/', $dsn, $match);
$farmDb = $match[1] ?? '';
$serverDsn = trim((string) preg_replace('/dbname=[^;]*;?/', '', $dsn), ';');
$suffix = bin2hex(random_bytes(4));
$tempDb = 'pasture_embedding_check_' . $suffix;
$tempRoot = sys_get_temp_dir() . '/farm-embedding-check-' . $suffix;
$webRoot = $tempRoot . '/web';
$farmRoot = $webRoot . '/farm';
$uploadDir = $tempRoot . '/uploads';
$serverLog = $tempRoot . '/server.log';
$node = getenv('NODE') ?: 'node';
$loginUser = 'manager';
$loginPassword = 'guide-seed-pass-' . $suffix;
$pdo = null;
$proc = null;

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
        if (is_dir($path) && !is_link($path)) {
            $removeDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
};
$copyDir = static function (string $from, string $to) use (&$copyDir): void {
    if (!is_dir($to) && !mkdir($to, 0777, true) && !is_dir($to)) {
        throw new RuntimeException('Could not make folder ' . $to);
    }
    foreach (scandir($from) ?: [] as $item) {
        if ($item === '.' || $item === '..' || $item === 'config.local.php') {
            continue;
        }
        $source = $from . '/' . $item;
        $target = $to . '/' . $item;
        if (is_dir($source)) {
            $copyDir($source, $target);
        } elseif (!copy($source, $target)) {
            throw new RuntimeException('Could not copy ' . $source);
        }
    }
};
$freePort = static function (): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $address = (string) stream_socket_get_name($socket, false);
    fclose($socket);
    return (int) substr($address, strrpos($address, ':') + 1);
};
$httpGet = static function (string $url): array {
    $context = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]);
    $raw = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int) $m[1];
            break;
        }
    }
    return [$status, $raw === false ? '' : $raw];
};
$apiCall = static function (string $base, string $who, string $method, string $path, ?array $body = null, array $headers = [], ?string $rawBody = null) use ($tempRoot): array {
    $cookieFile = $tempRoot . '/cookie-' . md5($base . '|' . $who) . '.txt';
    if (!is_file($cookieFile)) {
        @touch($cookieFile);
    }
    $ch = curl_init($base . $path);
    $headerList = ['Expect:'];
    $hasContentType = false;
    foreach ($headers as $key => $value) {
        $headerList[] = $key . ': ' . $value;
        if (strtolower((string) $key) === 'content-type') {
            $hasContentType = true;
        }
    }
    if (($body !== null || $rawBody !== null) && !$hasContentType) {
        $headerList[] = 'Content-Type: application/json';
    }
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headerList,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_TIMEOUT => 15,
    ];
    if ($rawBody !== null) {
        $options[CURLOPT_POSTFIELDS] = $rawBody;
    } elseif ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES);
    }
    curl_setopt_array($ch, $options);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    if ($raw === false) {
        $error = curl_error($ch);
        curl_close($ch);
        return [0, null, '', $error];
    }
    curl_close($ch);
    $headerText = substr((string) $raw, 0, $headerSize);
    $bodyText = substr((string) $raw, $headerSize);
    $data = json_decode($bodyText, true);
    return [$status, is_array($data) ? $data : null, $headerText, $bodyText];
};

/* Read the code examples from the guide. */
$guidePath = $root . '/EMBEDDING.md';
$guide = is_file($guidePath) ? (string) file_get_contents($guidePath) : '';
$sectionBody = static function (string $heading) use ($guide): string {
    if (!preg_match('/^' . preg_quote($heading, '/') . '[ \t]*\n(.*?)(?=^##+ |\z)/ms', $guide, $section)) {
        return '';
    }
    return $section[1];
};
$sectionBlocks = static function (string $heading) use ($sectionBody): array {
    if (!preg_match_all('/```js[ \t]*\n(.*?)```/s', $sectionBody($heading), $matches)) {
        return [];
    }
    return $matches[1];
};
$sectionHtml = static function (string $heading) use ($sectionBody): string {
    return preg_match('/```html[ \t]*\n(.*?)```/s', $sectionBody($heading), $matches) ? $matches[1] : '';
};
$tableRows = static function (string $section): array {
    $rows = [];
    foreach (explode("\n", $section) as $line) {
        if (preg_match('/^\|\s*`[^`]+`/', $line)) {
            $rows[] = explode('|', $line);
        }
    }
    return $rows;
};

$minimalHtml = $sectionHtml('## 2. Minimal embed');
$minimalJs = $sectionBlocks('## 2. Minimal embed')[0] ?? '';
$seedHtml = $sectionHtml('## 6. Complete seed example');
$seedJs = $sectionBlocks('## 6. Complete seed example')[0] ?? '';
$editorSource = is_file($root . '/assets/editor.js') ? (string) file_get_contents($root . '/assets/editor.js') : '';

/* Static drift checks for the guide tables, links and example coverage. */
$fiveCoverage = [
    '5.1' => 1,
    '5.2' => null, '5.3' => null, '5.4' => null, '5.5' => null, '5.6' => null,
    '5.7' => null, '5.8' => null, '5.9' => null, '5.10' => null,
    '5.11' => 1,
    '5.12' => null,
];
$coverageProblems = [];
$seenFive = [];
if (preg_match_all('/^### (5\.\d+) ([^\n]+)\n(.*?)(?=^### |^## |\z)/ms', $guide, $fiveMatches, PREG_SET_ORDER)) {
    foreach ($fiveMatches as $five) {
        $number = $five[1];
        $seenFive[] = $number;
        $count = (int) preg_match_all('/```js[ \t]*\n(.*?)```/s', $five[3]);
        if (!array_key_exists($number, $fiveCoverage)) {
            $coverageProblems[] = "section {$number} has no runner";
        } elseif ($count === 0) {
            $coverageProblems[] = "section {$number} has no JS block";
        } elseif ($fiveCoverage[$number] !== null && $count !== $fiveCoverage[$number]) {
            $coverageProblems[] = "section {$number} has {$count} JS blocks; the check runs {$fiveCoverage[$number]}";
        }
    }
}
foreach (array_keys($fiveCoverage) as $expectedNumber) {
    if (!in_array($expectedNumber, $seenFive, true)) {
        $coverageProblems[] = "section {$expectedNumber} is missing";
    }
}

$optionProblems = [];
$optionsSection = $sectionBody('## 4. All options');
$optionRows = 0;
foreach ($tableRows($optionsSection) as $cells) {
    if (count($cells) < 3 || !preg_match('/`([^`]+)`/', $cells[1], $nameMatch)) {
        continue;
    }
    $optionRows += 1;
    $option = $nameMatch[1];
    if ($editorSource === '' || !preg_match('/\boptions\.' . preg_quote($option, '/') . '\b/', $editorSource)) {
        $optionProblems[] = "option {$option} is not read from options in assets/editor.js";
    }
    if (preg_match('/`(data-[^`]+)`/', $cells[2], $attrMatch)) {
        $attr = $attrMatch[1];
        $camel = (string) preg_replace_callback('/-([a-z])/', static fn (array $part): string => strtoupper($part[1]), substr($attr, 5));
        if ($editorSource === '' || !preg_match('/\bdata\.' . preg_quote($camel, '/') . '\b/', $editorSource)) {
            $optionProblems[] = "attribute {$attr} is not read from mount.dataset";
        }
    }
}
if ($optionRows === 0) {
    $optionProblems[] = 'no option rows found';
}

$methodProblems = [];
$methodSection = $sectionBody('### Controller methods');
foreach ($tableRows($methodSection) as $cells) {
    $tokens = [];
    if (preg_match_all('/`([^`]+)`/', $cells[1], $tokenMatch)) {
        $tokens = $tokenMatch[1];
    }
    foreach ($tokens as $token) {
        if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)/', $token, $nameMatch)) {
            continue;
        }
        $method = $nameMatch[1];
        if (!preg_match('/\b' . preg_quote($method, '/') . '\s*[(:]/', $editorSource)
            && !preg_match('/\b' . preg_quote($method, '/') . '\b\s*:/', $editorSource)) {
            $methodProblems[] = "method {$method} is not in assets/editor.js";
        }
    }
}
if ($methodProblems === []) {
    $foundMethods = 0;
    foreach (['destroy', 'refresh', 'reload', 'switchFarm', 'setMapStyle', 'setPermissions', 'getState'] as $method) {
        if (str_contains($methodSection, $method)) {
            $foundMethods += 1;
        }
    }
    if ($foundMethods !== 7) {
        $methodProblems[] = 'the method table does not list all seven controller methods';
    }
}

$eventProblems = [];
$eventNames = [];
foreach ($tableRows($sectionBody('### Host events')) as $cells) {
    if (preg_match_all('/`farm-editor:([a-z]+)`/', $cells[1] ?? '', $eventMatches)) {
        foreach ($eventMatches[1] as $event) {
            $eventNames[] = $event;
        }
    }
}
if ($eventNames === []) {
    $eventProblems[] = 'no host event rows found';
}
foreach (array_unique($eventNames) as $event) {
    if (!str_contains($editorSource, "emitFarmEvent('" . $event . "'")) {
        $eventProblems[] = "event farm-editor:{$event} is not emitted by assets/editor.js";
    }
}

$urlProblems = [];
$urlParams = [];
foreach ($tableRows($sectionBody('### Page URL settings')) as $cells) {
    if (preg_match_all('/`([^`]+)`/', $cells[1] ?? '', $tokenMatch)) {
        foreach ($tokenMatch[1] as $token) {
            $name = trim((string) strstr($token . '=', '=', true));
            if ($name !== '' && preg_match('/^[a-z]+$/', $name)) {
                $urlParams[$name] = true;
            }
        }
    }
}
if ($urlParams === []) {
    $urlProblems[] = 'no page URL settings found';
}
foreach (array_keys($urlParams) as $param) {
    if (!str_contains($editorSource, "query.get('" . $param . "')")) {
        $urlProblems[] = "URL setting {$param} is not read by assets/editor.js";
    }
}

$copyProblems = [];
$copySection = $sectionBody('## 1. Files to copy');
foreach ($tableRows($copySection) as $cells) {
    if (!preg_match_all('/`([^`]+)`/', $cells[1] ?? '', $tokenMatch)) {
        continue;
    }
    foreach ($tokenMatch[1] as $token) {
        if (basename($token) === 'config.local.php') {
            if (!is_file($root . '/dist/core/config.example.php')) {
                $copyProblems[] = 'dist/core/config.example.php is missing';
            }
            continue;
        }
        $target = $root . '/dist/' . rtrim($token, '/');
        if (!file_exists($target)) {
            $copyProblems[] = "dist/{$token} is missing";
        }
    }
}
if (!str_contains($copySection, 'config.example.php')) {
    $copyProblems[] = 'section 1 does not name config.example.php';
}

$linkProblems = [];
if (preg_match_all('/\[[^\]]+\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $guide, $linkMatches)) {
    foreach ($linkMatches[1] as $target) {
        if (preg_match('#^(https?://|mailto:|tel:|\#)#i', $target)) {
            continue;
        }
        $clean = (string) preg_replace('/[?#].*$/', '', $target);
        if ($clean === '') {
            continue;
        }
        $path = str_starts_with($clean, '/') ? $root . $clean : $root . '/' . $clean;
        if (!file_exists($path)) {
            $linkProblems[] = $target;
        }
    }
}
$fenceProblems = [];
if ((preg_match_all('/^```/m', $guide) % 2) !== 0) {
    $fenceProblems[] = 'code fences are not balanced';
}
$productionProblems = [];
$productionSection = $sectionBody('## 8. Production checklist');
$cspHeader = '';
if (trim($productionSection) === '') {
    $productionProblems[] = 'section 8 is missing';
} else {
    foreach ([
        'HTTPS step' => '/\bHTTPS\b/',
        'login cookie note' => '/login cookie/i',
        'Content Security Policy step' => '/Content-Security-Policy/',
        'script-src directive' => '/`?script-src`?/',
        'style-src directive' => '/`?style-src`?/',
        'unsafe-inline style rule' => "/'unsafe-inline'/",
        'img-src directive' => '/`?img-src`?/',
        'connect-src directive' => '/`?connect-src`?/',
        'server-side token rule' => '/server-side/i',
        'token expiry rule' => '/expir\w*/i',
        'token revoke rule' => '/revok\w*/i',
    ] as $topic => $pattern) {
        if (!preg_match($pattern, $productionSection)) {
            $productionProblems[] = "section 8 has no {$topic}";
        }
    }
    if (preg_match('/^\s*(Content-Security-Policy:\s*\S.*)$/m', $productionSection, $cspMatch)) {
        $cspHeader = trim($cspMatch[1]);
    }
}

$cspProblems = [];
if ($cspHeader === '') {
    $cspProblems[] = 'section 8 has no Content-Security-Policy header to copy';
} else {
    foreach (['default-src', 'script-src', 'style-src', 'img-src', 'connect-src', 'worker-src'] as $directive) {
        if (!str_contains($cspHeader, $directive)) {
            $cspProblems[] = "the CSP header has no {$directive}";
        }
    }
    if (!preg_match("/script-src[^;]*'self'/", $cspHeader)
        || preg_match("/script-src[^;]*'unsafe-inline'/", $cspHeader)) {
        $cspProblems[] = 'script-src must allow self and must not allow unsafe-inline';
    }
    if (!preg_match("/style-src[^;]*'unsafe-inline'/", $cspHeader)) {
        $cspProblems[] = 'style-src must allow unsafe-inline';
    }
    $mapSource = is_file($root . '/assets/map.js') ? (string) file_get_contents($root . '/assets/map.js') : '';
    if (preg_match_all('#https://([a-z0-9.-]+)/#i', $mapSource, $tileHosts)) {
        foreach (array_unique($tileHosts[1]) as $host) {
            if (!str_contains($cspHeader, $host)) {
                $cspProblems[] = "the CSP header does not list tile host {$host}";
            }
        }
    }
}

$troubleshootProblems = [];
$troubleshootSection = $sectionBody('## 9. Troubleshooting');
if (trim($troubleshootSection) === '') {
    $troubleshootProblems[] = 'section 9 is missing';
} else {
    foreach ([
        'blank mount step' => '/\b(blank|height)\b/i',
        'Content Security Policy error step' => '/\b(CSP|Content Security Policy)\b/i',
        '401 error step' => '/\b401\b/',
        '403 error step' => '/\b403\b/',
        'wrong apiUrl step' => '/\bapiUrl\b/',
        'shared storageKey step' => '/\bstorageKey\b/',
    ] as $topic => $pattern) {
        if (!preg_match($pattern, $troubleshootSection)) {
            $troubleshootProblems[] = "section 9 has no {$topic}";
        }
    }
}

$versionProblems = [];
$stampFile = $root . '/dist/version.txt';
$stamp = is_file($stampFile) ? trim((string) file_get_contents($stampFile)) : '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}\.\d{4}-([0-9a-f]{7})$/', $stamp, $stampMatch)) {
    $versionProblems[] = 'dist/version.txt has no build stamp';
} else {
    $stampJs = $root . '/dist/farm-editor.js';
    $stampCss = $root . '/dist/farm-editor.css';
    $fingerprint = is_file($stampJs) && is_file($stampCss)
        ? substr(hash('sha256', (string) file_get_contents($stampJs) . (string) file_get_contents($stampCss)), 0, 7)
        : '';
    if ($fingerprint !== $stampMatch[1]) {
        $versionProblems[] = 'the version.txt fingerprint does not match farm-editor.js and farm-editor.css';
    }
}
if (!str_contains($guide, '`/farm/version.txt`')) {
    $versionProblems[] = 'the guide does not tell how to read the deployed version';
}

$stub = "const createFarmEditor = (mount, options) => {\n"
    . "  globalThis.__seedEditor = { mountId: mount ? mount.id : null, options };\n"
    . "  return { destroy() {} };\n"
    . "};";
$seedStubJs = '';
$importCount = 0;
if ($seedJs !== '') {
    $replaced = preg_replace(
        '#import\s*\{\s*createFarmEditor\s*\}\s*from\s*[\'"]/farm/farm-editor\.js[\'"];?#',
        $stub,
        $seedJs,
        1,
        $importCount
    );
    $seedStubJs = is_string($replaced) ? $replaced : '';
}
$loginJs = '';
$signInCount = 0;
if ($seedStubJs !== '') {
    $replaced = preg_replace(
        '/^[ \t]*\/\/[ \t]*await\s+signIn\([^\n]*\);[ \t]*$/m',
        "  await signIn('{$loginUser}', '{$loginPassword}');",
        $seedStubJs,
        1,
        $signInCount
    );
    $loginJs = is_string($replaced) ? $replaced : '';
}

/* Sections 5.2 to 5.10 share one helper and build on the earlier variables. */
$helperBlocks = $sectionBlocks('### 5.1 API basics');
$helperCode = $helperBlocks[0] ?? '';
$exampleSections = [
    '### 5.2 Create a clean farm',
    '### 5.3 Add areas, fences, gates and other map items',
    '### 5.4 Add animals',
    '### 5.5 Add area records',
    '### 5.6 Add animal records',
    '### 5.7 Add reminders',
    '### 5.8 Add photos',
    '### 5.9 Add many rows from CSV data',
    '### 5.10 Import map shapes from GeoJSON',
];
$exampleBlocks = [];
$missingSections = [];
$bulkCount = 0;
$extraAnimals = "const extraCow1 = await api('livestock', { method: 'POST', farm: farm.id, body: { eid: '982000012345672', name: 'Bess' } });\n"
    . "const extraCow2 = await api('livestock', { method: 'POST', farm: farm.id, body: { eid: '982000012345673', name: 'Nell' } });";
foreach ($exampleSections as $heading) {
    $blocks = $sectionBlocks($heading);
    if (!$blocks) {
        $missingSections[] = $heading;
        continue;
    }
    foreach ($blocks as $block) {
        if (str_contains($block, 'animal_ids:')) {
            $block = (string) preg_replace(
                '/animal_ids:\s*\[cow\.id,\s*\d+,\s*\d+\]/',
                'animal_ids: [cow.id, extraCow1.id, extraCow2.id]',
                $block,
                1,
                $sectionCount
            );
            $bulkCount += $sectionCount;
            $block = $extraAnimals . "\n" . $block;
        }
        $exampleBlocks[] = $block;
    }
}
$hostCode = $sectionBlocks('### Host lifecycle example')[0] ?? '';
$tokenBlocks = $sectionBlocks('### 5.12 Use an API token');
$tokenCode = implode("\n\n", $tokenBlocks);
$stateExportLogin = <<<'JS'
globalThis.__embeddingState = { farm, area, crop, fence, cow, photo, result, check, saved, undo, csrfRetryArea };
JS;
$csrfRetryJs = <<<'JS'
csrfToken = 'bad-csrf-token';
csrfReady = true;
const csrfRetryArea = await api('features', {
  method: 'POST',
  farm: farm.id,
  body: {
    name: 'CSRF retry paddock',
    category: 'pasture',
    points: [[-37.6600, 144.7600], [-37.6600, 144.7610], [-37.6610, 144.7610]],
  },
});
JS;
$exampleBody = implode("\n\n", $exampleBlocks);
$examplesLoginJs = $helperCode . "\n\n  await signIn('{$loginUser}', '{$loginPassword}');\n\n"
    . $exampleBody . "\n\n" . $csrfRetryJs . "\n\n" . $stateExportLogin;

/* Section 5.11 restores rows, so it runs in its own module after the examples. */
$findExampleBlock = static function (string $heading, string $needle) use ($sectionBlocks): string {
    foreach ($sectionBlocks($heading) as $block) {
        if (str_contains($block, $needle)) {
            return $block;
        }
    }
    return '';
};
$backupBlock = $sectionBlocks('### 5.11 Restore a full backup')[0] ?? '';
$backupPrepBlocks = [
    $findExampleBlock('### 5.2 Create a clean farm', 'const farm ='),
    $findExampleBlock('### 5.3 Add areas, fences, gates and other map items', 'const area ='),
    $findExampleBlock('### 5.4 Add animals', 'const cow ='),
    $findExampleBlock('### 5.5 Add area records', "kind: 'grazing'"),
    $findExampleBlock('### 5.6 Add animal records', 'animal_id: cow.id'),
    $findExampleBlock('### 5.7 Add reminders', "title: 'Check water trough'"),
    $findExampleBlock('### 5.8 Add photos', 'const photo ='),
];
$missingBackupBlocks = [];
if ($backupBlock === '') {
    $missingBackupBlocks[] = 'backup example';
}
foreach (['5.2 farm', '5.3 area', '5.4 cow', '5.5 records', '5.6 animal records', '5.7 reminder', '5.8 photo'] as $index => $label) {
    if ($backupPrepBlocks[$index] === '') {
        $missingBackupBlocks[] = $label . ' setup';
    }
}
$backupSetupJs = <<<'JS'
await api('farms', {
  method: 'PATCH',
  id: farm.id,
  body: {
    area_unit: 'hectares',
    distance_unit: 'm',
    label_mode: 'always',
    label_names_only: true,
    layer_labels: { pasture: true, crop: false },
    saved_views: [{ id: 'gate', name: 'Gate view', lat: -37.65, lng: 144.75, zoom: 16 }],
  },
});
JS;
$backupPostJs = <<<'JS'
await api('farms', { method: 'PATCH', id: farm.id, body: { name: 'Changed after restore' } });
const snapshotRestored = await api('backup', {
  method: 'POST',
  farm: farm.id,
  body: { snapshot_id: restored.snapshot_id },
});
JS;
$backupBody = implode("\n\n", array_filter($backupPrepBlocks)) . "\n\n" . $backupSetupJs . "\n\n" . $backupBlock . "\n\n" . $backupPostJs;
$backupStateExport = <<<'JS'
globalThis.__embeddingState = { farm, backup, backupPreview, restored, snapshotRestored };
JS;
$backupLoginJs = $helperCode . "\n\n  await signIn('{$loginUser}', '{$loginPassword}');\n\n"
    . $backupBody . "\n\n" . $backupStateExport;

/* Section 5.12 creates an API token on its own farm. */
$tokenPrepBlocks = [
    $findExampleBlock('### 5.2 Create a clean farm', 'const farm ='),
    $findExampleBlock('### 5.3 Add areas, fences, gates and other map items', 'const area ='),
];
$missingTokenBlocks = [];
if ($tokenCode === '') {
    $missingTokenBlocks[] = '5.12 token example';
}
if (($tokenPrepBlocks[0] ?? '') === '') {
    $missingTokenBlocks[] = '5.2 farm setup';
}
if (($tokenPrepBlocks[1] ?? '') === '') {
    $missingTokenBlocks[] = '5.3 area setup';
}
$tokenBody = implode("\n\n", array_filter($tokenPrepBlocks)) . "\n\n" . $tokenCode;
$tokenStateExport = <<<'JS'
globalThis.__embeddingState = {
  farm, area, tokenResult, tokenReadStatus: tokenRead.status, features,
  tokenWriteStatus: tokenWrite.status, denied, writeToken, tokenCreateStatus: tokenCreate.status,
  createdArea, tokenBackupStatus: tokenBackup.status, backupDenied,
  revokedReadStatus: revokedRead.status, revokedBody,
};
JS;
$tokenLoginJs = $helperCode . "\n\n  await signIn('{$loginUser}', '{$loginPassword}');\n\n"
    . $tokenBody . "\n\n" . $tokenStateExport;

/* The CMS mode check establishes a CMS session with a temporary helper page. */
$cmsBody = <<<'JS'
const cmsSession = await fetch('/farm/cms-session.php', {
  credentials: 'same-origin',
  headers: { 'X-Farm-Request': '1' },
});
if (!cmsSession.ok) throw new Error(`CMS session failed (${cmsSession.status})`);
const cmsSessionStatus = cmsSession.status;
await ensureCsrf();
const cmsFarm = await api('farms', { method: 'POST', body: { name: 'CMS Guide Farm', timezone: 'UTC' } });
const cmsAuth = await api('auth');
const cmsArea = await api('features', {
  method: 'POST',
  farm: cmsFarm.id,
  body: {
    name: 'CMS paddock',
    category: 'pasture',
    points: [[-37.6600, 144.7600], [-37.6600, 144.7610], [-37.6610, 144.7610]],
  },
});
JS;
$cmsStateExport = <<<'JS'
globalThis.__embeddingState = { cmsSessionStatus, cmsFarm, cmsAuth, cmsArea };
JS;
$cmsJs = $helperCode . "\n\n" . $cmsBody . "\n\n" . $cmsStateExport;

$runModule = static function (string $js, string $base) use ($root, $node, $tempRoot): array {
    $modulePath = $tempRoot . '/seed-' . bin2hex(random_bytes(4)) . '.mjs';
    file_put_contents($modulePath, $js);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    $process = proc_open(
        [$node, $root . '/tests/embedding-seed-run.mjs', $modulePath, $base],
        $descriptors,
        $pipes,
        $root,
        $env
    );
    if (!is_resource($process)) {
        return ['exit' => 1, 'summary' => null, 'stderr' => 'Could not start node.', 'stdout' => ''];
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    return [
        'exit' => $exit,
        'summary' => json_decode(trim($stdout), true),
        'stderr' => $stderr,
        'stdout' => $stdout,
    ];
};

try {
    $check('the temporary database is not the farm database', $tempDb !== $farmDb && $farmDb !== '', $farmDb);
    $check('the guide has a complete seed example with a module script', $seedJs !== '', 'EMBEDDING.md section 6');
    $check(
        'the seed example imports createFarmEditor from /farm/farm-editor.js',
        $importCount === 1,
        'import matches: ' . $importCount
    );
    $check(
        'the seed example has a commented signIn line for login mode',
        $signInCount === 1,
        'signIn matches: ' . $signInCount
    );
    $check(
        'the guide has the API helper from section 5.1',
        $helperCode !== '' && str_contains($helperCode, 'async function api(') && str_contains($helperCode, 'ensureCsrf'),
        'helper length: ' . strlen($helperCode)
    );
    $check(
        'the guide has API example code in sections 5.2 to 5.10',
        $missingSections === [],
        implode(', ', $missingSections)
    );
    $check(
        'the guide has the backup example and its setup code from sections 5.2 to 5.4',
        $missingBackupBlocks === [],
        implode(', ', $missingBackupBlocks)
    );
    $check(
        'the bulk animal record example lists cow.id and two other ids',
        $bulkCount === 1,
        'bulk example matches: ' . $bulkCount
    );
    $check('the guide has the minimal embed page from section 2', $minimalHtml !== '', 'EMBEDDING.md section 2');
    $check('the guide has the host lifecycle example', $hostCode !== '', 'EMBEDDING.md section 3');
    $check(
        'the guide has the token example and its setup code',
        $missingTokenBlocks === [],
        implode(', ', $missingTokenBlocks)
    );
    $check(
        'every 5.x section has one covered example runner',
        $coverageProblems === [],
        implode('; ', $coverageProblems)
    );
    $check(
        'the option and mount attribute table matches editor code',
        $optionProblems === [],
        implode('; ', $optionProblems)
    );
    $check(
        'the controller method table matches editor code',
        $methodProblems === [],
        implode('; ', $methodProblems)
    );
    $check(
        'the host event table matches editor code',
        $eventProblems === [],
        implode('; ', $eventProblems)
    );
    $check(
        'the page URL setting table matches editor code',
        $urlProblems === [],
        implode('; ', $urlProblems)
    );
    $check(
        'the copy list files exist in dist',
        $copyProblems === [],
        implode('; ', $copyProblems)
    );
    $check(
        'every relative link in the guide points to a file',
        $linkProblems === [],
        implode('; ', $linkProblems)
    );
    $check(
        'the guide code fences are balanced',
        $fenceProblems === [],
        implode('; ', $fenceProblems)
    );
    $check(
        'the production checklist covers HTTPS, Content Security Policy and private API tokens',
        $productionProblems === [],
        implode('; ', $productionProblems)
    );
    $check(
        'the production checklist has a copyable CSP header for the default map',
        $cspProblems === [],
        implode('; ', $cspProblems)
    );
    $check(
        'the troubleshooting section covers common embed errors',
        $troubleshootProblems === [],
        implode('; ', $troubleshootProblems)
    );
    $check(
        'the guide version text matches the built dist stamp',
        $versionProblems === [],
        implode('; ', $versionProblems)
    );
    $check(
        'the minimal embed and seed pages keep module scripts in files',
        $minimalJs !== ''
            && !str_contains($minimalHtml, '<script type="module">')
            && !str_contains($seedHtml, '<script type="module">')
            && str_contains($minimalHtml, 'src="/farm/start-editor.js"')
            && str_contains($seedHtml, 'src="/farm/seed-example.js"'),
        'check the section 2 and section 6 HTML and JS blocks'
    );

    if (!mkdir($farmRoot, 0777, true) && !is_dir($farmRoot)) {
        throw new RuntimeException('Could not make the temporary web root.');
    }
    $runNodeCheck = static function (string $code, string $label) use ($node, $tempRoot): string {
        $path = $tempRoot . '/syntax-' . bin2hex(random_bytes(3)) . '.mjs';
        file_put_contents($path, $code);
        $process = proc_open(
            [$node, '--check', $path],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            @unlink($path);
            return $label . ': node did not start';
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        @unlink($path);
        return $exit === 0 ? '' : $label . ': ' . trim($stderr !== '' ? $stderr : $stdout);
    };
    $snippetProblems = [];
    if (preg_match_all('/^```([a-z]*)[ \t]*\n(.*?)^```/ms', $guide, $fenceMatches, PREG_SET_ORDER)) {
        foreach ($fenceMatches as $index => $fence) {
            $language = strtolower($fence[1]);
            $code = $fence[2];
            if ($language === 'js') {
                $problem = $runNodeCheck($code, 'JS block ' . ($index + 1));
                if ($problem !== '') {
                    $snippetProblems[] = $problem;
                }
            } elseif ($language === 'html') {
                $dom = new DOMDocument();
                libxml_use_internal_errors(true);
                $wrapped = stripos($code, '<html') !== false
                    ? $code
                    : (preg_match('/^\s*<body\b/i', $code)
                        ? '<!doctype html><html>' . $code . '</html>'
                        : '<!doctype html><html><body>' . $code . '</body></html>');
                $dom->loadHTML('<?xml encoding="utf-8" ?>' . $wrapped, LIBXML_NOWARNING | LIBXML_NOERROR);
                $errors = libxml_get_errors();
                libxml_clear_errors();
                if ($errors) {
                    $snippetProblems[] = 'HTML block ' . ($index + 1) . ': ' . trim($errors[0]->message);
                }
                if (preg_match_all('/<script\b[^>]*type=["\']module["\'][^>]*>(.*?)<\/script>/s', $code, $scripts)) {
                    foreach ($scripts[1] as $scriptIndex => $script) {
                        $problem = $runNodeCheck($script, 'HTML block ' . ($index + 1) . ' script ' . ($scriptIndex + 1));
                        if ($problem !== '') {
                            $snippetProblems[] = $problem;
                        }
                    }
                }
            }
        }
    }
    $check('all JS and HTML examples parse', $snippetProblems === [], implode('; ', array_slice($snippetProblems, 0, 3)));

    $distRoot = $root . '/dist';
    if (!mkdir($farmRoot . '/core', 0777, true) && !is_dir($farmRoot . '/core')) {
        throw new RuntimeException('Could not make the embedded core folder.');
    }
    foreach (['core/api.php', 'core/config.php', 'core/config.example.php', 'farm-editor.js', 'farm-editor.css'] as $file) {
        if (!copy($distRoot . '/' . $file, $farmRoot . '/' . $file)) {
            throw new RuntimeException('Could not copy dist/' . $file);
        }
    }
    file_put_contents($farmRoot . '/api.php', "<?php\nrequire __DIR__ . '/core/api.php';\n");
    foreach (['icons', 'lib', 'vendor'] as $dir) {
        $copyDir($distRoot . '/' . $dir, $farmRoot . '/' . $dir);
    }
    file_put_contents($farmRoot . '/cms-session.php', <<<'PHP'
<?php
declare(strict_types=1);
$name = getenv('FARM_SESSION_NAME') ?: 'farm_editor_session';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name($name);
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}
$user = ['username' => 'cms-manager', 'name' => 'CMS Guide User', 'role' => 'manager', 'farms' => '*', 'auth_at' => time(), 'seen_at' => time()];
$_SESSION['farm_user'] = $user;
header('Content-Type: application/json');
echo json_encode(['mode' => 'cms', 'user' => ['username' => 'cms-manager', 'name' => 'CMS Guide User', 'role' => 'manager', 'farms' => '*']], JSON_UNESCAPED_SLASHES);
PHP);
    mkdir($uploadDir, 0777, true);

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

    $baseEnv = getenv();
    if (!is_array($baseEnv)) {
        $baseEnv = [];
    }
    $baseEnv['FARM_DSN'] = $tempDsn;
    $baseEnv['FARM_DB_USER'] = (string) $config['user'];
    $baseEnv['FARM_DB_PASSWORD'] = (string) $config['password'];
    $baseEnv['FARM_TABLE_PREFIX'] = $prefix;
    $baseEnv['FARM_UPLOAD_DIR'] = $uploadDir;
    $baseEnv['FARM_SESSION_NAME'] = 'farm_embedding_check_session';

    $startServer = static function (string $mode) use (&$proc, &$pipes, $tempRoot, $webRoot, $serverLog, $baseEnv, $freePort, $httpGet, $loginUser, $loginPassword): string {
        $port = $freePort();
        $env = $baseEnv;
        $env['FARM_AUTH_MODE'] = $mode;
        $users = [];
        foreach ([
            $loginUser => ['Guide Manager', 'manager'],
            'editor' => ['Guide Editor', 'editor'],
            'worker' => ['Guide Worker', 'worker'],
            'viewer' => ['Guide Viewer', 'viewer'],
        ] as $username => [$name, $role]) {
            $users[$username] = [
                'name' => $name,
                'role' => $role,
                'password_hash' => password_hash($loginPassword, PASSWORD_DEFAULT),
                'farms' => '*',
            ];
        }
        $env['FARM_AUTH_USERS'] = json_encode($users, JSON_UNESCAPED_SLASHES);
        $proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $webRoot],
            [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']],
            $pipes,
            $tempRoot,
            $env
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('Could not start the temporary PHP server.');
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $base = 'http://127.0.0.1:' . $port;
        $ready = false;
        for ($try = 0; $try < 100; $try += 1) {
            [$status] = $httpGet($base . '/farm/api.php?resource=auth');
            if ($status > 0) {
                $ready = $status === ($mode === 'open' ? 200 : 401);
                if ($ready) {
                    break;
                }
            }
            usleep(100000);
        }
        if (!$ready) {
            throw new RuntimeException('The temporary PHP server did not start in ' . $mode . ' mode.');
        }
        return $base;
    };
    $stopServer = static function () use (&$proc): void {
        if (is_resource($proc)) {
            @proc_terminate($proc, 15);
            @proc_close($proc);
        }
        $proc = null;
    };
    $verifySeed = static function (string $js, string $base, string $mode) use ($pdo, $prefix, $check, $runModule): void {
        $run = $runModule($js, $base);
        $summary = is_array($run['summary'] ?? null) ? $run['summary'] : [];
        $historyUrl = (string) ($summary['historyUrl'] ?? '');
        $farmId = preg_match('/^\?farm=(\d+)$/', $historyUrl, $m) ? (int) $m[1] : 0;
        $editor = is_array($summary['editor'] ?? null) ? $summary['editor'] : [];
        $options = is_array($editor['options'] ?? null) ? $editor['options'] : [];
        $check(
            "the $mode seed example runs with no error",
            ($run['exit'] ?? 1) === 0 && ($summary['ok'] ?? false) === true,
            trim(($summary['error'] ?? '') . ' ' . ($run['stderr'] ?? '') . ' ' . ($run['stdout'] ?? ''))
        );
        $check(
            "the $mode seed example opens the new farm in the editor with the documented paths",
            $farmId > 0
                && ($editor['mountId'] ?? '') === 'farm'
                && ($options['apiUrl'] ?? '') === '/farm/api.php'
                && ($options['iconsUrl'] ?? '') === '/farm/icons',
            json_encode(['historyUrl' => $historyUrl, 'editor' => $editor])
        );
        if ($farmId <= 0) {
            return;
        }
        $stmt = $pdo->prepare("SELECT * FROM `{$prefix}farms` WHERE id = ? AND name = ?");
        $stmt->execute([$farmId, 'Willow Test Farm']);
        $farm = $stmt->fetch();
        $check(
            "the $mode seed example creates the farm with the guide timezone",
            $farm !== false && ($farm['timezone'] ?? '') === 'Australia/Melbourne',
            json_encode($farm)
        );
        if ($farm === false) {
            return;
        }
        $stmt = $pdo->prepare("SELECT * FROM `{$prefix}features` WHERE farm_id = ? AND name = ? AND deleted_at IS NULL");
        $stmt->execute([$farmId, 'North paddock']);
        $feature = $stmt->fetch();
        $points = $feature !== false ? json_decode((string) ($feature['points'] ?? '[]'), true) : [];
        $gates = $feature !== false ? json_decode((string) ($feature['gates'] ?? '[]'), true) : [];
        $check(
            "the $mode seed example stores the area with its category, points and gate",
            $feature !== false
                && ($feature['category'] ?? '') === 'pasture'
                && ($feature['geometry_type'] ?? '') === 'polygon'
                && is_array($points) && count($points) === 4
                && abs((float) ($points[0][0] ?? 0) + 37.6505) < 0.000001
                && abs((float) ($points[0][1] ?? 0) - 144.7510) < 0.000001
                && is_array($gates) && count($gates) === 1
                && abs((float) ($gates[0]['width'] ?? 0) - 3.6) < 0.001,
            json_encode(['feature' => $feature, 'points' => $points, 'gates' => $gates])
        );
        $featureId = $feature !== false ? (int) $feature['id'] : 0;
        $stmt = $pdo->prepare("SELECT * FROM `{$prefix}livestock` WHERE farm_id = ? AND eid = ? AND deleted_at IS NULL");
        $stmt->execute([$farmId, '982000012345671']);
        $animal = $stmt->fetch();
        $check(
            "the $mode seed example stores the animal and links it to the area",
            $animal !== false
                && ($animal['name'] ?? '') === 'Daisy'
                && ($animal['species'] ?? '') === 'Cattle'
                && (int) ($animal['area_id'] ?? 0) === $featureId,
            json_encode($animal)
        );
        $stmt = $pdo->prepare("SELECT * FROM `{$prefix}records` WHERE farm_id = ? AND feature_id = ? AND deleted_at IS NULL");
        $stmt->execute([$farmId, $featureId]);
        $records = $stmt->fetchAll();
        $grazing = null;
        foreach ($records as $row) {
            if (($row['kind'] ?? '') === 'grazing') {
                $grazing = $row;
            }
        }
        $check(
            "the $mode seed example stores the grazing record for the area",
            $grazing !== null
                && ($grazing['record_date'] ?? '') === '2026-12-22'
                && ($grazing['note'] ?? '') === 'Placed herd.',
            json_encode($records)
        );
    };
    $verifyExamples = static function (array $run, string $mode) use ($pdo, $prefix, $check): void {
        $summary = is_array($run['summary'] ?? null) ? $run['summary'] : [];
        $state = is_array($summary['state'] ?? null) ? $summary['state'] : [];
        $check(
            "the $mode API examples run with no error",
            ($run['exit'] ?? 1) === 0 && ($summary['ok'] ?? false) === true,
            trim(($summary['error'] ?? '') . ' ' . ($run['stderr'] ?? '') . ' ' . ($run['stdout'] ?? ''))
        );
        $pick = static fn (mixed $value): array => is_array($value) ? $value : [];
        $farmData = $pick($state['farm'] ?? null);
        $area = $pick($state['area'] ?? null);
        $crop = $pick($state['crop'] ?? null);
        $fence = $pick($state['fence'] ?? null);
        $cow = $pick($state['cow'] ?? null);
        $photo = $pick($state['photo'] ?? null);
        $importResult = $pick($state['result'] ?? null);
        $geoPreview = $pick($state['check'] ?? null);
        $geoSaved = $pick($state['saved'] ?? null);
        $geoUndo = $pick($state['undo'] ?? null);
        $farmId = (int) ($farmData['id'] ?? 0);
        $areaId = (int) ($area['id'] ?? 0);
        $cowId = (int) ($cow['id'] ?? 0);

        $farmRow = false;
        if ($farmId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}farms` WHERE id = ?");
            $stmt->execute([$farmId]);
            $farmRow = $stmt->fetch();
        }
        $check(
            "the $mode API examples update the farm units",
            $farmRow !== false
                && ($farmRow['name'] ?? '') === 'Willow Test Farm'
                && ($farmRow['area_unit'] ?? '') === 'hectares'
                && ($farmRow['distance_unit'] ?? '') === 'm',
            json_encode($farmRow)
        );

        $areaPoints = $pick($area['points'] ?? null);
        $areaGates = $pick($area['gates'] ?? null);
        $cropPoints = $pick($crop['points'] ?? null);
        $fencePoints = $pick($fence['points'] ?? null);
        $check(
            "the $mode API examples create the pasture, crop area and fence from section 5.3",
            ($area['name'] ?? '') === 'North paddock'
                && ($area['category'] ?? '') === 'pasture'
                && ($area['notes'] ?? '') === 'Cattle grazing block.'
                && (int) ($area['grazing_days'] ?? 0) === 10
                && (int) ($area['rest_days'] ?? 0) === 21
                && count($areaPoints) === 4
                && count($areaGates) === 1
                && abs((float) ($areaGates[0]['width'] ?? 0) - 3.6) < 0.001
                && ($crop['name'] ?? '') === 'Home crop block'
                && ($crop['category'] ?? '') === 'crop'
                && ($crop['crop_type'] ?? '') === 'Oats'
                && ($crop['planted_on'] ?? '') === '2026-04-12'
                && ($crop['harvest_on'] ?? '') === '2026-11-20'
                && count($cropPoints) === 4
                && ($fence['name'] ?? '') === 'North boundary fence'
                && ($fence['category'] ?? '') === 'fence'
                && ($fence['geometry_type'] ?? '') === 'line'
                && ($fence['fence_type'] ?? '') === 'Post and rail'
                && count($fencePoints) === 3,
            json_encode(['area' => $area, 'crop' => $crop, 'fence' => $fence])
        );
        $check(
            "the $mode API examples create the animal from section 5.4",
            $cowId > 0
                && ($cow['eid'] ?? '') === '982000012345671'
                && ($cow['name'] ?? '') === 'Daisy'
                && ($cow['species'] ?? '') === 'Cattle'
                && ($cow['sex'] ?? '') === 'female'
                && ($cow['dob'] ?? '') === '2021-08-12'
                && abs((float) ($cow['weight_kg'] ?? 0) - 542.0) < 0.001
                && abs((float) ($cow['target_weight_kg'] ?? 0) - 600.0) < 0.001
                && ($cow['health'] ?? '') === 'healthy'
                && (int) ($cow['area_id'] ?? 0) === $areaId,
            json_encode($cow)
        );

        $records = [];
        if ($areaId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}records` WHERE farm_id = ? AND feature_id = ? AND deleted_at IS NULL");
            $stmt->execute([$farmId, $areaId]);
            $records = $stmt->fetchAll();
        }
        $byKind = [];
        foreach ($records as $row) {
            $byKind[(string) ($row['kind'] ?? '')] = $row;
        }
        $grazingRecord = $byKind['grazing'] ?? null;
        $harvestRecord = $byKind['harvest'] ?? null;
        $sprayRecord = $byKind['spray'] ?? null;
        $issueRecord = $byKind['issue'] ?? null;
        $check(
            "the $mode API examples store the four area records from section 5.5",
            $grazingRecord !== null
                && ($grazingRecord['note'] ?? '') === 'Moved 12 cattle in. Good cover.'
                && ($grazingRecord['record_date'] ?? '') === '2026-12-22'
                && $harvestRecord !== null
                && abs((float) ($harvestRecord['yield_amount'] ?? 0) - 8.5) < 0.001
                && ($harvestRecord['yield_unit'] ?? '') === 't'
                && ($harvestRecord['record_date'] ?? '') === '2026-11-20'
                && $sprayRecord !== null
                && ($sprayRecord['product'] ?? '') === 'Glyphosate 450'
                && ($sprayRecord['rate'] ?? '') === '2 L/ha'
                && ($sprayRecord['reentry_until'] ?? '') === '2026-12-23'
                && ($sprayRecord['harvest_withhold_until'] ?? '') === '2027-01-10'
                && $issueRecord !== null
                && ($issueRecord['issue_type'] ?? '') === 'Weed'
                && ($issueRecord['severity'] ?? '') === 'high'
                && ($issueRecord['issue_status'] ?? '') === 'open'
                && abs((float) ($issueRecord['lat'] ?? 0) + 37.6495) < 0.000001
                && abs((float) ($issueRecord['lng'] ?? 0) - 144.7505) < 0.000001
                && ($issueRecord['note'] ?? '') === 'Thistles by the gate',
            json_encode($records)
        );

        $animalRecords = [];
        if ($farmId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}animal_records` WHERE farm_id = ? AND deleted_at IS NULL");
            $stmt->execute([$farmId]);
            $animalRecords = $stmt->fetchAll();
        }
        $treatment = null;
        $weight = null;
        $bulk = [];
        foreach ($animalRecords as $row) {
            $medicine = (string) ($row['medicine'] ?? '');
            if (($row['kind'] ?? '') === 'treatment' && $medicine === 'Oxytetracycline') {
                $treatment = $row;
            }
            if (($row['kind'] ?? '') === 'weight' && (int) ($row['animal_id'] ?? 0) === $cowId) {
                $weight = $row;
            }
            if (($row['kind'] ?? '') === 'treatment' && $medicine === 'Vaccine A') {
                $bulk[] = $row;
            }
        }
        $bulkIds = array_map(static fn (array $row): int => (int) ($row['animal_id'] ?? 0), $bulk);
        $check(
            "the $mode API examples store treatment, weight and bulk animal records from section 5.6",
            $treatment !== null
                && (int) ($treatment['animal_id'] ?? 0) === $cowId
                && ($treatment['record_date'] ?? '') === '2026-12-22'
                && ($treatment['dose'] ?? '') === '10 mL'
                && ($treatment['note'] ?? '') === 'Foot rot treatment'
                && ($treatment['meat_withdrawal_until'] ?? '') === '2027-01-05'
                && ($treatment['milk_withdrawal_until'] ?? '') === '2027-01-01'
                && ($treatment['withdrawal_until'] ?? '') === '2027-01-05'
                && $weight !== null
                && abs((float) ($weight['weight_kg'] ?? 0) - 548.5) < 0.001
                && ($weight['record_date'] ?? '') === '2026-12-22'
                && count($bulk) === 3
                && count(array_unique(array_filter($bulkIds))) === 3
                && in_array($cowId, $bulkIds, true),
            json_encode($animalRecords)
        );

        $reminder = false;
        if ($farmId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}reminders` WHERE farm_id = ? AND title = ? AND deleted_at IS NULL");
            $stmt->execute([$farmId, 'Check water trough']);
            $reminder = $stmt->fetch();
        }
        $check(
            "the $mode API examples store the reminder from section 5.7",
            $reminder !== false
                && ($reminder['kind'] ?? '') === 'maintenance'
                && ($reminder['due_on'] ?? '') === '2026-12-29'
                && (int) ($reminder['repeat_days'] ?? 0) === 14
                && ($reminder['assignee'] ?? '') === 'Sam'
                && ($reminder['entity_type'] ?? '') === 'feature'
                && (int) ($reminder['entity_id'] ?? 0) === $areaId,
            json_encode($reminder)
        );

        $photoRow = false;
        if ($areaId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}photos` WHERE farm_id = ? AND entity_type = 'feature' AND entity_id = ? AND deleted_at IS NULL");
            $stmt->execute([$farmId, $areaId]);
            $photoRow = $stmt->fetch();
        }
        $check(
            "the $mode API examples store the photo and update its caption from section 5.8",
            !empty($photo['id'])
                && ($photo['caption'] ?? '') === 'North paddock gate'
                && str_starts_with((string) ($photo['data_url'] ?? ''), 'uploads/photos/')
                && str_starts_with((string) ($photo['thumb_url'] ?? ''), 'data:image/')
                && $photoRow !== false
                && ($photoRow['caption'] ?? '') === 'North paddock gate, dry'
                && str_starts_with((string) ($photoRow['data_url'] ?? ''), 'uploads/photos/')
                && str_starts_with((string) ($photoRow['thumb_url'] ?? ''), 'data:image/'),
            json_encode(['response' => $photo, 'row' => $photoRow])
        );

        $south = false;
        $bella = false;
        $southRecord = false;
        if ($farmId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}features` WHERE farm_id = ? AND name = ? AND deleted_at IS NULL");
            $stmt->execute([$farmId, 'South paddock']);
            $south = $stmt->fetch();
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}livestock` WHERE farm_id = ? AND eid = ? AND deleted_at IS NULL");
            $stmt->execute([$farmId, '982000099900001']);
            $bella = $stmt->fetch();
            if ($south !== false) {
                $stmt = $pdo->prepare("SELECT * FROM `{$prefix}records` WHERE farm_id = ? AND feature_id = ? AND note = ? AND deleted_at IS NULL");
                $stmt->execute([$farmId, (int) $south['id'], 'Placed herd.']);
                $southRecord = $stmt->fetch();
            }
        }
        $southPoints = $south !== false ? json_decode((string) ($south['points'] ?? '[]'), true) : [];
        $check(
            "the $mode API examples import areas, animals and records from section 5.9",
            (int) ($importResult['features'] ?? -1) === 1
                && (int) ($importResult['animals'] ?? -1) === 1
                && (int) ($importResult['records'] ?? -1) === 1
                && (int) ($importResult['animal_records'] ?? -1) === 0
                && (int) ($importResult['reminders'] ?? -1) === 0
                && ($importResult['errors'] ?? null) === []
                && (int) ($importResult['import_id'] ?? 0) > 0
                && !empty($importResult['batch_id'])
                && $south !== false
                && ($south['category'] ?? '') === 'pasture'
                && ($south['notes'] ?? '') === 'River flat.'
                && is_array($southPoints) && count($southPoints) === 4
                && $bella !== false
                && ($bella['name'] ?? '') === 'Bella'
                && abs((float) ($bella['weight_kg'] ?? 0) - 498.0) < 0.001
                && (int) ($bella['area_id'] ?? 0) === (int) ($south['id'] ?? 0)
                && $southRecord !== false
                && ($southRecord['kind'] ?? '') === 'grazing'
                && ($southRecord['record_date'] ?? '') === '2026-12-22',
            json_encode([
                'result' => $importResult,
                'area' => $south,
                'animal' => $bella,
                'record' => $southRecord,
            ])
        );

        $creek = false;
        if ($farmId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}features` WHERE farm_id = ? AND name = ?");
            $stmt->execute([$farmId, 'Creek paddock']);
            $creek = $stmt->fetch();
        }
        $savedIds = is_array($geoSaved['feature_ids'] ?? null) ? $geoSaved['feature_ids'] : [];
        $check(
            "the $mode API examples preview, import and undo GeoJSON from section 5.10",
            (int) ($geoPreview['total'] ?? -1) === 1
                && (int) ($geoPreview['features'] ?? -1) === 1
                && (int) ($geoPreview['skipped'] ?? -1) === 0
                && ($geoPreview['errors'] ?? null) === []
                && (int) ($geoSaved['features'] ?? -1) === 1
                && (int) ($geoSaved['skipped'] ?? -1) === 0
                && ($geoSaved['errors'] ?? null) === []
                && count($savedIds) === 1
                && (int) ($geoSaved['import_id'] ?? 0) > 0
                && !empty($geoSaved['batch_id'])
                && (int) ($geoUndo['features'] ?? -1) === 1
                && (int) ($geoUndo['history_id'] ?? 0) > 0
                && $creek !== false
                && (int) ($creek['id'] ?? 0) === (int) ($savedIds[0] ?? -1)
                && $creek['deleted_at'] !== null
                && ($creek['category'] ?? '') === 'pasture'
                && ($creek['notes'] ?? '') === 'Shade along the creek.',
            json_encode([
                'preview' => $geoPreview,
                'saved' => $geoSaved,
                'undo' => $geoUndo,
                'creek' => $creek,
            ])
        );
        if ($mode === 'login-mode') {
            $retryArea = $pick($state['csrfRetryArea'] ?? null);
            $retryRow = false;
            if ($farmId > 0) {
                $stmt = $pdo->prepare("SELECT * FROM `{$prefix}features` WHERE farm_id = ? AND name = ? AND deleted_at IS NULL");
                $stmt->execute([$farmId, 'CSRF retry paddock']);
                $retryRow = $stmt->fetch();
            }
            $check(
                "the $mode API helper retries after csrf_failed",
                ($retryArea['name'] ?? '') === 'CSRF retry paddock'
                    && (int) ($retryArea['id'] ?? 0) > 0
                    && $retryRow !== false,
                json_encode(['response' => $retryArea, 'row' => $retryRow])
            );
        }
    };

    $verifyBackup = static function (array $run, string $mode) use ($pdo, $prefix, $check): void {
        $summary = is_array($run['summary'] ?? null) ? $run['summary'] : null;
        $check(
            "the $mode backup example runs with no error",
            $run['exit'] === 0 && ($summary['ok'] ?? false) === true,
            (string) ($summary['error'] ?? $run['stderr'] ?? '')
        );
        $state = is_array($summary['state'] ?? null) ? $summary['state'] : [];
        $pick = static fn (mixed $value): array => is_array($value) ? $value : [];
        $farmData = $pick($state['farm'] ?? null);
        $backup = $pick($state['backup'] ?? null);
        $preview = $pick($state['backupPreview'] ?? null);
        $restored = $pick($state['restored'] ?? null);
        $snapshotRestored = $pick($state['snapshotRestored'] ?? null);
        $farmId = (int) ($farmData['id'] ?? 0);
        $backupFarm = $pick($backup['farm'] ?? null);
        $backupFeatures = $pick($backup['features'] ?? null);
        $backupAnimals = $pick($backup['animals'] ?? null);
        $backupRecords = $pick($backup['records'] ?? null);
        $backupReminders = $pick($backup['reminders'] ?? null);
        $backupPhotos = $pick($backup['photos'] ?? null);
        $backupAnimalRecords = $pick($backup['animal_records'] ?? null);
        $backupViews = $pick($backupFarm['saved_views'] ?? null);
        $check(
            "the $mode backup example returns the farm backup from section 5.11",
            $farmId > 0
                && ($backup['format'] ?? '') === 'farm-map-backup'
                && isset($backup['version'])
                && (int) ($backupFarm['id'] ?? 0) === $farmId
                && ($backupFarm['name'] ?? '') === 'Willow Test Farm'
                && ($backupFarm['area_unit'] ?? '') === 'hectares'
                && ($backupFarm['distance_unit'] ?? '') === 'm'
                && ($backupFarm['label_mode'] ?? '') === 'always'
                && count($backupViews) === 1
                && ($backupViews[0]['name'] ?? '') === 'Gate view'
                && count($backupFeatures) === 1
                && count($backupAnimals) === 1
                && count($backupRecords) === 4
                && count($backupAnimalRecords) === 2
                && count($backupReminders) === 1
                && ($backupReminders[0]['title'] ?? '') === 'Check water trough'
                && count($backupPhotos) === 1
                && ($backupPhotos[0]['caption'] ?? '') === 'North paddock gate, dry'
                && ($backupFeatures[0]['name'] ?? '') === 'North paddock'
                && ($backupAnimals[0]['eid'] ?? '') === '982000012345671',
            json_encode(['backup' => $backup, 'farm' => $farmData])
        );
        $check(
            "the $mode backup preview shows counts and changes from section 5.11",
            (int) ($preview['features'] ?? -1) === 1
                && (int) ($preview['animals'] ?? -1) === 1
                && (int) ($preview['records'] ?? -1) === 4
                && (int) ($preview['animal_records'] ?? -1) === 2
                && (int) ($preview['reminders'] ?? -1) === 0
                && (int) ($preview['photos'] ?? -1) === 1
                && isset($preview['version'])
                && ($preview['name'] ?? '') === 'Willow Test Farm (preview)'
                && ($preview['has_farm_settings'] ?? false) === true
                && is_array($preview['current'] ?? null)
                && (int) ($preview['current']['features'] ?? -1) === 1
                && (int) ($preview['current']['reminders'] ?? -1) === 1
                && is_array($preview['changes'] ?? null)
                && (int) ($preview['changes']['features']['delta'] ?? 99) === 0
                && (int) ($preview['changes']['reminders']['delta'] ?? 0) === -1
                && is_array($preview['removed'] ?? null)
                && (int) ($preview['removed']['reminders'] ?? 0) === 1,
            json_encode($preview)
        );
        $restoredFeatures = $pick($restored['features'] ?? null);
        $restoredAnimals = $pick($restored['animals'] ?? null);
        $restoredReminders = $pick($restored['reminders'] ?? null);
        $restoredFeatureId = (int) ($restoredFeatures[0]['id'] ?? 0);
        $restoredAnimal = $pick($restoredAnimals[0] ?? null);
        $check(
            "the $mode backup restore returns the restored rows and snapshot from section 5.11",
            count($restoredFeatures) === 1
                && count($restoredAnimals) === 1
                && count($pick($restored['records'] ?? null)) === 4
                && count($restoredReminders) === 1
                && ($restoredReminders[0]['title'] ?? '') === 'Check water trough'
                && count($pick($restored['animal_records'] ?? null)) === 2
                && (int) ($restored['snapshot_id'] ?? 0) > 0
                && !empty($restored['batch_id'])
                && ($restoredFeatures[0]['name'] ?? '') === 'North paddock'
                && $restoredFeatureId > 0
                && ($restoredAnimal['eid'] ?? '') === '982000012345671',
            json_encode($restored)
        );
        $snapshotFeatures = $pick($snapshotRestored['features'] ?? null);
        $snapshotFeatureId = (int) ($snapshotFeatures[0]['id'] ?? 0);
        $check(
            "the $mode backup snapshot restore returns the farm state from before the restore",
            count($snapshotFeatures) === 1
                && ($snapshotFeatures[0]['name'] ?? '') === 'North paddock'
                && count($pick($snapshotRestored['animals'] ?? null)) === 1
                && count($pick($snapshotRestored['records'] ?? null)) === 4
                && count($pick($snapshotRestored['reminders'] ?? null)) === 1
                && count($pick($snapshotRestored['animal_records'] ?? null)) === 2
                && $snapshotFeatureId > 0
                && !empty($snapshotRestored['batch_id']),
            json_encode($snapshotRestored)
        );
        $feature = false;
        $animal = false;
        $farmRow = false;
        $photoRow = false;
        $reminderCount = 0;
        $animalRecordCount = 0;
        $snapshotRow = false;
        if ($farmId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}farms` WHERE id = ?");
            $stmt->execute([$farmId]);
            $farmRow = $stmt->fetch();
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}features` WHERE farm_id = ? AND name = ? AND deleted_at IS NULL");
            $stmt->execute([$farmId, 'North paddock']);
            $feature = $stmt->fetch();
            if ($feature !== false) {
                $stmt = $pdo->prepare("SELECT * FROM `{$prefix}livestock` WHERE farm_id = ? AND eid = ? AND deleted_at IS NULL");
                $stmt->execute([$farmId, '982000012345671']);
                $animal = $stmt->fetch();
            }
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$prefix}reminders` WHERE farm_id = ? AND deleted_at IS NULL");
            $stmt->execute([$farmId]);
            $reminderCount = (int) $stmt->fetchColumn();
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$prefix}animal_records` WHERE farm_id = ? AND deleted_at IS NULL");
            $stmt->execute([$farmId]);
            $animalRecordCount = (int) $stmt->fetchColumn();
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}photos` WHERE farm_id = ? AND deleted_at IS NULL");
            $stmt->execute([$farmId]);
            $photoRow = $stmt->fetch();
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}backup_snapshots` WHERE id = ? AND farm_id = ?");
            $stmt->execute([(int) ($restored['snapshot_id'] ?? 0), $farmId]);
            $snapshotRow = $stmt->fetch();
        }
        $savedViews = $farmRow !== false ? json_decode((string) ($farmRow['saved_views'] ?? '[]'), true) : [];
        $points = is_array($feature) ? json_decode((string) ($feature['points'] ?? '[]'), true) : [];
        $gates = is_array($feature) ? json_decode((string) ($feature['gates'] ?? '[]'), true) : [];
        $check(
            "the $mode backup snapshot restore keeps settings, links and saved views in the database",
            is_array($farmRow)
                && ($farmRow['name'] ?? '') === 'Willow Test Farm'
                && ($farmRow['area_unit'] ?? '') === 'hectares'
                && ($farmRow['distance_unit'] ?? '') === 'm'
                && ($farmRow['label_mode'] ?? '') === 'always'
                && (bool) ($farmRow['label_names_only'] ?? false) === true
                && is_array($savedViews) && count($savedViews) === 1
                && ($savedViews[0]['name'] ?? '') === 'Gate view'
                && is_array($feature)
                && (int) ($feature['id'] ?? 0) === $snapshotFeatureId
                && ($feature['category'] ?? '') === 'pasture'
                && ($feature['notes'] ?? '') === 'Cattle grazing block.'
                && is_array($points) && count($points) === 4
                && is_array($gates) && count($gates) === 1
                && is_array($animal)
                && ($animal['name'] ?? '') === 'Daisy'
                && (int) ($animal['area_id'] ?? 0) === (int) ($feature['id'] ?? 0)
                && $reminderCount === 1
                && $animalRecordCount === 2
                && is_array($photoRow)
                && ($photoRow['caption'] ?? '') === 'North paddock gate, dry'
                && $snapshotRow !== false,
            json_encode([
                'farm' => $farmRow, 'savedViews' => $savedViews, 'feature' => $feature,
                'animal' => $animal, 'photo' => $photoRow, 'reminderCount' => $reminderCount,
                'animalRecordCount' => $animalRecordCount, 'snapshot' => $snapshotRow,
                'snapshotRestored' => $snapshotRestored,
            ])
        );
    };

    $loginToken = static function (string $base, string $actor, string $password) use ($apiCall): array {
        [$status, $data, $headers] = $apiCall(
            $base, $actor, 'POST', '/farm/api.php?resource=auth',
            ['username' => $actor, 'password' => $password], ['X-Farm-Request' => '1']
        );
        $token = preg_match('/^X-Farm-CSRF:\s*([^\r\n]+)/mi', $headers, $match) ? trim($match[1]) : '';
        return [$status, $data, $token];
    };
    $verifyTokens = static function (array $run, string $base, string $mode) use ($pdo, $prefix, $check, $apiCall): void {
        $summary = is_array($run['summary'] ?? null) ? $run['summary'] : null;
        $check(
            "the $mode token example runs with no error",
            $run['exit'] === 0 && ($summary['ok'] ?? false) === true,
            (string) ($summary['error'] ?? $run['stderr'] ?? '')
        );
        $state = is_array($summary['state'] ?? null) ? $summary['state'] : [];
        $pick = static fn (mixed $value): array => is_array($value) ? $value : [];
        $farmData = $pick($state['farm'] ?? null);
        $tokenResult = $pick($state['tokenResult'] ?? null);
        $denied = $pick($state['denied'] ?? null);
        $writeToken = $pick($state['writeToken'] ?? null);
        $createdArea = $pick($state['createdArea'] ?? null);
        $backupDenied = $pick($state['backupDenied'] ?? null);
        $revokedBody = $pick($state['revokedBody'] ?? null);
        $features = $pick($state['features'] ?? null);
        $featureNames = array_map(static fn (mixed $row): string => is_array($row) ? (string) ($row['name'] ?? '') : '', $features);
        $farmId = (int) ($farmData['id'] ?? 0);
        $tokenRow = false;
        $writeRow = false;
        $tokenPaddock = false;
        if ($farmId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}api_tokens` WHERE farm_id = ? AND label = ?");
            $stmt->execute([$farmId, 'Report job']);
            $tokenRow = $stmt->fetch();
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}api_tokens` WHERE farm_id = ? AND label = ?");
            $stmt->execute([$farmId, 'Weekly report']);
            $writeRow = $stmt->fetch();
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}features` WHERE farm_id = ? AND name = ? AND deleted_at IS NULL");
            $stmt->execute([$farmId, 'Token paddock']);
            $tokenPaddock = $stmt->fetch();
        }
        $token = (string) ($tokenResult['token'] ?? '');
        $writeTokenValue = (string) ($writeToken['token'] ?? '');
        $check(
            "the $mode token example creates and uses a read token from section 5.12",
            $farmId > 0
                && $token !== ''
                && str_starts_with($token, 'farm_')
                && ($tokenResult['scope'] ?? '') === 'read'
                && (int) ($state['tokenReadStatus'] ?? 0) === 200
                && in_array('North paddock', $featureNames, true)
                && (int) ($state['tokenWriteStatus'] ?? 0) === 403
                && ($denied['code'] ?? '') === 'forbidden_role'
                && ($denied['error'] ?? '') === 'This API token is read-only.'
                && $tokenRow !== false
                && (int) ($tokenRow['id'] ?? 0) === (int) ($tokenResult['id'] ?? 0)
                && ($tokenRow['scope'] ?? '') === 'read'
                && ($tokenRow['token_hash'] ?? '') !== $token,
            json_encode([
                'farm' => $farmData, 'tokenResult' => $tokenResult,
                'tokenReadStatus' => $state['tokenReadStatus'] ?? null,
                'featureNames' => $featureNames, 'tokenWriteStatus' => $state['tokenWriteStatus'] ?? null,
                'denied' => $denied, 'tokenRow' => $tokenRow,
            ])
        );
        $check(
            "the $mode token example creates and revokes an expiring write token",
            $writeTokenValue !== ''
                && ($writeToken['scope'] ?? '') === 'write'
                && ($writeToken['expires_at'] ?? '') === '2030-01-31 23:59:59'
                && (int) ($state['tokenCreateStatus'] ?? 0) === 201
                && ($createdArea['name'] ?? '') === 'Token paddock'
                && (int) ($createdArea['id'] ?? 0) > 0
                && $tokenPaddock !== false
                && (int) ($tokenPaddock['id'] ?? 0) === (int) ($createdArea['id'] ?? -1)
                && (int) ($state['tokenBackupStatus'] ?? 0) === 403
                && ($backupDenied['code'] ?? '') === 'forbidden_role'
                && ($backupDenied['error'] ?? '') === 'This API token cannot use that resource.'
                && (int) ($state['revokedReadStatus'] ?? 0) === 401
                && ($revokedBody['code'] ?? '') === 'invalid_token'
                && $writeRow !== false
                && $writeRow['revoked_at'] !== null
                && ($writeRow['scope'] ?? '') === 'write'
                && ($writeRow['expires_at'] ?? '') === '2030-01-31 23:59:59'
                && ($writeRow['token_hash'] ?? '') !== $writeTokenValue,
            json_encode([
                'writeToken' => $writeToken, 'createdArea' => $createdArea,
                'tokenCreateStatus' => $state['tokenCreateStatus'] ?? null,
                'tokenBackupStatus' => $state['tokenBackupStatus'] ?? null, 'backupDenied' => $backupDenied,
                'revokedReadStatus' => $state['revokedReadStatus'] ?? null,
                'revokedBody' => $revokedBody, 'writeRow' => $writeRow, 'tokenPaddock' => $tokenPaddock,
            ])
        );
        $headerStatus = 0;
        $headerData = null;
        $otherStatus = 0;
        $otherData = null;
        $otherFarmId = 0;
        if ($farmId > 0) {
            $stmt = $pdo->prepare("SELECT id FROM `{$prefix}farms` WHERE id <> ? ORDER BY id LIMIT 1");
            $stmt->execute([$farmId]);
            $otherFarmId = (int) ($stmt->fetchColumn() ?: $farmId + 1);
        }
        if ($token !== '' && $farmId > 0) {
            [$headerStatus, $headerData] = $apiCall(
                $base, 'token-header-' . $mode, 'GET', '/farm/api.php?resource=features&farm=' . $farmId,
                null, ['X-Farm-API-Token' => $token]
            );
            [$otherStatus, $otherData] = $apiCall(
                $base, 'token-header-' . $mode, 'GET', '/farm/api.php?resource=features&farm=' . $otherFarmId,
                null, ['X-Farm-API-Token' => $token]
            );
        }
        $check(
            "the $mode API token works with X-Farm-API-Token and stays on its farm",
            $headerStatus === 200 && is_array($headerData) && count($headerData) >= 1
                && $otherStatus === 403 && ($otherData['code'] ?? '') === 'forbidden_farm',
            json_encode(['headerStatus' => $headerStatus, 'otherStatus' => $otherStatus, 'other' => $otherData])
        );
        $expiredStatus = 0;
        $expiredData = null;
        if ($farmId > 0 && $token !== '' && is_array($tokenRow)) {
            $update = $pdo->prepare("UPDATE `{$prefix}api_tokens` SET expires_at = ? WHERE id = ? AND farm_id = ?");
            $update->execute(['2020-01-01 00:00:00', (int) $tokenRow['id'], $farmId]);
            [$expiredStatus, $expiredData] = $apiCall(
                $base, 'token-expired-' . $mode, 'GET', '/farm/api.php?resource=features&farm=' . $farmId,
                null, ['Authorization' => 'Bearer ' . $token]
            );
        }
        $check(
            "the $mode expired API token is refused with 401",
            $expiredStatus === 401 && ($expiredData['code'] ?? '') === 'invalid_token',
            json_encode(['status' => $expiredStatus, 'body' => $expiredData])
        );
    };
    $verifyLoginRules = static function (string $base) use ($apiCall, $loginToken, $check, $loginUser, $loginPassword, $suffix): void {
        $write = static fn (string $csrf): array => ['X-Farm-Request' => '1', 'X-Farm-CSRF' => $csrf];
        $areaBody = static fn (string $name): array => [
            'name' => $name,
            'category' => 'pasture',
            'points' => [[-37.65, 144.75], [-37.65, 144.751], [-37.651, 144.751]],
        ];
        [$mgrStatus, $mgrData, $mgrCsrf] = $loginToken($base, $loginUser, $loginPassword);
        $check(
            'login mode manager sign-in returns a session and CSRF token',
            $mgrStatus === 200 && ($mgrData['user']['role'] ?? '') === 'manager' && strlen($mgrCsrf) === 64,
            json_encode(['status' => $mgrStatus, 'data' => $mgrData, 'csrf' => strlen($mgrCsrf)])
        );
        [$roleFarmStatus, $roleFarm] = $apiCall(
            $base, $loginUser, 'POST', '/farm/api.php?resource=farms',
            ['name' => 'Role Test Farm ' . $suffix, 'timezone' => 'UTC'], $write($mgrCsrf)
        );
        $roleFarmId = (int) ($roleFarm['id'] ?? 0);
        $check(
            'login mode manager can create a role test farm',
            $roleFarmStatus === 201 && $roleFarmId > 0,
            json_encode(['status' => $roleFarmStatus, 'farm' => $roleFarm])
        );

        [$viewerStatus, $viewerData, $viewerCsrf] = $loginToken($base, 'viewer', $loginPassword);
        [$viewerReadStatus, $viewerRead] = $apiCall($base, 'viewer', 'GET', '/farm/api.php?resource=features&farm=' . $roleFarmId, null, ['X-Farm-Request' => '1']);
        [$viewerWriteStatus, $viewerWrite] = $apiCall($base, 'viewer', 'POST', '/farm/api.php?resource=features&farm=' . $roleFarmId, $areaBody('Viewer area'), $write($viewerCsrf));
        $check(
            'login viewer can read but cannot add an area',
            $viewerStatus === 200 && ($viewerData['user']['role'] ?? '') === 'viewer'
                && $viewerReadStatus === 200 && is_array($viewerRead)
                && $viewerWriteStatus === 403 && ($viewerWrite['code'] ?? '') === 'forbidden_role',
            json_encode(['login' => $viewerStatus, 'read' => $viewerReadStatus, 'write' => $viewerWriteStatus, 'body' => $viewerWrite])
        );

        [$workerStatus, $workerData, $workerCsrf] = $loginToken($base, 'worker', $loginPassword);
        $workerEid = 'ROLEW-' . $suffix;
        [$workerCowStatus, $workerCow] = $apiCall($base, 'worker', 'POST', '/farm/api.php?resource=livestock&farm=' . $roleFarmId, ['eid' => $workerEid, 'name' => 'Worker cow', 'species' => 'Cattle'], $write($workerCsrf));
        $workerCowId = (int) ($workerCow['id'] ?? 0);
        [$workerFeatureStatus, $workerFeature] = $apiCall($base, 'worker', 'POST', '/farm/api.php?resource=features&farm=' . $roleFarmId, $areaBody('Worker area'), $write($workerCsrf));
        [$workerDeleteStatus, $workerDelete] = $apiCall($base, 'worker', 'DELETE', '/farm/api.php?resource=livestock&id=' . $workerCowId . '&farm=' . $roleFarmId, null, $write($workerCsrf));
        [$workerSettingsStatus, $workerSettings] = $apiCall($base, 'worker', 'PATCH', '/farm/api.php?resource=farms&id=' . $roleFarmId, ['label_mode' => 'off'], $write($workerCsrf));
        [$workerImportStatus, $workerImport] = $apiCall($base, 'worker', 'POST', '/farm/api.php?resource=import&farm=' . $roleFarmId, ['features' => []], $write($workerCsrf));
        [$workerExportStatus, $workerExport] = $apiCall($base, 'worker', 'GET', '/farm/api.php?resource=export&type=features&farm=' . $roleFarmId, null, ['X-Farm-Request' => '1']);
        [$workerBackupStatus, $workerBackup] = $apiCall($base, 'worker', 'GET', '/farm/api.php?resource=backup&farm=' . $roleFarmId, null, ['X-Farm-Request' => '1']);
        $check(
            'login worker can add a cow but cannot change areas, settings, imports, exports, backups or delete',
            $workerStatus === 200 && ($workerData['user']['role'] ?? '') === 'worker'
                && $workerCowStatus === 201 && $workerCowId > 0
                && $workerFeatureStatus === 403 && ($workerFeature['code'] ?? '') === 'forbidden_role'
                && $workerDeleteStatus === 403 && ($workerDelete['code'] ?? '') === 'forbidden_role'
                && $workerSettingsStatus === 403 && ($workerSettings['code'] ?? '') === 'forbidden_role'
                && $workerImportStatus === 403 && ($workerImport['code'] ?? '') === 'forbidden_role'
                && $workerExportStatus === 403 && ($workerExport['code'] ?? '') === 'forbidden_role'
                && $workerBackupStatus === 403 && ($workerBackup['code'] ?? '') === 'forbidden_role',
            json_encode([
                'login' => $workerStatus, 'cow' => $workerCowStatus, 'feature' => $workerFeatureStatus,
                'delete' => $workerDeleteStatus, 'settings' => $workerSettingsStatus,
                'import' => $workerImportStatus, 'export' => $workerExportStatus, 'backup' => $workerBackupStatus,
            ])
        );

        [$editorStatus, $editorData, $editorCsrf] = $loginToken($base, 'editor', $loginPassword);
        [$editorFeatureStatus, $editorFeature] = $apiCall($base, 'editor', 'POST', '/farm/api.php?resource=features&farm=' . $roleFarmId, $areaBody('Editor area'), $write($editorCsrf));
        $editorFeatureId = (int) ($editorFeature['id'] ?? 0);
        [$editorDeleteStatus, $editorDelete] = $apiCall($base, 'editor', 'DELETE', '/farm/api.php?resource=features&id=' . $editorFeatureId . '&farm=' . $roleFarmId, null, $write($editorCsrf));
        [$editorBulkStatus, $editorBulk] = $apiCall($base, 'editor', 'POST', '/farm/api.php?resource=animal-records&farm=' . $roleFarmId, ['animal_ids' => [$workerCowId, 999999], 'kind' => 'treatment', 'record_date' => '2026-12-22', 'note' => 'Bulk check'], $write($editorCsrf));
        [$editorImportStatus, $editorImport] = $apiCall($base, 'editor', 'POST', '/farm/api.php?resource=import&farm=' . $roleFarmId, ['features' => []], $write($editorCsrf));
        [$editorTokenStatus, $editorToken] = $apiCall($base, 'editor', 'POST', '/farm/api.php?resource=api-tokens&farm=' . $roleFarmId, ['label' => 'Editor token', 'scope' => 'read'], $write($editorCsrf));
        [$editorSettingsStatus, $editorSettings] = $apiCall($base, 'editor', 'PATCH', '/farm/api.php?resource=farms&id=' . $roleFarmId, ['label_mode' => 'off'], $write($editorCsrf));
        $check(
            'login editor can edit areas and settings but cannot delete, bulk edit, import or create tokens',
            $editorStatus === 200 && ($editorData['user']['role'] ?? '') === 'editor'
                && $editorFeatureStatus === 201 && $editorFeatureId > 0
                && $editorDeleteStatus === 403 && ($editorDelete['code'] ?? '') === 'forbidden_role'
                && $editorBulkStatus === 403 && ($editorBulk['code'] ?? '') === 'forbidden_role'
                && $editorImportStatus === 403 && ($editorImport['code'] ?? '') === 'forbidden_role'
                && $editorTokenStatus === 403 && ($editorToken['code'] ?? '') === 'forbidden_role'
                && $editorSettingsStatus === 200,
            json_encode([
                'login' => $editorStatus, 'feature' => $editorFeatureStatus, 'delete' => $editorDeleteStatus,
                'bulk' => $editorBulkStatus, 'import' => $editorImportStatus, 'token' => $editorTokenStatus,
                'settings' => $editorSettingsStatus,
            ])
        );

        [$managerFeatureStatus, $managerFeature] = $apiCall($base, $loginUser, 'POST', '/farm/api.php?resource=features&farm=' . $roleFarmId, $areaBody('Manager area'), $write($mgrCsrf));
        $managerFeatureId = (int) ($managerFeature['id'] ?? 0);
        [$managerDeleteStatus] = $apiCall($base, $loginUser, 'DELETE', '/farm/api.php?resource=features&id=' . $managerFeatureId . '&farm=' . $roleFarmId, null, $write($mgrCsrf));
        $check(
            'login manager can add and delete an area',
            $managerFeatureStatus === 201 && $managerFeatureId > 0 && $managerDeleteStatus === 204,
            json_encode(['create' => $managerFeatureStatus, 'delete' => $managerDeleteStatus])
        );

        [$guestStatus, $guestData] = $apiCall($base, 'guest', 'GET', '/farm/api.php?resource=features&farm=1');
        $check(
            'login mode refuses a request with no session',
            $guestStatus === 401 && ($guestData['code'] ?? '') === 'auth_required',
            json_encode(['status' => $guestStatus, 'body' => $guestData])
        );
        [$noHeaderStatus, $noHeader] = $apiCall($base, $loginUser, 'POST', '/farm/api.php?resource=features&farm=' . $roleFarmId, $areaBody('No header area'), ['X-Farm-CSRF' => $mgrCsrf]);
        [$noCsrfStatus, $noCsrf] = $apiCall($base, $loginUser, 'POST', '/farm/api.php?resource=features&farm=' . $roleFarmId, $areaBody('No csrf area'), ['X-Farm-Request' => '1']);
        $check(
            'login mode writes need X-Farm-Request and X-Farm-CSRF',
            $noHeaderStatus === 403 && ($noHeader['code'] ?? '') === 'csrf_failed'
                && $noCsrfStatus === 403 && ($noCsrf['code'] ?? '') === 'csrf_failed',
            json_encode(['noHeader' => $noHeaderStatus, 'noCsrf' => $noCsrfStatus])
        );
        [$badJsonStatus, $badJson] = $apiCall(
            $base, $loginUser, 'POST', '/farm/api.php?resource=features&farm=' . $roleFarmId,
            null, ['X-Farm-Request' => '1', 'X-Farm-CSRF' => $mgrCsrf, 'Content-Type' => 'application/json'], '{bad'
        );
        [$noNameStatus, $noName] = $apiCall($base, $loginUser, 'POST', '/farm/api.php?resource=features&farm=' . $roleFarmId, ['category' => 'pasture', 'points' => $areaBody('x')['points']], $write($mgrCsrf));
        $check(
            'documented API errors return a JSON error message',
            $badJsonStatus === 400 && ($badJson['error'] ?? '') === 'The request body must be JSON.'
                && $noNameStatus === 400 && ($noName['error'] ?? '') === 'Give the area a name.',
            json_encode(['badJson' => [$badJsonStatus, $badJson], 'noName' => [$noNameStatus, $noName]])
        );
    };
    $verifyCms = static function (array $run, string $base) use ($pdo, $prefix, $check, $apiCall): void {
        [$guestStatus, $guestData] = $apiCall($base, 'cms-guest', 'GET', '/farm/api.php?resource=auth');
        $check(
            'CMS mode refuses a request with no CMS session',
            $guestStatus === 401 && ($guestData['code'] ?? '') === 'auth_required',
            json_encode(['status' => $guestStatus, 'body' => $guestData])
        );
        $summary = is_array($run['summary'] ?? null) ? $run['summary'] : null;
        $check(
            'the CMS mode helper example runs with the CMS session and CSRF header',
            $run['exit'] === 0 && ($summary['ok'] ?? false) === true,
            (string) ($summary['error'] ?? $run['stderr'] ?? '')
        );
        $state = is_array($summary['state'] ?? null) ? $summary['state'] : [];
        $pick = static fn (mixed $value): array => is_array($value) ? $value : [];
        $cmsFarm = $pick($state['cmsFarm'] ?? null);
        $cmsArea = $pick($state['cmsArea'] ?? null);
        $cmsAuth = $pick($state['cmsAuth'] ?? null);
        $farmId = (int) ($cmsFarm['id'] ?? 0);
        $farmRow = false;
        $areaRow = false;
        if ($farmId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}farms` WHERE id = ?");
            $stmt->execute([$farmId]);
            $farmRow = $stmt->fetch();
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}features` WHERE farm_id = ? AND name = ? AND deleted_at IS NULL");
            $stmt->execute([$farmId, 'CMS paddock']);
            $areaRow = $stmt->fetch();
        }
        $check(
            'the CMS mode helper creates a farm and area with the CMS role',
            (int) ($state['cmsSessionStatus'] ?? 0) === 200
                && ($cmsAuth['mode'] ?? '') === 'cms'
                && ($cmsAuth['user']['username'] ?? '') === 'cms-manager'
                && ($cmsAuth['user']['role'] ?? '') === 'manager'
                && $farmRow !== false && ($farmRow['name'] ?? '') === 'CMS Guide Farm'
                && $areaRow !== false && (int) ($areaRow['farm_id'] ?? 0) === $farmId
                && (int) ($cmsArea['id'] ?? 0) === (int) ($areaRow['id'] ?? -1),
            json_encode(['state' => $state, 'farm' => $farmRow, 'area' => $areaRow])
        );
    };

    $verifyBrowser = static function (string $base, string $mode) use ($check, $farmRoot, $webRoot, $tempRoot, $minimalHtml, $minimalJs, $seedHtml, $seedJs, $hostCode, $loginUser, $loginPassword, $removeDir, $cspHeader): void {
        $label = $mode . '-mode';
        $probeHeadJs = <<<'JS'
window.__embedProbeErrors = [];
window.addEventListener('error', function (event) { if (!String(event.message || '').includes('ResizeObserver loop')) window.__embedProbeErrors.push((event.message || 'error') + ' @ ' + (event.filename || '') + ':' + (event.lineno || 0)); });
window.addEventListener('unhandledrejection', function (event) { window.__embedProbeErrors.push((event.reason && event.reason.message) || String(event.reason)); });
window.__embedPost = function (name, checks) { parent.postMessage({ source: 'embed-browser-probe', name: name, checks: checks }, '*'); };
window.__embedSheetOk = function () {
  return [...document.styleSheets].some(function (sheet) {
    try { return (sheet.href || '').includes('/farm/farm-editor.css') && sheet.cssRules.length > 0; } catch (error) { return false; }
  });
};
window.__embedSignIn = async function (username, password) {
  const response = await fetch('/farm/api.php?resource=auth', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-Farm-Request': '1' },
    body: JSON.stringify({ username: username, password: password }),
  });
  if (!response.ok) throw new Error('Sign in failed (' + response.status + ').');
};
window.__embedCspViolations = [];
document.addEventListener('securitypolicyviolation', function (event) { window.__embedCspViolations.push((event.violatedDirective || 'directive') + ' ' + (event.blockedURI || 'inline')); });
JS;
        $probeHead = "<script>\n" . $probeHeadJs . "\n</script>";
        $insertHead = static function (string $html, string $head): string {
            $result = preg_replace('/<head>/i', "<head>\n" . $head, $html, 1);
            return is_string($result) ? $result : $html;
        };
        $insertBeforeModule = static function (string $html, string $module): string {
            $position = preg_match('/<script\b[^>]*\btype=["\']module["\'][^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE)
                ? $match[0][1] : false;
            if ($position === false) {
                return $html . "\n" . $module;
            }
            return substr($html, 0, $position) . $module . "\n" . substr($html, $position);
        };
        $minimalProbe = <<<'JS'
<script type="module">
const mount = document.getElementById('farm');
let sent = false;
const finish = (checks) => {
  if (sent) return;
  sent = true;
  window.__embedPost('minimal', checks);
};
const timer = setTimeout(() => finish([
  { name: 'minimal embed loads files and emits farm-editor:ready', ok: false, detail: JSON.stringify({ error: 'ready timeout', errors: window.__embedProbeErrors }) },
  { name: 'minimal embed shows the editor in the mount', ok: false, detail: 'timeout' },
]), 10000);
mount.addEventListener('farm-editor:ready', (event) => {
  clearTimeout(timer);
  const ready = event.detail || {};
  setTimeout(() => {
    const sheetOk = window.__embedSheetOk();
    finish([
      { name: 'minimal embed loads files and emits farm-editor:ready', ok: ready.farmId > 0 && typeof window.AuroraBox !== 'undefined' && sheetOk && mount.classList.contains('fe-mount') && window.__embedProbeErrors.length === 0, detail: JSON.stringify({ ready, aurora: typeof window.AuroraBox, sheetOk, mountClass: mount.className, errors: window.__embedProbeErrors }) },
      { name: 'minimal embed shows the editor in the mount', ok: Boolean(mount.querySelector('.fe-app')) && mount.children.length > 0, detail: JSON.stringify({ children: mount.children.length }) },
    ]);
  }, 250);
}, { once: true });
</script>
JS;
        if ($minimalJs !== '') {
            file_put_contents($farmRoot . '/start-editor.js', $minimalJs);
        }
        $minimalPage = $minimalHtml !== '' ? $insertBeforeModule($insertHead($minimalHtml, $probeHead), $minimalProbe) : $probeHead;
        file_put_contents($farmRoot . '/minimal-embed.html', $minimalPage);

        $seedModule = $seedJs;
        if ($mode === 'login' && $seedModule !== '') {
            $replaced = preg_replace(
                '/^[ \t]*\/\/[ \t]*await\s+signIn\([^\n]*\);[ \t]*$/m',
                '  await signIn(' . json_encode($loginUser) . ', ' . json_encode($loginPassword) . ');',
                $seedModule,
                1
            );
            if (is_string($replaced)) {
                $seedModule = $replaced;
            }
        }
        if ($seedModule !== '') {
            file_put_contents($farmRoot . '/seed-example.js', $seedModule);
        }
        $pageProbeJs = <<<'JS'
const mount = document.getElementById('farm');
let sent = false;
const extraDetail = __EXTRA_DETAIL__;
const finish = (checks) => {
  if (sent) return;
  sent = true;
  clearTimeout(timer);
  window.__embedPost('__POST_NAME__', checks);
};
const timer = setTimeout(() => finish([
  { name: '__TITLE__ loads the editor files and opens the new farm', ok: false, detail: JSON.stringify({ error: 'ready timeout', errors: window.__embedProbeErrors, extra: extraDetail }) },
  { name: '__TITLE__ shows the seeded area in the map panel', ok: false, detail: 'timeout' },
]), 12000);
mount.addEventListener('farm-editor:ready', async (event) => {
  const ready = event.detail || {};
  const pageFarm = Number(new URLSearchParams(location.search).get('farm')) || 0;
  let featureShown = false;
  const start = Date.now();
  while (Date.now() - start < 8000 && !featureShown) {
    featureShown = [...document.querySelectorAll('[data-feature-row]')].some((row) => (row.textContent || '').includes('North paddock'));
    if (!featureShown) await new Promise((resolve) => setTimeout(resolve, 100));
  }
  const sheetOk = window.__embedSheetOk();
  finish([
    { name: '__TITLE__ loads the editor files and opens the new farm', ok: ready.farmId > 0 && ready.farmId === pageFarm && window.__embedProbeErrors.length === 0 && sheetOk && typeof window.AuroraBox !== 'undefined' && mount.classList.contains('fe-mount') && __EXTRA_OK__, detail: JSON.stringify({ ready, pageFarm, sheetOk, aurora: typeof window.AuroraBox, mountClass: mount.className, errors: window.__embedProbeErrors, extra: extraDetail }) },
    { name: '__TITLE__ shows the seeded area in the map panel', ok: featureShown, detail: JSON.stringify({ rows: document.querySelectorAll('[data-feature-row]').length }) },
  ]);
}, { once: true });
JS;
        $pageProbe = static function (string $postName, string $title, string $extraOk, string $extraDetail) use ($pageProbeJs): string {
            return str_replace(
                ['__POST_NAME__', '__TITLE__', '__EXTRA_OK__', '__EXTRA_DETAIL__'],
                [$postName, $title, $extraOk, $extraDetail],
                $pageProbeJs
            );
        };
        $seedProbe = "<script type=\"module\">\n" . $pageProbe('seed', 'seed page', 'true', 'null') . "\n</script>";
        $seedPage = $insertBeforeModule($insertHead($seedHtml, $probeHead), $seedProbe);
        file_put_contents($farmRoot . '/seed-page.html', $seedPage);

        $cspProbeJs = $pageProbe('csp', 'CSP page', 'window.__embedCspViolations.length === 0', 'window.__embedCspViolations');
        file_put_contents($farmRoot . '/csp-head.js', $probeHeadJs);
        file_put_contents($farmRoot . '/csp-probe.js', $cspProbeJs);
        $cspPageHtml = $insertBeforeModule(
            $insertHead($seedHtml, '<script src="/farm/csp-head.js"></script>'),
            '<script type="module" src="/farm/csp-probe.js"></script>'
        );
        file_put_contents($farmRoot . '/csp-page.php', '<?php header(' . var_export($cspHeader, true) . '); ?>' . "\n" . $cspPageHtml);
        $cspContext = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]);
        @file_get_contents($base . '/farm/csp-page.php', false, $cspContext);
        $cspHeaderLines = $http_response_header ?? [];
        $check(
            "the $label CSP page sends the guide Content-Security-Policy header",
            str_contains(implode("\n", $cspHeaderLines), $cspHeader),
            json_encode($cspHeaderLines)
        );

        $hostModule = "import { createFarmEditor } from '/farm/farm-editor.js';\n";
        $hostLogin = $mode === 'login'
            ? 'await window.__embedSignIn(' . json_encode($loginUser) . ', ' . json_encode($loginPassword) . ");\n"
            : '';
        $hostChecks = <<<'JS'
const hostChecks = [];
const addHost = (name, ok, detail = '') => hostChecks.push({ name, ok, detail: ok ? '' : detail });
addHost('host lifecycle example emits ready, permissionschange and farmchange', farmId > 0 && events.some((event) => event.name === 'ready') && events.some((event) => event.name === 'permissionschange') && events.some((event) => event.name === 'farmchange'), JSON.stringify(events));
addHost('host lifecycle example changes permissions and reads readOnly from getState', before.readOnly === false && workerPermissions.edit === true && workerPermissions.delete === false && workerPermissions.bulk === false && workerPermissions.structure === false && workerReadOnly === false, JSON.stringify({ before: before.permissions, workerPermissions, workerReadOnly }));
addHost('host lifecycle example refreshes, switches farm, sets map style and destroys', switched === true && after.farmId === farmId && after.mapStyle === 'streets' && after.readOnly === false && mount.innerHTML === '' && !mount.classList.contains('fe-mount'), JSON.stringify({ switched, farmId: after.farmId, mapStyle: after.mapStyle, readOnly: after.readOnly, mountEmpty: mount.innerHTML === '', mountClass: mount.className }));
addHost('host lifecycle page has no errors', window.__embedProbeErrors.length === 0, JSON.stringify(window.__embedProbeErrors));
window.__embedPost('host', hostChecks);
JS;
        $hostModule .= "try {\n" . $hostLogin . $hostCode . "\n" . $hostChecks
            . "\n} catch (error) {\n  window.__embedPost('host', [{ name: 'host lifecycle example runs', ok: false, detail: error && error.message ? error.message : String(error) }]);\n}\n";
        $hostPage = '<!doctype html><html><head><meta charset="utf-8"><title>Host lifecycle check</title>' . $probeHead
            . '<style>html,body{height:100%;margin:0}#farm{height:600px}</style></head><body data-theme="light"><div id="farm"></div>'
            . '<script src="/farm/vendor/aurorabox.min.js"></script><script type="module">' . $hostModule . '</script></body></html>';
        file_put_contents($farmRoot . '/host-page.html', $hostPage);

        $rolesModule = <<<'JS'
import { createFarmEditor } from '/farm/farm-editor.js';
const mode = __MODE__;
const loginUser = __LOGIN_USER__;
const loginPassword = __LOGIN_PASSWORD__;
const checks = [];
const add = (name, ok, detail = '') => checks.push({ name, ok, detail: ok ? '' : detail });
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const make = (options = {}, data = {}) => {
  const el = document.createElement('div');
  el.id = 'farm';
  el.style.height = '300px';
  for (const [key, value] of Object.entries(data)) el.dataset[key] = value;
  document.getElementById('roles-root').appendChild(el);
  const ed = createFarmEditor(el, options);
  const state = ed.getState();
  return { el, ed, state };
};
const dispose = (item) => { item.ed.destroy(); item.el.remove(); };
const perms = (state, edit, del, bulk, structure) => state.permissions.edit === edit && state.permissions.delete === del && state.permissions.bulk === bulk && state.permissions.structure === structure;
try {
  if (mode === 'login') await window.__embedSignIn(loginUser, loginPassword);
  localStorage.clear();
  const roleCases = [
    ['viewer role is read-only', { role: 'viewer' }, {}, true, [false, false, false, false]],
    ['worker role can edit records but not delete or use bulk actions', { role: 'worker' }, {}, false, [true, false, false, false]],
    ['editor role can edit structure but not delete or use bulk actions', { role: 'editor' }, {}, false, [true, false, false, true]],
    ['manager role has edit, delete and bulk permissions', { role: 'manager' }, {}, false, [true, true, true, true]],
    ['an unknown host role falls back to read-only viewer', { role: 'unknown' }, {}, true, [false, false, false, false]],
    ['permissions can only narrow the role', { role: 'editor', permissions: { edit: true, delete: true, bulk: true } }, {}, false, [true, false, false, true]],
    ['setting edit, delete and bulk false makes the editor read-only', { role: 'manager', permissions: { edit: false, delete: false, bulk: false } }, {}, true, [false, false, false, false]],
    ['bad JSON in data-permissions makes the editor read-only', {}, { permissions: '{bad' }, true, [false, false, false, false]],
  ];
  for (const [name, options, data, readOnly, expected] of roleCases) {
    const item = make(options, data);
    const state = item.state;
    add(name, state.readOnly === readOnly && perms(state, ...expected), JSON.stringify({ permissions: state.permissions, readOnly: state.readOnly }));
    dispose(item);
  }
  let x = make({ role: 'manager', mapStyle: 'satellite' }, { role: 'viewer', mapStyle: 'streets' });
  add('JavaScript options win over mount data attributes', x.state.readOnly === false && perms(x.state, true, true, true, true) && x.state.mapStyle === 'satellite', JSON.stringify({ permissions: x.state.permissions, readOnly: x.state.readOnly, mapStyle: x.state.mapStyle }));
  dispose(x);
  x = make({}, { mapStyle: 'streets' });
  add('mount data-map-style starts the map style', x.state.mapStyle === 'streets', JSON.stringify({ mapStyle: x.state.mapStyle }));
  dispose(x);
  x = make({ role: 'editor' });
  const returned = x.ed.setPermissions({ role: 'worker' });
  const workerState = x.ed.getState();
  const locked = x.ed.setPermissions({ role: 'viewer' });
  const lockedState = x.ed.getState();
  add('setPermissions updates permissions and returns the new permissions object', returned.edit === true && returned.delete === false && returned.bulk === false && returned.structure === false && workerState.readOnly === false && workerState.permissions.edit === true && workerState.permissions.structure === false && locked.edit === false && locked.delete === false && locked.bulk === false && lockedState.readOnly === true, JSON.stringify({ returned, worker: workerState.permissions, locked, readOnly: lockedState.readOnly }));
  dispose(x);
  if (mode === 'login') {
    await window.__embedSignIn('editor', loginPassword);
    const serverCase = make({ role: 'manager', storageKey: 'farm-server-role-check-' + Date.now() });
    const start = Date.now();
    while (Date.now() - start < 6000 && serverCase.ed.getState().serverRole !== 'editor') await wait(100);
    const state = serverCase.ed.getState();
    add('a narrower server role limits the host manager role', state.serverRole === 'editor' && state.readOnly === false && perms(state, true, false, false, true), JSON.stringify({ serverRole: state.serverRole, permissions: state.permissions, readOnly: state.readOnly }));
    dispose(serverCase);
  }
  add('roles browser page has no errors', window.__embedProbeErrors.length === 0, JSON.stringify(window.__embedProbeErrors));
} catch (error) {
  add('roles browser page runs', false, error && error.message ? error.message : String(error));
}
window.__embedPost('roles', checks);
JS;
        $rolesModule = str_replace(
            ['__MODE__', '__LOGIN_USER__', '__LOGIN_PASSWORD__'],
            [(string) json_encode($mode), (string) json_encode($loginUser), (string) json_encode($loginPassword)],
            $rolesModule
        );
        $rolesPage = '<!doctype html><html><head><meta charset="utf-8"><title>Roles browser check</title>' . $probeHead
            . '</head><body data-theme="light"><div id="roles-root"></div>'
            . '<script src="/farm/vendor/aurorabox.min.js"></script><script type="module">' . $rolesModule . '</script></body></html>';
        file_put_contents($farmRoot . '/roles-page.html', $rolesPage);

        $expected = ['seed', 'minimal', 'csp', 'host', 'roles'];
        $pageFiles = [
            'minimal' => '/farm/minimal-embed.html',
            'seed' => '/farm/seed-page.html',
            'csp' => '/farm/csp-page.php',
            'host' => '/farm/host-page.html',
            'roles' => '/farm/roles-page.html',
        ];
        $wrapperJs = <<<'JS'
const expected = __EXPECTED__;
const pageFiles = __PAGE_FILES__;
const results = {};
const errors = [];
let index = 0;
let frame = null;
let finished = false;
window.addEventListener('error', (event) => { if (!String(event.message || '').includes('ResizeObserver loop')) errors.push(event.message || 'error'); });
window.addEventListener('unhandledrejection', (event) => errors.push((event.reason && event.reason.message) || String(event.reason)));
function loadNext() {
  if (index >= expected.length) {
    finish();
    return;
  }
  const name = expected[index];
  frame = document.createElement('iframe');
  frame.src = pageFiles[name];
  frame.title = name;
  frame.style.width = '1200px';
  frame.style.height = '800px';
  document.body.appendChild(frame);
}
function finish() {
  if (finished) return;
  finished = true;
  for (const name of expected) {
    if (!results[name]) results[name] = { checks: [{ name: name + ' page completed', ok: false, detail: JSON.stringify({ missing: true, errors }) }] };
  }
  const all = expected.flatMap((name) => results[name].checks || []);
  const failed = all.some((item) => !item.ok);
  document.title = 'EMBED BROWSER ' + (failed ? 'FAIL' : 'PASS');
  const pre = document.createElement('pre');
  pre.id = 'embed-browser-results';
  pre.textContent = JSON.stringify({ expected, results, errors });
  document.body.appendChild(pre);
}
window.addEventListener('message', (event) => {
  const data = event.data;
  if (!data || data.source !== 'embed-browser-probe' || !expected.includes(data.name)) return;
  results[data.name] = { checks: Array.isArray(data.checks) ? data.checks : [] };
  if (data.name === expected[index]) {
    if (frame) frame.remove();
    index += 1;
    loadNext();
  }
});
setTimeout(finish, 30000);
loadNext();
JS;
        $wrapperJs = str_replace(
            ['__EXPECTED__', '__PAGE_FILES__'],
            [(string) json_encode($expected), (string) json_encode($pageFiles)],
            $wrapperJs
        );
        $wrapper = '<!doctype html><html><head><meta charset="utf-8"><title>Embed browser check</title></head><body><script>' . $wrapperJs
            . '</script></body></html>';
        file_put_contents($webRoot . '/embed-browser.html', $wrapper);

        $chrome = getenv('CHROME') ?: trim((string) shell_exec('command -v google-chrome 2>/dev/null || command -v chromium 2>/dev/null || command -v chromium-browser 2>/dev/null'));
        if ($chrome === '' || !is_executable($chrome)) {
            $check("the $label browser pages run", false, 'Chrome was not found. Set CHROME to the browser program.');
            return;
        }
        $profile = $tempRoot . '/chrome-profile-' . $mode;
        $removeDir($profile);
        if (!mkdir($profile, 0777, true) && !is_dir($profile)) {
            throw new RuntimeException('Could not make the temporary Chrome folder.');
        }
        $chromeLog = $tempRoot . '/chrome-' . $mode . '.log';
        $browser = proc_open(
            [
                $chrome, '--headless=new', '--no-sandbox', '--disable-gpu',
                '--user-data-dir=' . $profile, '--window-size=1280,900',
                '--virtual-time-budget=45000', '--dump-dom',
                $base . '/embed-browser.html',
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $chromeLog, 'a']],
            $chromePipes,
            $tempRoot
        );
        if (!is_resource($browser)) {
            $check("the $label browser pages run", false, 'Could not start Chrome.');
            return;
        }
        fclose($chromePipes[0]);
        $dom = (string) stream_get_contents($chromePipes[1]);
        fclose($chromePipes[1]);
        $exit = proc_close($browser);
        $removeDir($profile);
        $decoded = null;
        if (preg_match('/<pre id="embed-browser-results">(.*?)<\/pre>/s', $dom, $match)) {
            $decoded = json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), true);
        }
        $check(
            "the $label browser check runs",
            $exit === 0 && is_array($decoded) && is_array($decoded['results'] ?? null),
            'exit ' . $exit . ' ' . substr(trim(strip_tags($dom)), 0, 500)
        );
        if (!is_array($decoded['results'] ?? null)) {
            return;
        }
        foreach ($expected as $name) {
            $probe = $decoded['results'][$name] ?? null;
            if (!is_array($probe) || !is_array($probe['checks'] ?? null) || $probe['checks'] === []) {
                $check("the $label browser $name page returns checks", false, json_encode($probe));
                continue;
            }
            foreach ($probe['checks'] as $item) {
                $check(
                    "the $label browser " . (string) ($item['name'] ?? 'check'),
                    (bool) ($item['ok'] ?? false),
                    (string) ($item['detail'] ?? '')
                );
            }
        }
    };

    /* Open mode is read-only: reads work, writes need sign-in or a write token. */
    $base = $startServer('open');
    [$openAuthStatus, $openAuth, $openAuthHeaders] = $apiCall($base, 'open-guest', 'GET', '/farm/api.php?resource=auth');
    [$openReadStatus, , $openReadHeaders] = $apiCall($base, 'open-guest', 'GET', '/farm/api.php?resource=features&farm=1');
    $openWrite = $apiCall($base, 'open-guest', 'POST', '/farm/api.php?resource=features&farm=1', [
        'name' => 'Guest area',
        'category' => 'pasture',
        'points' => [[-41.1, 147.1], [-41.1, 147.2], [-41.2, 147.2]],
    ], ['X-Farm-Request' => '1']);
    $check(
        'the open-mode API accepts reads with viewer role and refuses guest writes',
        $openAuthStatus === 200
            && ($openAuth['mode'] ?? '') === 'open'
            && stripos((string) $openAuthHeaders, 'X-Farm-User-Role: viewer') !== false
            && $openReadStatus === 200
            && stripos((string) $openReadHeaders, 'X-Farm-User-Role: viewer') !== false
            && $openWrite[0] === 401
            && ($openWrite[1]['code'] ?? '') === 'auth_required',
        json_encode(['auth' => $openAuthStatus, 'read' => $openReadStatus, 'write' => $openWrite[0], 'write_body' => $openWrite[1], 'headers' => $openReadHeaders])
    );
    $stopServer();

    /* Login mode: the API refuses requests without a session, and writes need CSRF. */
    $base = $startServer('login');
    $verifySeed($loginJs, $base, 'login-mode');
    $verifyExamples($runModule($examplesLoginJs, $base), 'login-mode');
    $verifyBackup($runModule($backupLoginJs, $base), 'login-mode');
    $verifyTokens($runModule($tokenLoginJs, $base), $base, 'login-mode');
    $verifyLoginRules($base);
    $verifyBrowser($base, 'login');
    $stopServer();

    /* CMS mode: the CMS sets the session and the helper reads the CSRF token. */
    $base = $startServer('cms');
    $verifyCms($runModule($cmsJs, $base), $base);
    $stopServer();
} catch (Throwable $error) {
    $check('the embedding guide check runs to the end', false, $error->getMessage());
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc, 15);
        @proc_close($proc);
    }
    $pdo = null;
    if ($tempDb !== $farmDb && preg_match('/^pasture_embedding_check_[a-f0-9]+$/', $tempDb)) {
        try {
            $server = new PDO($serverDsn, $config['user'], $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $server->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
        } catch (Throwable) {
            /* the database may not exist */
        }
    }
    $removeDir($tempRoot);
}

foreach ($checks as $line) {
    echo $line . "\n";
}
$failed = count(array_filter($checks, static fn (string $line): bool => str_starts_with($line, 'FAIL ')));
echo 'EMBEDDING GUIDE CHECK ' . (count($checks) - $failed) . '/' . count($checks) . ' ' . ($failed ? 'FAIL' : 'PASS') . "\n";
exit($failed ? 1 : 0);
