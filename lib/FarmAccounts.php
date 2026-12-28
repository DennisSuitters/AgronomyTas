<?php
declare(strict_types=1);

require_once __DIR__ . '/password_compat.php';

/*
 * SQL accounts, password reset tokens and feature flags.
 * All rows use the farm_* table prefix from config.php.
 */
final class FarmAccounts
{
    public const ROLES = ['demo', 'viewer', 'worker', 'editor', 'manager'];

    public const FEATURES = [
        'weather' => [
            'label' => 'Weather',
            'description' => 'Weather forecast widget, API key settings and weather alerts.',
        ],
        'sharing' => [
            'label' => 'Share links',
            'description' => 'Read-only share links, passcodes and calendar feed links.',
        ],
        'backup' => [
            'label' => 'Backup and restore',
            'description' => 'Automatic backups, backup snapshots, restore and restore drill.',
        ],
        'reports' => [
            'label' => 'Reports and data tools',
            'description' => 'Farm reports, CSV and map exports, and CSV or GeoJSON imports.',
        ],
        'api_tokens' => [
            'label' => 'API tokens',
            'description' => 'Long-lived read or write tokens for the HTTP API.',
        ],
        'webhooks' => [
            'label' => 'Webhooks',
            'description' => 'Signed webhook calls when farm data changes.',
        ],
        'notifications' => [
            'label' => 'Reminder alerts',
            'description' => 'Sending reminder alerts by email or webhook.',
        ],
        'offline_maps' => [
            'label' => 'Offline map areas',
            'description' => 'Saving map tiles for use without a network connection.',
        ],
    ];

    private PDO $pdo;
    private string $users;
    private string $resets;
    private string $flags;
    private string $meta;
    private array $config;

    public function __construct(PDO $pdo, string $prefix = 'farm_', array $config = [])
    {
        if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            throw new InvalidArgumentException('Table prefix may only contain letters, numbers and underscores.');
        }
        $this->pdo = $pdo;
        $this->users = $prefix . 'users';
        $this->resets = $prefix . 'password_resets';
        $this->flags = $prefix . 'feature_flags';
        $this->meta = $prefix . 'meta';
        $this->config = $config;
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        try {
            $this->pdo->exec("SET time_zone = '+00:00'");
        } catch (Throwable) {
            /* use the database time zone when the session time zone cannot change */
        }
    }

    /* ----------------------------- feature flags ------------------------- */

    public function ensureDefaults(): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT IGNORE INTO `{$this->flags}` (`key`, `label`, `description`, `enabled`) VALUES (?, ?, ?, 1)"
        );
        foreach (self::FEATURES as $key => $info) {
            $stmt->execute([$key, $info['label'], $info['description']]);
        }
    }

    public function featureFlags(): array
    {
        $rows = [];
        foreach ($this->pdo->query("SELECT `key`, `label`, `description`, `enabled` FROM `{$this->flags}`") as $row) {
            $rows[(string) $row['key']] = $row;
        }
        $list = [];
        foreach (self::FEATURES as $key => $info) {
            $row = $rows[$key] ?? null;
            $list[] = [
                'key' => $key,
                'label' => $row && trim((string) $row['label']) !== '' ? (string) $row['label'] : $info['label'],
                'description' => $row && trim((string) $row['description']) !== '' ? (string) $row['description'] : $info['description'],
                'enabled' => $row ? (bool) (int) $row['enabled'] : true,
            ];
        }
        return $list;
    }

    public function featureMap(): array
    {
        $map = [];
        foreach ($this->featureFlags() as $row) {
            $map[$row['key']] = $row['enabled'];
        }
        return $map;
    }

    public function isFeatureEnabled(string $key): bool
    {
        if (!isset(self::FEATURES[$key])) {
            return true;
        }
        $stmt = $this->pdo->prepare("SELECT `enabled` FROM `{$this->flags}` WHERE `key` = ?");
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value === false ? true : (bool) (int) $value;
    }

    public function setFeatureEnabled(string $key, bool $enabled): array
    {
        if (!isset(self::FEATURES[$key])) {
            throw new InvalidArgumentException('Unknown feature.');
        }
        $info = self::FEATURES[$key];
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->flags}` (`key`, `label`, `description`, `enabled`) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`),
                `enabled` = VALUES(`enabled`)"
        );
        $stmt->execute([$key, $info['label'], $info['description'], $enabled ? 1 : 0]);
        return ['key' => $key, 'label' => $info['label'], 'description' => $info['description'], 'enabled' => $enabled];
    }

    public static function featureLabel(string $key): string
    {
        return (string) (self::FEATURES[$key]['label'] ?? $key);
    }

    /* ------------------------------- users ------------------------------- */

    public function activeUserCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM `{$this->users}` WHERE `active` = 1")->fetchColumn();
    }

    public function listUsers(): array
    {
        $rows = $this->pdo->query("SELECT * FROM `{$this->users}` ORDER BY `username`")->fetchAll();
        return array_map(fn (array $row): array => $this->publicRow($this->normalizeRow($row)), $rows);
    }

    public function userById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->users}` WHERE `id` = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return is_array($row) ? $this->normalizeRow($row) : null;
    }

    public function userByUsername(string $username): ?array
    {
        $username = trim($username);
        if ($username === '') {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->users}` WHERE `username` = ? LIMIT 1");
        $stmt->execute([$username]);
        $row = $stmt->fetch();
        return is_array($row) ? $this->normalizeRow($row) : null;
    }

    public function userByEmail(string $email): ?array
    {
        $email = trim($email);
        if ($email === '') {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->users}` WHERE `email` = ? LIMIT 1");
        $stmt->execute([$email]);
        $row = $stmt->fetch();
        return is_array($row) ? $this->normalizeRow($row) : null;
    }

    /** Find a user by email address or username, for the reset request form. */
    public function userByLogin(string $value): ?array
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (str_contains($value, '@')) {
            $email = $this->userByEmail($value);
            if ($email !== null) {
                return $email;
            }
        }
        return $this->userByUsername($value);
    }

    public function createUser(array $data): array
    {
        $username = $this->validateUsername((string) ($data['username'] ?? ''));
        $name = $this->validateName((string) ($data['name'] ?? ''), $username);
        $email = $this->validateEmail((string) ($data['email'] ?? ''));
        $role = $this->validateRole((string) ($data['role'] ?? 'viewer'));
        $password = (string) ($data['password'] ?? '');
        $this->validatePassword($password);
        $farms = self::encodeFarms($data['farms'] ?? '*');
        $notify = self::filterNotifyToFarms($data['notify'] ?? [], $farms);
        $webhookUrl = $this->validateWebhookUrl((string) ($data['webhook_url'] ?? ''));
        self::assertNotifyWebhookReady($notify, $webhookUrl);
        $active = array_key_exists('active', $data) ? (bool) $data['active'] : true;
        $twoFactor = array_key_exists('two_factor', $data) ? (bool) $data['two_factor'] : false;
        $canManagePlants = array_key_exists('can_manage_plants', $data) ? (bool) $data['can_manage_plants'] : false;
        if ($this->usernameTaken($username)) {
            throw new InvalidArgumentException('That username is already in use.');
        }
        if ($this->emailTaken($email)) {
            throw new InvalidArgumentException('That email address is already in use.');
        }
        $hash = farm_password_hash($password);
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO `{$this->users}`
                    (`username`, `name`, `email`, `password_hash`, `role`, `farms`, `active`, `two_factor`, `can_manage_plants`, `webhook_url`, `notify`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $username, $name, $email, $hash, $role, $farms,
                $active ? 1 : 0, $twoFactor ? 1 : 0, $canManagePlants ? 1 : 0,
                $webhookUrl, self::encodeNotify($notify),
            ]);
        } catch (PDOException $error) {
            throw new RuntimeException('The account could not be saved. Check that the username and email are new.', 0, $error);
        }
        $user = $this->userById((int) $this->pdo->lastInsertId());
        if ($user === null) {
            throw new RuntimeException('The account was saved but could not be read back.');
        }
        return $this->publicRow($user);
    }

    public function updateUser(int $id, array $data): array
    {
        $current = $this->userById($id);
        if ($current === null) {
            throw new InvalidArgumentException('That user was not found.');
        }
        $name = array_key_exists('name', $data)
            ? $this->validateName((string) $data['name'], $current['username'])
            : $current['name'];
        $email = array_key_exists('email', $data)
            ? $this->validateEmail((string) $data['email'])
            : $current['email'];
        if ($this->emailTaken($email, $id)) {
            throw new InvalidArgumentException('That email address is already in use.');
        }
        $role = array_key_exists('role', $data)
            ? $this->validateRole((string) $data['role'])
            : $current['role'];
        if (array_key_exists('farms', $data)) {
            $farms = self::encodeFarms($data['farms']);
        } else {
            $farms = $current['farms'] === '*' ? '*' : (string) json_encode($current['farms'], JSON_UNESCAPED_SLASHES);
        }
        $notify = self::filterNotifyToFarms(
            array_key_exists('notify', $data) ? $data['notify'] : ($current['notify'] ?? []),
            $farms
        );
        $webhookUrl = array_key_exists('webhook_url', $data)
            ? $this->validateWebhookUrl((string) $data['webhook_url'])
            : (string) ($current['webhook_url'] ?? '');
        self::assertNotifyWebhookReady($notify, $webhookUrl);
        $active = array_key_exists('active', $data) ? (bool) $data['active'] : (bool) $current['active'];
        $twoFactor = array_key_exists('two_factor', $data) ? (bool) $data['two_factor'] : (bool) $current['two_factor'];
        $canManagePlants = array_key_exists('can_manage_plants', $data)
            ? (bool) $data['can_manage_plants'] : (bool) ($current['can_manage_plants'] ?? false);
        if ($twoFactor && $email === '') {
            throw new InvalidArgumentException('Add an email address before you turn on email two-step sign-in.');
        }
        $hash = null;
        if (isset($data['password']) && trim((string) $data['password']) !== '') {
            $password = (string) $data['password'];
            $this->validatePassword($password);
            $hash = farm_password_hash($password);
        }
        $sql = "UPDATE `{$this->users}`
                SET `name` = ?, `email` = ?, `role` = ?, `farms` = ?, `active` = ?, `two_factor` = ?,
                    `can_manage_plants` = ?, `webhook_url` = ?, `notify` = ?"
            . ($hash !== null ? ', `password_hash` = ?' : '')
            . ' WHERE `id` = ?';
        $params = [
            $name, $email, $role, $farms, $active ? 1 : 0, $twoFactor ? 1 : 0,
            $canManagePlants ? 1 : 0, $webhookUrl, self::encodeNotify($notify),
        ];
        if ($hash !== null) {
            $params[] = $hash;
        }
        $params[] = $id;
        try {
            $this->pdo->prepare($sql)->execute($params);
        } catch (PDOException $error) {
            throw new RuntimeException('The account could not be saved. Check that the email address is new.', 0, $error);
        }
        $updated = $this->userById($id);
        if ($updated === null) {
            throw new RuntimeException('The account was saved but could not be read back.');
        }
        return $this->publicRow($updated);
    }

    public static function normalizeTheme(mixed $theme): string
    {
        $value = strtolower(trim((string) $theme));
        return in_array($value, ['light', 'dark', 'hc'], true) ? $value : 'light';
    }

    /** Save the signed-in user's theme choice. */
    public function setTheme(int $id, string $theme): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->users}` SET `theme` = ? WHERE `id` = ?"
        );
        $stmt->execute([self::normalizeTheme($theme), $id]);
    }

    public function recordLogin(int $id): void
    {
        if ($id <= 0) {
            return;
        }
        $stmt = $this->pdo->prepare("UPDATE `{$this->users}` SET `last_login_at` = UTC_TIMESTAMP() WHERE `id` = ?");
        $stmt->execute([$id]);
    }

    /* -------------------------- password resets -------------------------- */

    /** Make a one-time reset token. Returns the raw token and expiry time. */
    public function createPasswordReset(int $userId, ?int $ttl = null): ?array
    {
        $user = $this->userById($userId);
        if ($user === null || !$user['active'] || $user['email'] === '') {
            return null;
        }
        $ttl = $ttl ?? (int) ($this->config['mail']['reset_ttl'] ?? 3600);
        $ttl = max(300, min(86400, $ttl));
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $expiresAt = time() + $ttl;
        $this->pdo->prepare(
            "UPDATE `{$this->resets}` SET `used_at` = UTC_TIMESTAMP() WHERE `user_id` = ? AND `used_at` IS NULL"
        )->execute([$userId]);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->resets}` (`user_id`, `token_hash`, `expires_at`) VALUES (?, ?, ?)"
        );
        $stmt->execute([$userId, $hash, gmdate('Y-m-d H:i:s', $expiresAt)]);
        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    public function findPasswordReset(string $token): ?array
    {
        $row = $this->passwordResetRow($token);
        if ($row === null) {
            return null;
        }
        if ($row['used_at'] !== null || (int) $row['active'] !== 1) {
            return null;
        }
        if ((int) strtotime((string) $row['expires_at'] . ' UTC') < time()) {
            return null;
        }
        return [
            'user' => $this->publicRow($this->normalizeRow($row)),
            'expires_at' => (string) $row['expires_at'],
        ];
    }

    /** Set a new password from a valid one-time token. */
    public function consumePasswordReset(string $token, string $newPassword): array
    {
        $this->validatePassword($newPassword);
        $hash = hash('sha256', $token);
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                "SELECT r.`id` AS `reset_id`, r.`user_id`, r.`expires_at`, r.`used_at`, u.`active`, u.`username`
                 FROM `{$this->resets}` r
                 JOIN `{$this->users}` u ON u.`id` = r.`user_id`
                 WHERE r.`token_hash` = ? LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([$hash]);
            $row = $stmt->fetch();
            if (!is_array($row) || $row['used_at'] !== null || (int) $row['active'] !== 1
                || (int) strtotime((string) $row['expires_at'] . ' UTC') < time()) {
                throw new InvalidArgumentException('This password reset link is not valid or has expired.');
            }
            $userId = (int) $row['user_id'];
            $this->pdo->prepare(
                "UPDATE `{$this->users}` SET `password_hash` = ?, `updated_at` = CURRENT_TIMESTAMP WHERE `id` = ?"
            )->execute([farm_password_hash($newPassword), $userId]);
            $this->pdo->prepare(
                "UPDATE `{$this->resets}` SET `used_at` = UTC_TIMESTAMP() WHERE `user_id` = ? AND `used_at` IS NULL"
            )->execute([$userId]);
            $this->pdo->commit();
            return ['user_id' => $userId, 'username' => (string) $row['username']];
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    private function passwordResetRow(string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT r.`id` AS `reset_id`, r.`user_id`, r.`expires_at`, r.`used_at`,
                    u.`id`, u.`username`, u.`name`, u.`email`, u.`password_hash`, u.`role`,
                    u.`farms`, u.`active`, u.`two_factor`, u.`can_manage_plants`, u.`last_login_at`, u.`created_at`, u.`updated_at`
             FROM `{$this->resets}` r
             JOIN `{$this->users}` u ON u.`id` = r.`user_id`
             WHERE r.`token_hash` = ? LIMIT 1"
        );
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /* ------------------------------ validation --------------------------- */

    public static function normalizeFarms(mixed $farms): string|array
    {
        if ($farms === '*' || $farms === 'all') {
            return '*';
        }
        if (is_string($farms)) {
            $trimmed = trim($farms);
            if ($trimmed === '*' || strtolower($trimmed) === 'all') {
                return '*';
            }
            $farms = preg_split('/[\s,]+/', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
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

    public static function encodeFarms(mixed $farms): string
    {
        $normalized = self::normalizeFarms($farms);
        return $normalized === '*' ? '*' : (string) json_encode($normalized, JSON_UNESCAPED_SLASHES);
    }

    public static function farmsInput(mixed $farms): string
    {
        $normalized = self::normalizeFarms($farms);
        return $normalized === '*' ? '*' : implode(',', $normalized);
    }

    public static function farmsLabel(mixed $farms): string
    {
        $normalized = self::normalizeFarms($farms);
        if ($normalized === '*') {
            return 'All farms';
        }
        return $normalized === [] ? 'No farms' : 'Farm ' . implode(', ', $normalized);
    }

    /** Normalize per-farm alert channels to {farm id: [email, webhook]} in a fixed order. */
    public static function normalizeNotify(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = trim($raw) === '' ? [] : json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $farmId => $channels) {
            $id = (int) $farmId;
            if ($id <= 0) {
                continue;
            }
            if (is_string($channels)) {
                $channels = preg_split('/[\s,]+/', $channels, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            }
            if (!is_array($channels)) {
                continue;
            }
            $clean = [];
            foreach (['email', 'webhook'] as $channel) {
                if (in_array($channel, $channels, true) || !empty($channels[$channel])) {
                    $clean[] = $channel;
                }
            }
            if ($clean !== []) {
                $out[(string) $id] = $clean;
            }
        }
        ksort($out, SORT_NUMERIC);
        return $out;
    }

    public static function encodeNotify(mixed $raw): ?string
    {
        $map = self::normalizeNotify($raw);
        return $map === [] ? null : (string) json_encode($map, JSON_UNESCAPED_SLASHES);
    }

    /** Channels a user chose for one farm. */
    public static function notifyForFarm(mixed $raw, int $farmId): array
    {
        $map = self::normalizeNotify($raw);
        return $map[(string) $farmId] ?? [];
    }

    public static function notifyLabel(mixed $raw, array $farmNames = []): string
    {
        $map = self::normalizeNotify($raw);
        if ($map === []) {
            return 'None';
        }
        $parts = [];
        foreach ($map as $farmId => $channels) {
            $name = $farmNames[(int) $farmId] ?? ('Farm ' . $farmId);
            $labels = array_map(static fn (string $channel): string => $channel === 'email' ? 'Email' : 'Webhook', $channels);
            $parts[] = $name . ': ' . implode(', ', $labels);
        }
        return implode('; ', $parts);
    }

    private static function filterNotifyToFarms(mixed $raw, mixed $farms): array
    {
        $map = self::normalizeNotify($raw);
        if (is_string($farms)) {
            $trimmed = trim($farms);
            if ($trimmed !== '' && str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $farms = $decoded;
                }
            }
        }
        $allowed = self::normalizeFarms($farms);
        if ($allowed === '*') {
            return $map;
        }
        $out = [];
        foreach ($map as $farmId => $channels) {
            if (in_array((int) $farmId, $allowed, true)) {
                $out[(string) $farmId] = $channels;
            }
        }
        return $out;
    }

    private static function assertNotifyWebhookReady(array $notify, string $webhookUrl): void
    {
        if ($webhookUrl !== '') {
            return;
        }
        foreach ($notify as $channels) {
            if (in_array('webhook', $channels, true)) {
                throw new InvalidArgumentException('Add a webhook URL before you turn on webhook notifications.');
            }
        }
    }

    private function validateWebhookUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (strlen($url) > 500) {
            throw new InvalidArgumentException('Enter a webhook URL of 500 characters or fewer.');
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false
            || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            throw new InvalidArgumentException('Enter a valid webhook URL that starts with http:// or https://.');
        }
        return $url;
    }

    private function validateUsername(string $username): string
    {
        $username = trim($username);
        if ($username === '' || mb_strlen($username) > 120) {
            throw new InvalidArgumentException('Enter a username of 120 characters or fewer.');
        }
        if (!preg_match('/^[A-Za-z0-9._@-]+$/', $username)) {
            throw new InvalidArgumentException('The username may use letters, numbers, dots, dashes, underscores and @.');
        }
        return $username;
    }

    private function validateName(string $name, string $username): string
    {
        $name = trim($name);
        if ($name === '') {
            $name = $username;
        }
        if (mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Enter a display name of 120 characters or fewer.');
        }
        return $name;
    }

    private function validateEmail(string $email): string
    {
        $email = trim($email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }
        return $email;
    }

    private function validateRole(string $role): string
    {
        $role = strtolower(trim($role));
        if (!in_array($role, self::ROLES, true)) {
            throw new InvalidArgumentException('Choose a valid role.');
        }
        return $role;
    }

    public function validatePassword(string $password): void
    {
        if (strlen($password) < 8) {
            throw new InvalidArgumentException('Use a password with at least 8 characters.');
        }
        if (strlen($password) > 200) {
            throw new InvalidArgumentException('Use a password with 200 characters or fewer.');
        }
    }

    private function usernameTaken(string $username, int $exceptId = 0): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `{$this->users}` WHERE `username` = ? AND `id` <> ?"
        );
        $stmt->execute([$username, $exceptId]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function emailTaken(string $email, int $exceptId = 0): bool
    {
        if ($email === '') {
            return false;
        }
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `{$this->users}` WHERE `email` = ? AND `id` <> ?"
        );
        $stmt->execute([$email, $exceptId]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function normalizeRow(array $row): array
    {
        $rawFarms = trim((string) ($row['farms'] ?? ''));
        if ($rawFarms === '*') {
            $farms = '*';
        } elseif ($rawFarms === '') {
            $farms = [];
        } else {
            $decoded = json_decode($rawFarms, true);
            $farms = self::normalizeFarms(is_array($decoded) ? $decoded : $rawFarms);
        }
        $role = strtolower(trim((string) ($row['role'] ?? 'viewer')));
        return [
            'id' => (int) ($row['id'] ?? 0),
            'username' => (string) ($row['username'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'email' => (string) ($row['email'] ?? ''),
            'password_hash' => (string) ($row['password_hash'] ?? ''),
            'role' => in_array($role, self::ROLES, true) ? $role : 'viewer',
            'farms' => $farms,
            'active' => (bool) (int) ($row['active'] ?? 1),
            'two_factor' => (bool) (int) ($row['two_factor'] ?? 0),
            'can_manage_plants' => (bool) (int) ($row['can_manage_plants'] ?? 0),
            'theme' => self::normalizeTheme($row['theme'] ?? 'light'),
            'webhook_url' => (string) ($row['webhook_url'] ?? ''),
            'notify' => self::normalizeNotify($row['notify'] ?? null),
            'last_login_at' => $row['last_login_at'] !== null && $row['last_login_at'] !== '' ? (string) $row['last_login_at'] : '',
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    private function publicRow(array $row): array
    {
        unset($row['password_hash']);
        return $row;
    }
}
