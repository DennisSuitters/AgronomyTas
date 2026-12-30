<?php
declare(strict_types=1);

/*
 * Sign a built dist/ folder for an app that sets an update public key.
 * Signing is optional. Updates work without a key, and only managers can update.
 *
 * Make a key pair once:
 *   php bin/sign-release.php --generate
 * Put the public key in config.local.php as update_public_key (or FARM_UPDATE_PUBLIC_KEY)
 * only when you want the updater to require a signed archive.
 * Keep the secret key out of the repository and set it as FARM_UPDATE_SIGNING_KEY.
 *
 * Sign a release folder:
 *   FARM_UPDATE_SIGNING_KEY=... php bin/sign-release.php path/to/dist
 *
 * The script writes SHA256SUMS and SHA256SUMS.sig into the folder. Zip the
 * folder as the release archive.
 */

if (!function_exists('sodium_crypto_sign_detached')) {
    fwrite(STDERR, "The PHP Sodium extension is needed to sign a release.\n");
    exit(1);
}

$args = array_slice($argv, 1);
if (in_array('--generate', $args, true)) {
    $pair = sodium_crypto_sign_keypair();
    $public = base64_encode(sodium_crypto_sign_publickey($pair));
    $secret = base64_encode(sodium_crypto_sign_secretkey($pair));
    echo "update_public_key: {$public}\n";
    echo "FARM_UPDATE_SIGNING_KEY: {$secret}\n";
    exit(0);
}

$dir = '';
foreach ($args as $arg) {
    if (!str_starts_with($arg, '--')) {
        $dir = $arg;
        break;
    }
}
if ($dir === '') {
    fwrite(STDERR, "Usage: php bin/sign-release.php path/to/dist\n       php bin/sign-release.php --generate\n");
    exit(1);
}
$dir = rtrim($dir, '/\\');
if (!is_dir($dir)) {
    fwrite(STDERR, "Folder not found: {$dir}\n");
    exit(1);
}

$secret = base64_decode(trim((string) getenv('FARM_UPDATE_SIGNING_KEY')), true);
if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    fwrite(STDERR, "Set FARM_UPDATE_SIGNING_KEY to a base64 secret key from --generate.\n");
    exit(1);
}

$files = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
);
foreach ($iterator as $item) {
    if (!$item->isFile()) {
        continue;
    }
    $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($dir) + 1));
    if ($relative === 'SHA256SUMS' || $relative === 'SHA256SUMS.sig') {
        continue;
    }
    if (str_contains($relative, "\n") || str_contains($relative, "\r")) {
        fwrite(STDERR, "A file name has a line break: {$relative}\n");
        exit(1);
    }
    $files[$relative] = (string) hash_file('sha256', $item->getPathname());
}
ksort($files, SORT_STRING);
$manifest = '';
foreach ($files as $relative => $hash) {
    $manifest .= $hash . '  ' . $relative . "\n";
}
$signature = sodium_crypto_sign_detached($manifest, $secret);
if (file_put_contents($dir . '/SHA256SUMS', $manifest) === false
    || file_put_contents($dir . '/SHA256SUMS.sig', base64_encode($signature) . "\n") === false) {
    fwrite(STDERR, "Could not write the signature files in {$dir}.\n");
    exit(1);
}
echo 'Signed ' . count($files) . " files in {$dir}.\n";
