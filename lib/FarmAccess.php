<?php
declare(strict_types=1);

require_once __DIR__ . '/password_compat.php';
require_once __DIR__ . '/FarmAccounts.php';
require_once __DIR__ . '/FarmMail.php';

/*
 * Server-side access rules.
 *
 * Modes:
 *   open  - no login, local use and the existing checks
 *   login - PHP session login with SQL accounts (config users still work as a fallback)
 *   cms   - the CMS starts the session and sets $_SESSION['farm_user']
 *
 * A user has a username, a display name, a role and a list of farm ids or '*'.
 */
final class FarmAccess
{
    private const ROLES = ['demo', 'viewer', 'worker', 'editor', 'manager'];

    private string $mode;
    private array $users;
    private string $sessionName;
    private int $idleTimeout;
    private int $absoluteTimeout;
    private int $maxFailed;
    private int $lockoutSeconds;
    private int $ipMaxFailed;
    private int $ipLockoutSeconds;
    private string $shareSecret;
    private string $expiredReason = '';
    private array $config;
    private ?FarmAccounts $accounts;
    private int $twoFactorTtl;
    private int $twoFactorAttempts;

    public function __construct(array $config, ?FarmAccounts $accounts = null)
    {
        $this->config = $config;
        $this->accounts = $accounts;
        $auth = isset($config['auth']) && is_array($config['auth']) ? $config['auth'] : $config;
        $mode = strtolower(trim((string) ($auth['mode'] ?? 'login')));
        $this->mode = in_array($mode, ['open', 'login', 'cms'], true) ? $mode : 'login';
        $this->users = is_array($auth['users'] ?? null) ? $auth['users'] : [];
        $name = trim((string) ($auth['session_name'] ?? 'farm_editor_session'));
        $this->sessionName = $name !== '' ? $name : 'farm_editor_session';
        $this->idleTimeout = max(0, (int) ($auth['idle_timeout'] ?? 1800));
        $this->absoluteTimeout = max(0, (int) ($auth['absolute_timeout'] ?? 43200));
        $this->maxFailed = max(0, (int) ($auth['max_failed'] ?? 5));
        $this->lockoutSeconds = max(0, (int) ($auth['lockout_seconds'] ?? 300));
        $this->ipMaxFailed = max(0, (int) ($auth['ip_max_failed'] ?? 20));
        $this->ipLockoutSeconds = max(0, (int) ($auth['ip_lockout_seconds'] ?? 600));
        $this->shareSecret = trim((string) ($auth['share_secret'] ?? ''));
        $this->twoFactorTtl = max(60, min(3600, (int) ($auth['two_factor_ttl'] ?? 600)));
        $this->twoFactorAttempts = max(1, min(20, (int) ($auth['two_factor_max_attempts'] ?? 5)));
    }

    public function accounts(): ?FarmAccounts
    {
        return $this->accounts;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function sessionName(): string
    {
        return $this->sessionName;
    }

    public function idleTimeout(): int
    {
        return $this->idleTimeout;
    }

    public function absoluteTimeout(): int
    {
        return $this->absoluteTimeout;
    }

    public function maxFailed(): int
    {
        return $this->maxFailed;
    }

    public function lockoutSeconds(): int
    {
        return $this->lockoutSeconds;
    }

    public function ipMaxFailed(): int
    {
        return $this->ipMaxFailed;
    }

    public function ipLockoutSeconds(): int
    {
        return $this->ipLockoutSeconds;
    }

    public function csrfToken(): string
    {
        if ($this->mode === 'open' || session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        $token = $_SESSION['farm_csrf'] ?? '';
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $_SESSION['farm_csrf'] = $token;
        }
        return $token;
    }

    public function csrfMatches(string $token): bool
    {
        if ($this->mode === 'open') {
            return true;
        }
        $expected = $this->csrfToken();
        return $expected !== '' && hash_equals($expected, $token);
    }

    public function shareSecret(): string
    {
        return $this->shareSecret;
    }

    public function expiredReason(): string
    {
        return $this->expiredReason;
    }

    /** A stable hash of the current PHP session id, or '' without a session. */
    public function sessionKey(): string
    {
        if ($this->mode === 'open' || session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        $id = session_id();
        return $id === '' ? '' : hash('sha256', $id);
    }

    public function start(): void
    {
        if ($this->mode === 'open' || session_status() !== PHP_SESSION_NONE) {
            return;
        }
        if (headers_sent()) {
            return;
        }
        session_name($this->sessionName);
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

    /** The signed-in user, or null when no one is signed in or the session ended. */
    public function user(): ?array
    {
        $this->expiredReason = '';
        if ($this->mode === 'open') {
            return null;
        }
        $raw = $_SESSION['farm_user'] ?? null;
        if (!is_array($raw)) {
            return null;
        }
        $username = trim((string) ($raw['username'] ?? ''));
        if ($username === '') {
            return null;
        }
        $now = time();
        $authAt = isset($raw['auth_at']) && is_numeric($raw['auth_at']) ? (int) $raw['auth_at'] : 0;
        $seenAt = isset($raw['seen_at']) && is_numeric($raw['seen_at']) ? (int) $raw['seen_at'] : 0;
        $expired = '';
        if ($authAt > 0 && $this->absoluteTimeout > 0 && $now - $authAt > $this->absoluteTimeout) {
            $expired = 'Session reached its maximum age. Sign in again.';
        } elseif ($seenAt > 0 && $this->idleTimeout > 0 && $now - $seenAt > $this->idleTimeout) {
            $expired = 'Session was idle too long. Sign in again.';
        }
        if ($expired !== '') {
            $this->expiredReason = $expired;
            unset($_SESSION['farm_user']);
            return null;
        }
        if ($this->accounts !== null) {
            $account = $this->accounts->userByUsername($username);
            if ($account !== null) {
                if (!$account['active']) {
                    $this->expiredReason = 'Your account is disabled. Sign in again.';
                    unset($_SESSION['farm_user']);
                    return null;
                }
                $raw['name'] = $account['name'] !== '' ? $account['name'] : $account['username'];
                $raw['role'] = $account['role'];
                $raw['farms'] = $account['farms'];
                $raw['can_manage_plants'] = !empty($account['can_manage_plants']);
                $raw['theme'] = $account['theme'];
            } elseif ($this->mode === 'login' && !isset($this->users[$username])) {
                // The account was deleted. End the session at once.
                $this->expiredReason = 'Your account no longer exists. Sign in again.';
                unset($_SESSION['farm_user']);
                return null;
            }
        }
        if ($authAt === 0) {
            $raw['auth_at'] = $now;
        }
        $raw['seen_at'] = $now;
        $_SESSION['farm_user'] = $raw;
        $name = trim((string) ($raw['name'] ?? ''));
        $role = strtolower(trim((string) ($raw['role'] ?? 'viewer')));
        return [
            'username' => $username,
            'name' => $name !== '' ? $name : $username,
            'role' => in_array($role, self::ROLES, true) ? $role : 'viewer',
            'farms' => self::normalizeFarms($raw['farms'] ?? []),
            'can_manage_plants' => !empty($raw['can_manage_plants']),
            'theme' => FarmAccounts::normalizeTheme($raw['theme'] ?? 'light'),
        ];
    }

    /** Save a theme choice for the signed-in user. */
    public function setUserTheme(string $username, string $theme): string
    {
        $theme = FarmAccounts::normalizeTheme($theme);
        if ($this->accounts !== null) {
            $account = $this->accounts->userByUsername($username);
            if ($account !== null) {
                $this->accounts->setTheme((int) $account['id'], $theme);
            }
        }
        if (isset($_SESSION['farm_user']) && is_array($_SESSION['farm_user'])) {
            $_SESSION['farm_user']['theme'] = $theme;
        }
        return $theme;
    }

    /** Check a username and password. Does not start a session yet. */
    public function authenticate(string $username, string $password): ?array
    {
        $this->expiredReason = '';
        if ($this->mode !== 'login') {
            return null;
        }
        $username = trim($username);
        if ($username === '' || $password === '') {
            return null;
        }
        if ($this->accounts !== null) {
            $account = $this->accounts->userByUsername($username);
            if ($account !== null) {
                if (!$account['active'] || !farm_password_verify($password, $account['password_hash'])) {
                    return null;
                }
                return $this->recordFromAccount($account);
            }
        }
        $entry = $this->users[$username] ?? null;
        if (!is_array($entry) || !isset($entry['password_hash']) || !is_string($entry['password_hash'])) {
            return null;
        }
        if (!farm_password_verify($password, $entry['password_hash'])) {
            return null;
        }
        $name = trim((string) ($entry['name'] ?? ''));
        $role = strtolower(trim((string) ($entry['role'] ?? 'viewer')));
        return [
            'id' => 0,
            'username' => $username,
            'name' => $name !== '' ? $name : $username,
            'role' => in_array($role, self::ROLES, true) ? $role : 'viewer',
            'farms' => self::normalizeFarms($entry['farms'] ?? []),
            'can_manage_plants' => !empty($entry['can_manage_plants']),
            'email' => trim((string) ($entry['email'] ?? '')),
            'two_factor' => !empty($entry['two_factor']),
        ];
    }

    /** Start the signed-in session for a user record from authenticate(). */
    public function completeLogin(array $record): array
    {
        $now = time();
        $username = trim((string) ($record['username'] ?? ''));
        $name = trim((string) ($record['name'] ?? ''));
        $role = strtolower(trim((string) ($record['role'] ?? 'viewer')));
        $user = [
            'username' => $username,
            'name' => $name !== '' ? $name : $username,
            'role' => in_array($role, self::ROLES, true) ? $role : 'viewer',
            'farms' => self::normalizeFarms($record['farms'] ?? []),
            'can_manage_plants' => !empty($record['can_manage_plants']),
            'theme' => FarmAccounts::normalizeTheme($record['theme'] ?? 'light'),
            'auth_at' => $now,
            'seen_at' => $now,
        ];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        unset($_SESSION['farm_csrf'], $_SESSION['farm_2fa']);
        $_SESSION['farm_user'] = $user;
        if ($this->accounts !== null && (int) ($record['id'] ?? 0) > 0) {
            $this->accounts->recordLogin((int) $record['id']);
        }
        return $this->publicUser($user);
    }

    /** Sign in at once. Returns null when the account needs an email code first. */
    public function login(string $username, string $password): ?array
    {
        $record = $this->authenticate($username, $password);
        if ($record === null || !empty($record['two_factor'])) {
            return null;
        }
        return $this->completeLogin($record);
    }

    /** Send a 6-digit email code and keep the pending sign-in in the session. */
    public function beginTwoFactor(array $record): bool
    {
        $email = trim((string) ($record['email'] ?? ''));
        if (empty($record['two_factor']) || $email === '') {
            return false;
        }
        $code = (string) random_int(100000, 999999);
        $name = trim((string) ($record['name'] ?? '')) ?: (string) $record['username'];
        $minutes = max(1, (int) round($this->twoFactorTtl / 60));
        $body = "Hello {$name},\n\n"
            . "Your farm sign-in code is: {$code}\n\n"
            . "The code expires in {$minutes} " . ($minutes === 1 ? 'minute' : 'minutes') . ".\n"
            . "If you did not try to sign in, ignore this message and check your account.\n";
        if (!FarmMail::send($this->config, $email, 'Your farm sign-in code', $body)) {
            return false;
        }
        $_SESSION['farm_2fa'] = [
            'username' => (string) $record['username'],
            'code_hash' => hash('sha256', $code),
            'expires' => time() + $this->twoFactorTtl,
            'attempts' => 0,
            'sent_at' => time(),
        ];
        return true;
    }

    /** Send a new email code. Returns sent, wait or failed. */
    public function resendTwoFactor(): string
    {
        $pending = $_SESSION['farm_2fa'] ?? null;
        if (!is_array($pending) || !isset($pending['username']) || $this->accounts === null) {
            return 'failed';
        }
        if (time() - (int) ($pending['sent_at'] ?? 0) < 30) {
            return 'wait';
        }
        $account = $this->accounts->userByUsername((string) $pending['username']);
        if ($account === null || !$account['active']) {
            return 'failed';
        }
        return $this->beginTwoFactor($this->recordFromAccount($account)) ? 'sent' : 'failed';
    }

    public function hasPendingTwoFactor(): bool
    {
        $pending = $_SESSION['farm_2fa'] ?? null;
        if (!is_array($pending) || !isset($pending['username'], $pending['code_hash'], $pending['expires'])) {
            return false;
        }
        if ((int) $pending['expires'] < time()) {
            unset($_SESSION['farm_2fa']);
            return false;
        }
        return true;
    }

    public function cancelTwoFactor(): void
    {
        unset($_SESSION['farm_2fa']);
    }

    /** Check an email code. Returns the fresh user record on success. */
    public function verifyTwoFactorCode(string $code): ?array
    {
        $pending = $_SESSION['farm_2fa'] ?? null;
        if (!is_array($pending) || !isset($pending['username'], $pending['code_hash'], $pending['expires'])) {
            return null;
        }
        if ((int) $pending['expires'] < time()) {
            unset($_SESSION['farm_2fa']);
            return null;
        }
        $code = trim($code);
        $attempts = (int) ($pending['attempts'] ?? 0);
        $matches = preg_match('/^\d{6}$/', $code) === 1
            && hash_equals((string) $pending['code_hash'], hash('sha256', $code));
        if (!$matches) {
            $attempts += 1;
            if ($attempts >= $this->twoFactorAttempts) {
                unset($_SESSION['farm_2fa']);
            } else {
                $pending['attempts'] = $attempts;
                $_SESSION['farm_2fa'] = $pending;
            }
            return null;
        }
        $username = (string) $pending['username'];
        unset($_SESSION['farm_2fa']);
        if ($this->accounts !== null) {
            $account = $this->accounts->userByUsername($username);
            if ($account === null || !$account['active']) {
                return null;
            }
            return $this->recordFromAccount($account);
        }
        $entry = $this->users[$username] ?? null;
        if (!is_array($entry) || !isset($entry['password_hash']) || !is_string($entry['password_hash'])) {
            return null;
        }
        $name = trim((string) ($entry['name'] ?? ''));
        $role = strtolower(trim((string) ($entry['role'] ?? 'viewer')));
        return [
            'id' => 0,
            'username' => $username,
            'name' => $name !== '' ? $name : $username,
            'role' => in_array($role, self::ROLES, true) ? $role : 'viewer',
            'farms' => self::normalizeFarms($entry['farms'] ?? []),
            'can_manage_plants' => !empty($entry['can_manage_plants']),
            'email' => trim((string) ($entry['email'] ?? '')),
            'two_factor' => true,
        ];
    }

    public function logout(): void
    {
        if ($this->mode === 'open') {
            return;
        }
        unset($_SESSION['farm_user'], $_SESSION['farm_csrf'], $_SESSION['farm_2fa']);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public function publicUser(array $user): array
    {
        return [
            'username' => $user['username'],
            'name' => $user['name'],
            'role' => $user['role'],
            'farms' => $user['farms'],
            'can_manage_plants' => !empty($user['can_manage_plants']),
            'theme' => FarmAccounts::normalizeTheme($user['theme'] ?? 'light'),
        ];
    }

    public function can(string $action, array $user): bool
    {
        $role = $user['role'] ?? 'viewer';
        if ($action === 'read') {
            return in_array($role, self::ROLES, true);
        }
        if ($action === 'record') {
            return in_array($role, ['worker', 'editor', 'manager'], true);
        }
        if ($action === 'edit') {
            return in_array($role, ['editor', 'manager'], true);
        }
        if ($action === 'plants') {
            if ($role === 'manager') {
                return true;
            }
            if ($role === 'demo') {
                return false;
            }
            return in_array($role, ['viewer', 'worker', 'editor'], true) && !empty($user['can_manage_plants']);
        }
        if (in_array($action, ['delete', 'bulk', 'manage', 'export'], true)) {
            return $role === 'manager';
        }
        return false;
    }

    /** True when the user may open the farm id, or when the user has all farms. */
    public static function allowsFarm(array $user, int $farmId): bool
    {
        if (($user['farms'] ?? []) === '*') {
            return $farmId > 0;
        }
        return in_array($farmId, is_array($user['farms'] ?? null) ? $user['farms'] : [], true);
    }

    /** True when the user may open every farm. */
    public static function allFarms(array $user): bool
    {
        return ($user['farms'] ?? []) === '*';
    }

    /**
     * True when a manager may view or edit this account.
     * A manager with all farms may manage every account. A manager with some
     * farms may manage only non-manager accounts whose farms are all allowed,
     * and the manager's own account.
     */
    public static function canManageUser(array $manager, array $target): bool
    {
        if (($manager['role'] ?? '') !== 'manager') {
            return false;
        }
        if (self::allFarms($manager)) {
            return true;
        }
        $managerName = trim((string) ($manager['username'] ?? ''));
        if ($managerName !== '' && $managerName === trim((string) ($target['username'] ?? ''))) {
            return true;
        }
        if (($target['role'] ?? '') === 'manager') {
            return false;
        }
        $targetFarms = $target['farms'] ?? [];
        if (!is_array($targetFarms) || $targetFarms === []) {
            return false;
        }
        $own = is_array($manager['farms'] ?? null) ? $manager['farms'] : [];
        foreach ($targetFarms as $farmId) {
            if (!in_array((int) $farmId, $own, true)) {
                return false;
            }
        }
        return true;
    }

    private function recordFromAccount(array $account): array
    {
        $name = trim((string) ($account['name'] ?? ''));
        $role = strtolower(trim((string) ($account['role'] ?? 'viewer')));
        return [
            'id' => (int) $account['id'],
            'username' => (string) $account['username'],
            'name' => $name !== '' ? $name : (string) $account['username'],
            'role' => in_array($role, self::ROLES, true) ? $role : 'viewer',
            'farms' => self::normalizeFarms($account['farms'] ?? []),
            'can_manage_plants' => !empty($account['can_manage_plants']),
            'email' => trim((string) ($account['email'] ?? '')),
            'two_factor' => !empty($account['two_factor']),
            'theme' => FarmAccounts::normalizeTheme($account['theme'] ?? 'light'),
        ];
    }

    public static function encodeShareToken(array $payload, string $secret): string
    {
        $body = self::base64Url((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
        $signature = self::base64Url(hash_hmac('sha256', $body, $secret, true));
        return $body . '.' . $signature;
    }

    public static function decodeShareToken(string $token, string $secret): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '' || $secret === '') {
            return null;
        }
        $expected = self::base64Url(hash_hmac('sha256', $parts[0], $secret, true));
        if (!hash_equals($expected, $parts[1])) {
            return null;
        }
        $json = self::base64UrlDecode($parts[0]);
        $payload = json_decode($json, true);
        if (!is_array($payload) || !isset($payload['f'], $payload['e'], $payload['v'])) {
            return null;
        }
        $farmId = (int) $payload['f'];
        $expires = (int) $payload['e'];
        $version = (int) $payload['v'];
        if ($farmId <= 0 || $version < 0) {
            return null;
        }
        if ($expires > 0 && $expires < time()) {
            return null;
        }
        return [
            'farm_id' => $farmId,
            'expires_at' => $expires > 0 ? $expires : 0,
            'version' => $version,
            'link_id' => isset($payload['l']) ? max(0, (int) $payload['l']) : 0,
            'kind' => (string) ($payload['k'] ?? 'share'),
        ];
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $text): string
    {
        $padded = strtr($text, '-_', '+/');
        $mod = strlen($padded) % 4;
        if ($mod > 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }
        $decoded = base64_decode($padded, true);
        return $decoded === false ? '' : $decoded;
    }

    private static function normalizeFarms(mixed $farms): string|array
    {
        if ($farms === '*' || $farms === 'all') {
            return '*';
        }
        if (is_array($farms)) {
            if (in_array('*', $farms, true) || in_array('all', $farms, true)) {
                return '*';
            }
            $ids = [];
            foreach ($farms as $id) {
                $value = (int) $id;
                if ($value > 0) {
                    $ids[] = $value;
                }
            }
            return array_values(array_unique($ids));
        }
        return [];
    }
}
