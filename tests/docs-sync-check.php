<?php
declare(strict_types=1);

/*
 * Check that the area help text in README.md and core/docs.php use the same words.
 * Run: php tests/docs-sync-check.php
 *
 * It compares a list of shared sentences in both files. It reads no farm data.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

$root = dirname(__DIR__);
$readmeRaw = (string) file_get_contents($root . '/README.md');
$docsRaw = (string) file_get_contents($root . '/core/docs.php');

$normalise = static function (string $text, bool $html = false): string {
    if ($html) {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $text = (string) preg_replace('/[*`_]/', '', $text);
    $text = (string) preg_replace('/\s+/', ' ', $text);
    return strtolower(trim($text));
};
preg_match_all("/<<<'HTML'\n(.*?)\nHTML[,;]/s", $docsRaw, $docBlocks);
$docsHtml = implode("\n", $docBlocks[1] ?? []);
$readme = $normalise($readmeRaw);
$docs = $normalise($docsHtml, true);

$phrases = [
    'Selected areas show their point handles.',
    'A point shared with another area moves there too only when both areas are selected.',
    'Division lines follow the existing boundary.',
    'Shared corners show a small link mark on the map.',
    'When several areas are selected, use Edit one point to type exact coordinates for one point of one selected area.',
    'The Shared points and edges block lists shared boundaries and warns about an area that is not selected.',
    'Use Fit selection to frame every selected item, and Zoom to point to move the map close to one point.',
    'Use Link to neighbour corner to join a point to a nearby corner of another area again.',
    'To divide along a boundary edge, choose Follow a boundary edge.',
    'The eID report lists each selected animal with its health, withdrawals, movements and treatments.',
    'Use Record sale or transfer in the report to add a sale or transfer movement to each selected animal at once.',
    'Saved destinations show as choices in movement note fields.',
];

$failures = 0;
foreach ($phrases as $phrase) {
    $needle = $normalise($phrase);
    $inReadme = str_contains($readme, $needle);
    $inDocs = str_contains($docs, $needle);
    if ($inReadme && $inDocs) {
        echo "PASS {$phrase}\n";
        continue;
    }
    $failures++;
    $where = (!$inReadme ? 'README.md' : '') . (!$inReadme && !$inDocs ? ' and ' : '') . (!$inDocs ? 'core/docs.php' : '');
    echo "FAIL {$phrase} :: missing from {$where}\n";
}

if ($failures > 0) {
    echo "{$failures} shared sentence(s) are out of step.\n";
    exit(1);
}
echo "All area help sentences match in README.md and core/docs.php.\n";
