<?php
declare(strict_types=1);

/*
 * Checks GitHub for releases and applies an uploaded release archive.
 * The archive must hold the built app in a dist/ folder. Only that folder is
 * copied to the app root. Local config, uploads, backups and updates stay.
 */
final class FarmUpdater
{
    public const REPOSITORY = 'DennisSuitters/AgronomyTas';
    private const MAX_ARCHIVE_FILES = 2000;
    private const MAX_UNPACKED_BYTES = 250 * 1024 * 1024;

    private string $root;
    private string $repository;
    private ?string $publicKey;
    private string $apiBase;
    private int $maxDownloadBytes;

    public function __construct(
        ?string $root = null,
        string $repository = self::REPOSITORY,
        ?string $publicKey = null,
        ?string $apiBase = null,
        int $maxDownloadBytes = 0
    ) {
        $this->root = rtrim($root !== null ? $root : dirname(__DIR__), '/\\');
        $repository = trim($repository);
        $this->repository = preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repository) === 1
            ? $repository : self::REPOSITORY;
        $key = trim((string) ($publicKey !== null && trim($publicKey) !== ''
            ? $publicKey : (getenv('FARM_UPDATE_PUBLIC_KEY') ?: '')));
        $decoded = $key !== '' ? base64_decode($key, true) : false;
        $this->publicKey = $decoded !== false && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            ? $decoded : null;
        $apiBase = trim((string) ($apiBase ?? ''));
        $parsed = $apiBase !== '' ? parse_url($apiBase) : false;
        $this->apiBase = is_array($parsed) && !empty($parsed['scheme']) && !empty($parsed['host'])
            ? rtrim($apiBase, '/') : 'https://api.github.com';
        $this->maxDownloadBytes = $maxDownloadBytes > 0 ? $maxDownloadBytes : self::MAX_UNPACKED_BYTES;
    }

    public function currentVersion(): string
    {
        foreach (['/VERSION', '/dist/VERSION'] as $relative) {
            $file = $this->root . $relative;
            if (is_file($file)) {
                $version = ltrim(trim((string) @file_get_contents($file)), 'vV');
                if ($version !== '') {
                    return $version;
                }
            }
        }
        return '';
    }

    public function releasesUrl(): string
    {
        return 'https://github.com/' . $this->repository . '/releases';
    }

    /** Check the latest GitHub release for this repository. */
    public function check(): array
    {
        return $this->releaseStatus($this->fetchLatestRelease());
    }

    /** Compare one GitHub release payload with the installed version. */
    public function releaseStatus(array $release): array
    {
        $tag = ltrim(trim((string) ($release['tag_name'] ?? $release['name'] ?? '')), 'vV');
        if ($tag === '') {
            throw new RuntimeException('GitHub did not return a release version.');
        }
        $current = $this->currentVersion();
        $url = trim((string) ($release['html_url'] ?? ''));
        if ($url === '' || preg_match('#^https://github\.com/#i', $url) !== 1) {
            $url = $this->releasesUrl();
        }
        return [
            'current' => $current,
            'latest' => $tag,
            'update_available' => $current === '' || version_compare($tag, $current, '>'),
            'url' => $url,
        ];
    }

    /** Save an uploaded release ZIP in updates/, apply dist/ and remove the ZIP. */
    public function installUpload(array $file): array
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            $message = match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The archive is larger than the server upload limit.',
                UPLOAD_ERR_NO_FILE => 'Choose a release archive file.',
                UPLOAD_ERR_PARTIAL => 'The upload did not finish. Try again.',
                default => 'The archive could not be uploaded.',
            };
            throw new RuntimeException($message);
        }
        $name = (string) ($file['name'] ?? '');
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
            throw new RuntimeException('Upload the release ZIP file from GitHub.');
        }
        $temporary = (string) ($file['tmp_name'] ?? '');
        if ($temporary === '' || !is_uploaded_file($temporary)) {
            throw new RuntimeException('The archive could not be uploaded.');
        }
        $target = $this->updatesDir() . '/package-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.zip';
        if (!move_uploaded_file($temporary, $target)) {
            throw new RuntimeException('Could not save the uploaded archive in the updates folder.');
        }
        return $this->installArchive($target);
    }

    /** Download the latest GitHub release ZIP and apply it in one step. */
    public function installLatest(): array
    {
        $release = $this->fetchLatestRelease();
        $status = $this->releaseStatus($release);
        if (empty($status['update_available'])) {
            throw new RuntimeException('This copy is up to date: v' . $status['current'] . '.');
        }
        $url = $this->releaseArchiveUrl($release);
        $path = $this->downloadArchive($url);
        try {
            return $this->installArchive($path, $status['latest']);
        } catch (Throwable $error) {
            @unlink($path);
            throw $error;
        }
    }

    /** Pick the release ZIP asset from a GitHub release payload. */
    private function releaseArchiveUrl(array $release): string
    {
        $assets = is_array($release['assets'] ?? null) ? $release['assets'] : [];
        $zips = [];
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = trim((string) ($asset['name'] ?? ''));
            $url = trim((string) ($asset['browser_download_url'] ?? ''));
            if ($name === '' && $url !== '') {
                $name = basename((string) parse_url($url, PHP_URL_PATH));
            }
            if ($url === '' || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
                continue;
            }
            $zips[] = ['name' => $name, 'url' => $url];
        }
        if ($zips === []) {
            throw new RuntimeException('The GitHub release has no ZIP archive to install.');
        }
        foreach ($zips as $zip) {
            if (preg_match('/^AgronomyTas-.*\.zip$/i', $zip['name']) === 1) {
                return $zip['url'];
            }
        }
        return $zips[0]['url'];
    }

    /** Download a release ZIP from GitHub into updates/. */
    private function downloadArchive(string $url): string
    {
        if (!$this->isAllowedDownloadUrl($url)) {
            throw new RuntimeException('The release download link is not a GitHub address.');
        }
        $target = $this->updatesDir() . '/download-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.zip';
        $max = $this->maxDownloadBytes;
        $size = 0;
        $ok = false;
        $tooBig = false;
        if (function_exists('curl_init')) {
            $file = @fopen($target, 'wb');
            if ($file === false) {
                throw new RuntimeException('Could not save the downloaded archive in the updates folder.');
            }
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 180,
                CURLOPT_HTTPHEADER => ['User-Agent: AgronomyTas-Updater'],
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($file, &$size, &$tooBig, $max): int {
                    $size += strlen($chunk);
                    if ($size > $max) {
                        $tooBig = true;
                        return 0;
                    }
                    $written = fwrite($file, $chunk);
                    return $written === false ? 0 : $written;
                },
            ]);
            $result = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);
            fclose($file);
            $ok = $result !== false && $status >= 200 && $status < 300 && $size > 0;
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => "User-Agent: AgronomyTas-Updater\r\n",
                    'timeout' => 180,
                    'ignore_errors' => true,
                ],
            ]);
            $result = @file_get_contents($url, false, $context, 0, $max + 1);
            $status = 0;
            $responseHeaders = is_array($http_response_header ?? null) ? $http_response_header : [];
            if (isset($responseHeaders[0]) && preg_match('/\s(\d{3})\s/', (string) $responseHeaders[0], $match)) {
                $status = (int) $match[1];
            }
            if (is_string($result) && strlen($result) > $max) {
                $tooBig = true;
            } elseif (is_string($result) && $status >= 200 && $status < 300 && $result !== ''
                && file_put_contents($target, $result) !== false) {
                $size = strlen($result);
                $ok = true;
            }
        }
        if (!$ok) {
            @unlink($target);
            if ($tooBig) {
                throw new RuntimeException('The release archive is too large to download.');
            }
            $code = $status > 0 ? ' (HTTP ' . $status . ')' : '';
            throw new RuntimeException('Could not download the release archive from GitHub' . $code . '. Try again later.');
        }
        return $target;
    }

    /** Only GitHub hosts, or the configured API host, may serve a release ZIP. */
    private function isAllowedDownloadUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        if ($scheme === 'https' && in_array($host, ['github.com', 'api.github.com', 'objects.githubusercontent.com'], true)) {
            return true;
        }
        $base = parse_url($this->apiBase);
        return is_array($base)
            && $scheme === strtolower((string) ($base['scheme'] ?? ''))
            && $host === strtolower((string) ($base['host'] ?? ''))
            && (int) ($parts['port'] ?? 0) === (int) ($base['port'] ?? 0);
    }

    /** Apply a release ZIP in updates/ and remove it when done. */
    public function installArchive(string $archivePath, ?string $expectedVersion = null): array
    {
        if (!is_file($archivePath)) {
            throw new RuntimeException('The release archive was not found.');
        }
        if (strtolower(pathinfo($archivePath, PATHINFO_EXTENSION)) !== 'zip') {
            throw new RuntimeException('Upload the release ZIP file from GitHub.');
        }
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('The PHP Zip extension is needed to open the update archive.');
        }
        $updatesDir = $this->updatesDir();
        $realArchive = realpath($archivePath);
        if ($realArchive === false || dirname($realArchive) !== realpath($updatesDir)) {
            throw new RuntimeException('The release archive must be in the updates folder.');
        }
        $archivePath = $realArchive;
        $zip = new ZipArchive();
        $opened = false;
        $extractDir = $updatesDir . '/extract-' . bin2hex(random_bytes(8));
        try {
            if ($zip->open($archivePath) !== true) {
                throw new RuntimeException('The file is not a valid ZIP archive.');
            }
            $opened = true;
            $this->validateArchive($zip);
            if (!mkdir($extractDir, 0775, true) && !is_dir($extractDir)) {
                throw new RuntimeException('Could not create a temporary folder in updates/.');
            }
            if (!$zip->extractTo($extractDir)) {
                throw new RuntimeException('The update archive could not be unpacked.');
            }
            $zip->close();
            $opened = false;
            $dist = $this->findDistDir($extractDir);
            if ($dist === null) {
                throw new RuntimeException('The archive does not contain a dist folder with the app files.');
            }
            $this->verifySignature($dist);
            $from = $this->currentVersion();
            $to = $this->versionFromDir($dist);
            if ($expectedVersion !== null && trim($expectedVersion) !== '' && $to !== trim($expectedVersion)) {
                throw new RuntimeException('The release archive version (v' . $to . ') does not match the GitHub release (v' . trim($expectedVersion) . ').');
            }
            $oldFiles = $this->readInstalledManifest();
            $newFiles = $this->distFileList($dist);
            $this->copyDist($dist, $this->root);
            $this->removeStaleFiles(array_values(array_diff($oldFiles, $newFiles)));
            $this->writeInstalledManifest($newFiles);
            return ['from' => $from, 'to' => $to];
        } finally {
            if ($opened) {
                @$zip->close();
            }
            $this->removeDir($extractDir);
            @unlink($archivePath);
        }
    }

    private function fetchLatestRelease(): array
    {
        $url = $this->apiBase . '/repos/' . $this->repository . '/releases/latest';
        $headers = [
            'Accept: application/vnd.github+json',
            'User-Agent: AgronomyTas-Updater',
            'X-GitHub-Api-Version: 2022-11-28',
        ];
        $status = 0;
        $body = '';
        if (function_exists('curl_init')) {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            $result = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);
            if (!is_string($result)) {
                throw new RuntimeException('Could not reach GitHub. Check the network connection and try again.');
            }
            $body = $result;
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => implode("\r\n", $headers),
                    'timeout' => 8,
                    'ignore_errors' => true,
                ],
            ]);
            $result = @file_get_contents($url, false, $context);
            if (!is_string($result)) {
                throw new RuntimeException('Could not reach GitHub. Check the network connection and try again.');
            }
            $body = $result;
            $responseHeaders = is_array($http_response_header ?? null) ? $http_response_header : [];
            if (isset($responseHeaders[0]) && preg_match('/\s(\d{3})\s/', (string) $responseHeaders[0], $match)) {
                $status = (int) $match[1];
            }
        }
        if ($status === 404) {
            throw new RuntimeException('No GitHub release was found for ' . $this->repository . '.');
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('GitHub update check failed (HTTP ' . $status . '). Try again later.');
        }
        $data = json_decode($body, true);
        if (!is_array($data) || trim((string) ($data['tag_name'] ?? '')) === '') {
            throw new RuntimeException('GitHub did not return a release.');
        }
        return $data;
    }

    private function updatesDir(): string
    {
        $dir = $this->root . '/updates';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the updates folder. Check the folder permissions.');
        }
        $guard = $dir . '/.htaccess';
        if (!is_file($guard)) {
            @file_put_contents($guard, "Require all denied\n");
        }
        return $dir;
    }

    private function validateArchive(ZipArchive $zip): void
    {
        if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ARCHIVE_FILES) {
            throw new RuntimeException('The update archive has too many files or is empty.');
        }
        $total = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            $name = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
            if ($name === '' || str_contains($name, "\0") || str_starts_with($name, '/')
                || preg_match('#^[A-Za-z]:/#', $name) === 1
                || preg_match('#(^|/)\.\.(/|$)#', $name) === 1) {
                throw new RuntimeException('The update archive has an unsafe file path.');
            }
            $total += max(0, (int) ($stat['size'] ?? 0));
            if ($total > self::MAX_UNPACKED_BYTES) {
                throw new RuntimeException('The update archive is too large to unpack.');
            }
            $opsys = 0;
            $attributes = 0;
            if ($zip->getExternalAttributesIndex($index, $opsys, $attributes)
                && $opsys === ZipArchive::OPSYS_UNIX
                && (($attributes >> 16) & 0170000) === 0120000) {
                throw new RuntimeException('The update archive contains a symbolic link.');
            }
        }
    }

    /**
     * When an update public key is set, check the signed file list of a release.
     * Every file in dist/ must be in SHA256SUMS, its hash must match, and
     * SHA256SUMS.sig must be a valid Ed25519 signature over SHA256SUMS made with
     * the configured public key. Without a key, the archive is applied as is.
     */
    private function verifySignature(string $distDir): void
    {
        if ($this->publicKey === null) {
            return;
        }
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new RuntimeException('The PHP Sodium extension is needed to check the update signature.');
        }
        $sumsFile = $distDir . '/SHA256SUMS';
        $sigFile = $distDir . '/SHA256SUMS.sig';
        if (!is_file($sumsFile) || !is_file($sigFile)) {
            throw new RuntimeException('The update archive is not signed. Add SHA256SUMS and SHA256SUMS.sig to dist/.');
        }
        $manifest = (string) file_get_contents($sumsFile);
        $signature = base64_decode(trim((string) file_get_contents($sigFile)), true);
        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, $manifest, $this->publicKey)) {
            throw new RuntimeException('The update signature is not valid.');
        }
        $listed = [];
        foreach (preg_split('/\r?\n/', trim($manifest)) ?: [] as $line) {
            $line = rtrim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('/^([a-f0-9]{64})  \*?(.+)$/', $line, $match)) {
                throw new RuntimeException('The update file list is not valid.');
            }
            $path = str_replace('\\', '/', trim($match[2]));
            if ($path === '' || str_starts_with($path, '/') || preg_match('#(^|/)\.\.(/|$)#', $path)) {
                throw new RuntimeException('The update file list has an unsafe file path.');
            }
            $listed[$path] = $match[1];
        }
        $actual = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($distDir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $item) {
            if (!$item->isFile()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($distDir) + 1));
            if ($relative === 'SHA256SUMS' || $relative === 'SHA256SUMS.sig') {
                continue;
            }
            $actual[$relative] = (string) hash_file('sha256', $item->getPathname());
        }
        foreach ($actual as $relative => $hash) {
            if (!isset($listed[$relative])) {
                throw new RuntimeException('The update archive has a file that is not in the signed file list: ' . $relative);
            }
            if (!hash_equals($listed[$relative], $hash)) {
                throw new RuntimeException('The update archive file does not match its signature: ' . $relative);
            }
            unset($listed[$relative]);
        }
        if ($listed !== []) {
            throw new RuntimeException('The signed file list names a file that is not in the archive.');
        }
    }

    private function findDistDir(string $extractDir): ?string
    {
        $candidates = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($extractDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            if (!$item->isDir() || $item->getFilename() !== 'dist') {
                continue;
            }
            $path = $item->getPathname();
            if (!is_file($path . '/index.php') || !is_file($path . '/core/api.php')
                || !is_file($path . '/core/config.php') || !is_file($path . '/core/router.php')
                || !is_file($path . '/farm-editor.js') || !is_file($path . '/farm-editor.css')
                || !is_file($path . '/lib/FarmStore.php') || !is_file($path . '/VERSION')) {
                continue;
            }
            $relative = trim(str_replace('\\', '/', substr($path, strlen($extractDir))), '/');
            $candidates[] = [substr_count($relative, '/'), $path];
        }
        if ($candidates === []) {
            return null;
        }
        usort($candidates, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        return $candidates[0][1];
    }

    private function versionFromDir(string $distDir): string
    {
        $version = ltrim(trim((string) @file_get_contents($distDir . '/VERSION')), 'vV');
        if ($version === '' || preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{0,39}$/', $version) !== 1) {
            throw new RuntimeException('The archive has no valid VERSION file in dist/.');
        }
        return $version;
    }

    private function copyDist(string $source, string $destination): void
    {
        $items = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($source) + 1));
            if ($this->isSkippedRelative($relative)) {
                continue;
            }
            $items[] = [$relative, $item->isDir(), $item->getPathname()];
        }
        usort($items, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        $backupDir = $this->updatesDir() . '/backup-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $backedUp = [];
        $createdFiles = [];
        $createdDirs = [];
        $keepBackup = false;
        try {
            if (!mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
                throw new RuntimeException('Could not create a backup folder in updates/.');
            }
            foreach ($items as [$relative, $isDir, $pathname]) {
                $target = $destination . '/' . $relative;
                if ($isDir) {
                    $this->ensureDir($target, $createdDirs);
                    continue;
                }
                $this->ensureDir(dirname($target), $createdDirs);
                if (is_file($target)) {
                    if (!isset($backedUp[$relative])) {
                        $backup = $backupDir . '/files/' . $relative;
                        $backupParents = [];
                        $this->ensureDir(dirname($backup), $backupParents);
                        $mode = fileperms($target) & 0777;
                        if (!copy($target, $backup)) {
                            throw new RuntimeException('Could not back up the current file: ' . $relative);
                        }
                        $backedUp[$relative] = [$backup, $mode];
                    }
                } elseif (!is_dir($target)) {
                    $createdFiles[$relative] = $target;
                }
                if (!copy($pathname, $target)) {
                    throw new RuntimeException('Could not write the updated file: ' . $relative);
                }
                @chmod($target, is_executable($pathname) ? 0755 : 0644);
            }
            $keepBackup = $backedUp !== [];
        } catch (Throwable $error) {
            $this->rollbackCopy($destination, $backupDir, $backedUp, $createdFiles, $createdDirs);
            throw $error;
        } finally {
            if ($keepBackup) {
                $this->pruneBackups();
            } else {
                $this->removeDir($backupDir);
            }
        }
    }

    /** Paths in dist/ that must not replace app files or be tracked in the manifest. */
    private function isSkippedRelative(string $relative): bool
    {
        return $relative === '' || $relative === 'core/config.local.php'
            || $relative === 'SHA256SUMS' || $relative === 'SHA256SUMS.sig'
            || str_starts_with($relative, '.git/')
            || $relative === 'updates' || str_starts_with($relative, 'updates/');
    }

    /** Relative file paths in a release dist/ folder that the updater copies. */
    private function distFileList(string $distDir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($distDir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $item) {
            if (!$item->isFile()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($distDir) + 1));
            if ($this->isSkippedRelative($relative)) {
                continue;
            }
            $files[] = $relative;
        }
        sort($files, SORT_STRING);
        return $files;
    }

    /** Files written by the last update, so the next update can remove old ones. */
    private function readInstalledManifest(): array
    {
        $file = $this->updatesDir() . '/installed-files.json';
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data)) {
            return [];
        }
        $files = [];
        foreach ($data as $relative) {
            if (!is_string($relative) || $relative === '' || str_starts_with($relative, '/')
                || str_contains($relative, "\0") || preg_match('#(^|/)\.\.(/|$)#', $relative) === 1
                || $this->isSkippedRelative($relative)) {
                continue;
            }
            $files[] = $relative;
        }
        return $files;
    }

    private function writeInstalledManifest(array $files): void
    {
        $file = $this->updatesDir() . '/installed-files.json';
        @file_put_contents($file, json_encode(array_values($files), JSON_UNESCAPED_SLASHES));
    }

    /** Remove files from the last update that the new release no longer ships. */
    private function removeStaleFiles(array $oldFiles): void
    {
        foreach ($oldFiles as $relative) {
            if (!is_string($relative) || $relative === '' || str_starts_with($relative, '/')
                || str_contains($relative, "\0") || preg_match('#(^|/)\.\.(/|$)#', $relative) === 1
                || $this->isSkippedRelative($relative)) {
                continue;
            }
            $target = $this->root . '/' . $relative;
            if (!is_file($target)) {
                continue;
            }
            @unlink($target);
            $dir = dirname($target);
            while ($dir !== $this->root && str_starts_with($dir, $this->root . '/')) {
                if (!@rmdir($dir)) {
                    break;
                }
                $dir = dirname($dir);
            }
        }
    }

    /** Keep the three newest file backups in updates/. */
    private function pruneBackups(): void
    {
        $dirs = [];
        foreach (scandir($this->updatesDir()) ?: [] as $name) {
            if (preg_match('/^backup-\d{8}-\d{6}-[a-f0-9]+$/', $name) === 1
                && is_dir($this->updatesDir() . '/' . $name)) {
                $dirs[] = $name;
            }
        }
        sort($dirs, SORT_STRING);
        while (count($dirs) > 3) {
            $old = array_shift($dirs);
            if (is_string($old)) {
                $this->removeDir($this->updatesDir() . '/' . $old);
            }
        }
    }

    /** Create a folder and remember each new folder, so a rollback can remove it. */
    private function ensureDir(string $dir, array &$createdDirs): void
    {
        $missing = [];
        while (!is_dir($dir)) {
            $missing[] = $dir;
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
        foreach (array_reverse($missing) as $path) {
            if (is_dir($path)) {
                continue;
            }
            if (!mkdir($path, 0775) && !is_dir($path)) {
                throw new RuntimeException('Could not create the updated folder: ' . $path);
            }
            $createdDirs[] = $path;
        }
    }

    /** Put the old files back and remove the new files after a failed copy. */
    private function rollbackCopy(
        string $destination,
        string $backupDir,
        array $backedUp,
        array $createdFiles,
        array $createdDirs
    ): void {
        foreach ($backedUp as [$backup, $mode]) {
            if (!is_file($backup)) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($backup, strlen($backupDir . '/files/')));
            $target = $destination . '/' . $relative;
            @mkdir(dirname($target), 0775, true);
            if (@copy($backup, $target)) {
                @chmod($target, $mode);
            }
        }
        foreach ($createdFiles as $target) {
            if (is_file($target)) {
                @unlink($target);
            }
        }
        usort($createdDirs, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($createdDirs as $dir) {
            if (is_dir($dir)) {
                @rmdir($dir);
            }
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
