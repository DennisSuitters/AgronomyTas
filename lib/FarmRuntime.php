<?php
declare(strict_types=1);

/*
 * Shared bootstrap for the standalone pages.
 * It checks the server, connects to the database and starts the app session.
 */
final class FarmRuntime
{
    /** Server requirements for the install and login pages. */
    public static function requirements(): array
    {
        $ext = static fn (string $name): bool => extension_loaded($name);
        $fn = static fn (string $name): bool => function_exists($name);
        return [
            [
                'key' => 'php',
                'label' => 'PHP 8.0 or newer',
                'ok' => PHP_VERSION_ID >= 80000,
                'required' => true,
                'detail' => 'PHP ' . PHP_VERSION,
            ],
            [
                'key' => 'pdo',
                'label' => 'PDO extension',
                'ok' => class_exists('PDO'),
                'required' => true,
                'detail' => class_exists('PDO') ? 'Ready' : 'Missing',
            ],
            [
                'key' => 'pdo_mysql',
                'label' => 'PDO MySQL driver (pdo_mysql)',
                'ok' => $ext('pdo_mysql'),
                'required' => true,
                'detail' => $ext('pdo_mysql') ? 'Ready' : 'Missing',
            ],
            [
                'key' => 'session',
                'label' => 'PHP sessions (session_start)',
                'ok' => $fn('session_start'),
                'required' => true,
                'detail' => $fn('session_start') ? 'Ready' : 'Missing',
            ],
            [
                'key' => 'json',
                'label' => 'JSON functions (json_encode, json_decode)',
                'ok' => $fn('json_encode') && $fn('json_decode'),
                'required' => true,
                'detail' => $fn('json_encode') && $fn('json_decode') ? 'Ready' : 'Missing',
            ],
            [
                'key' => 'mbstring',
                'label' => 'Multibyte strings (mb_strlen, mb_substr)',
                'ok' => $fn('mb_strlen') && $fn('mb_substr'),
                'required' => true,
                'detail' => $fn('mb_strlen') && $fn('mb_substr') ? 'Ready' : 'Missing',
            ],
            [
                'key' => 'openssl',
                'label' => 'OpenSSL extension',
                'ok' => $ext('openssl') && $fn('openssl_encrypt'),
                'required' => true,
                'detail' => $ext('openssl') && $fn('openssl_encrypt') ? 'Ready' : 'Missing',
            ],
            [
                'key' => 'password',
                'label' => 'Password hashing (password_hash, password_verify)',
                'ok' => $fn('password_hash') && $fn('password_verify'),
                'required' => true,
                'detail' => $fn('password_hash') && $fn('password_verify') ? 'Ready' : 'Missing',
            ],
            [
                'key' => 'random',
                'label' => 'Secure random bytes (random_bytes)',
                'ok' => $fn('random_bytes'),
                'required' => true,
                'detail' => $fn('random_bytes') ? 'Ready' : 'Missing',
            ],
            [
                'key' => 'mail',
                'label' => 'Email sending (mail) for password resets and sign-in codes',
                'ok' => $fn('mail'),
                'required' => false,
                'detail' => $fn('mail') ? 'Ready' : 'Missing: password resets and email codes cannot send mail',
            ],
        ];
    }

    public static function criticalOk(array $requirements): bool
    {
        foreach ($requirements as $requirement) {
            if (!empty($requirement['required']) && empty($requirement['ok'])) {
                return false;
            }
        }
        return true;
    }

    public static function failedRequired(array $requirements): array
    {
        return array_values(array_filter(
            $requirements,
            static fn (array $requirement): bool => !empty($requirement['required']) && empty($requirement['ok'])
        ));
    }

    public static function loadConfig(): array
    {
        $file = dirname(__DIR__) . '/core/config.php';
        $config = require $file;
        return is_array($config) ? $config : [];
    }

    public static function connect(array $config): PDO
    {
        $dsn = trim((string) ($config['dsn'] ?? ''));
        if ($dsn === '') {
            throw new RuntimeException('The database connection is not set.');
        }
        return new PDO(
            $dsn,
            (string) ($config['user'] ?? ''),
            (string) ($config['password'] ?? ''),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    }

    public static function hasLocalConfig(): bool
    {
        return is_file(dirname(__DIR__) . '/core/config.local.php');
    }

    /** True when the database is reachable and has at least one active SQL account. */
    public static function isInstalled(?array $config = null): bool
    {
        try {
            $config = $config ?? self::loadConfig();
            $pdo = self::connect($config);
            $prefix = (string) ($config['prefix'] ?? 'farm_');
            if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
                return false;
            }
            $count = (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}users` WHERE `active` = 1")->fetchColumn();
            return $count > 0;
        } catch (Throwable) {
            return false;
        }
    }

    public static function startSession(array $config): void
    {
        if (session_status() === PHP_SESSION_ACTIVE || headers_sent()) {
            return;
        }
        $auth = is_array($config['auth'] ?? null) ? $config['auth'] : [];
        $name = trim((string) ($auth['session_name'] ?? 'farm_editor_session'));
        session_name($name !== '' ? $name : 'farm_editor_session');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
                || strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https',
        ]);
        @session_start();
    }

    /**
     * Open the database, schema and session for a signed-in page.
     * Returns [FarmStore, FarmAccounts, FarmAccess, PDO].
     */
    public static function openApp(array $config): array
    {
        self::startSession($config);
        require_once __DIR__ . '/FarmStore.php';
        require_once __DIR__ . '/FarmAccounts.php';
        require_once __DIR__ . '/FarmAccess.php';
        $pdo = self::connect($config);
        $prefix = (string) ($config['prefix'] ?? 'farm_');
        $store = new FarmStore($pdo, $prefix, $config);
        $store->ensureSchema();
        $store->seedIfEmpty();
        $accounts = new FarmAccounts($pdo, $prefix, $config);
        $accounts->ensureDefaults();
        $access = new FarmAccess($config, $accounts);
        $access->start();
        return [$store, $accounts, $access, $pdo];
    }

    public static function requireInstalled(string $target = 'install'): void
    {
        if (!self::isInstalled()) {
            header('Location: ' . $target, true, 302);
            exit;
        }
    }

    public static function requireLogin(FarmAccess $access, string $target = 'login'): array
    {
        $user = $access->user();
        if ($user === null) {
            $query = $access->expiredReason() !== '' ? '?expired=1' : '';
            header('Location: ' . $target . $query, true, 302);
            exit;
        }
        return $user;
    }

    public static function saveLocalConfig(array $local): void
    {
        $dir = dirname(__DIR__) . '/core';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the core folder. Check that the app folder is writable.');
        }
        $file = $dir . '/config.local.php';
        $contents = "<?php\n"
            . "// Made by the installer. Keep this file out of version control.\n"
            . 'return ' . var_export($local, true) . ";\n";
        if (@file_put_contents($file, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Could not write core/config.local.php. Check that the core folder is writable.');
        }
        @chmod($file, 0640);
    }

    /** True when the site runs over HTTPS, directly or behind a proxy. */
    public static function isHttps(array $config = []): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https') {
            return true;
        }
        return stripos(trim((string) ($config['site_url'] ?? '')), 'https://') === 0;
    }

    /**
     * Add or remove the HTTP to HTTPS redirect block at the top of .htaccess.
     * The other rules in the file stay as they are.
     */
    public static function setHttpsRedirect(bool $enable): bool
    {
        $file = dirname(__DIR__) . '/.htaccess';
        if (!is_file($file) || !is_writable($file)) {
            return false;
        }
        $current = @file_get_contents($file);
        if ($current === false) {
            return false;
        }
        $clean = preg_replace(
            '/# BEGIN AgronomyTas HTTPS redirect.*?# END AgronomyTas HTTPS redirect\r?\n?/s',
            '',
            $current
        ) ?? $current;
        $clean = ltrim($clean, "\r\n");
        if ($enable) {
            $block = "# BEGIN AgronomyTas HTTPS redirect\n"
                . "# Added by install.php because the site uses HTTPS.\n"
                . "<IfModule mod_rewrite.c>\n"
                . "  RewriteEngine On\n"
                . "  RewriteCond %{HTTPS} !=on\n"
                . "  RewriteCond %{HTTP:X-Forwarded-Proto} !https\n"
                . "  RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L,QSA]\n"
                . "</IfModule>\n"
                . "# END AgronomyTas HTTPS redirect\n\n";
            $clean = $block . $clean;
        }
        return @file_put_contents($file, $clean, LOCK_EX) !== false;
    }

    public static function localConfigValues(array $config, string $dsn, string $user, string $password, string $prefix): array
    {
        $auth = is_array($config['auth'] ?? null) ? $config['auth'] : [];
        $shareSecret = trim((string) ($auth['share_secret'] ?? ''));
        $auth = array_replace([
            'mode' => 'login',
            'session_name' => 'farm_editor_session',
            'idle_timeout' => 1800,
            'absolute_timeout' => 43200,
            'max_failed' => 5,
            'lockout_seconds' => 300,
            'ip_max_failed' => 20,
            'ip_lockout_seconds' => 600,
            'two_factor_ttl' => 600,
            'two_factor_max_attempts' => 5,
        ], $auth, [
            'mode' => 'login',
            'share_secret' => $shareSecret !== '' ? $shareSecret : bin2hex(random_bytes(32)),
        ]);
        $local = [
            'dsn' => $dsn,
            'user' => $user,
            'password' => $password,
            'prefix' => $prefix,
            'auth' => $auth,
        ];
        $siteUrl = trim((string) ($config['site_url'] ?? ''));
        if ($siteUrl !== '') {
            $local['site_url'] = $siteUrl;
        }
        return $local;
    }

    public static function baseUrl(array $config): string
    {
        $configured = trim((string) ($config['site_url'] ?? ''));
        if ($configured !== '') {
            return rtrim($configured, '/') . '/';
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        $safe = static fn (string $value): string => (string) preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $value);
        $requested = strtolower($safe((string) ($_SERVER['HTTP_HOST'] ?? '')));
        $serverName = strtolower($safe((string) ($_SERVER['SERVER_NAME'] ?? '')));
        $serverPort = (int) ($_SERVER['SERVER_PORT'] ?? 0);
        $allowedHosts = is_array($config['allowed_hosts'] ?? null)
            ? array_values(array_filter(array_map(
                static fn ($host): string => strtolower(trim((string) $host)),
                $config['allowed_hosts']
            ), static fn (string $host): bool => $host !== ''))
            : [];
        $host = '';
        if ($allowedHosts !== []) {
            $allowed = static function (string $candidate) use ($allowedHosts): bool {
                if ($candidate === '') {
                    return false;
                }
                $name = (string) preg_replace('/:\d+$/', '', $candidate);
                return in_array($candidate, $allowedHosts, true) || in_array($name, $allowedHosts, true);
            };
            if ($allowed($requested)) {
                $host = $requested;
            } elseif ($allowed($serverName)) {
                $host = $serverName;
            } else {
                $host = $allowedHosts[0];
            }
        } elseif ($serverName !== '') {
            // The server name is set by Apache or the web server, not by the caller.
            $host = $serverName;
            if ($serverPort > 0 && !in_array($serverPort, [80, 443], true) && !str_contains($host, ':')) {
                $host .= ':' . $serverPort;
            }
        } else {
            $host = $requested;
        }
        if ($host === '') {
            $host = 'localhost';
        }
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        $dir = rtrim(dirname($script), '/.');
        if ($dir === '/') {
            $dir = '';
        }
        return ($https ? 'https' : 'http') . '://' . $host . $dir . '/';
    }

    public static function clientIp(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    private static ?string $appVersion = null;

    /** App version from VERSION, without a leading v. Falls back to dist/VERSION. */
    public static function appVersion(): string
    {
        if (self::$appVersion !== null) {
            return self::$appVersion;
        }
        $root = dirname(__DIR__);
        $file = is_file($root . '/VERSION') ? $root . '/VERSION'
            : (is_file($root . '/dist/VERSION') ? $root . '/dist/VERSION' : '');
        return self::$appVersion = $file !== '' ? ltrim(trim((string) @file_get_contents($file)), 'vV') : '';
    }

    /** Shared data-logo and data-version attributes for an editor mount. */
    public static function editorMountAttributes(string $base = ''): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $attrs = ' data-logo="' . $escape($base . 'assets/logo.svg') . '"';
        $version = self::appVersion();
        if ($version !== '') {
            $attrs .= ' data-version="' . $escape($version) . '"';
        }
        return $attrs;
    }

    public static function flash(string $type, string $message, string $section = ''): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $_SESSION['farm_page_flash'][] = ['type' => $type, 'message' => $message, 'section' => $section];
    }

    /** Take all flashes, or only flashes for one page section. */
    public static function takeFlashes(?string $section = null): array
    {
        $flashes = $_SESSION['farm_page_flash'] ?? [];
        if (!is_array($flashes)) {
            unset($_SESSION['farm_page_flash']);
            return [];
        }
        if ($section === null) {
            unset($_SESSION['farm_page_flash']);
            return $flashes;
        }
        $taken = [];
        $left = [];
        foreach ($flashes as $flash) {
            if (is_array($flash) && (string) ($flash['section'] ?? '') === $section) {
                $taken[] = $flash;
            } else {
                $left[] = $flash;
            }
        }
        if ($left === []) {
            unset($_SESSION['farm_page_flash']);
        } else {
            $_SESSION['farm_page_flash'] = $left;
        }
        return $taken;
    }
}
