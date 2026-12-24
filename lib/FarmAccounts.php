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
        // During a fresh install no user exists yet. Create the demo account only
        // after the first administrator exists, so install can still count users.
        $userCount = (int) $this->pdo->query("SELECT COUNT(*) FROM `{$this->users}`")->fetchColumn();
        if ($userCount > 0) {
            $this->ensureDemoAccount();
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

    /** Farm that holds the seeded example data, or null when no demo farm exists. */
    public function demoFarmId(): ?int
    {
        $stmt = $this->pdo->prepare("SELECT `value` FROM `{$this->meta}` WHERE `name` = 'demo_farm_id'");
        $stmt->execute();
        $value = $stmt->fetchColumn();
        if ($value === false || !ctype_digit((string) $value) || (int) $value <= 0) {
            return null;
        }
        return (int) $value;
    }

    /** Create the read-only demo account once. Never overwrite an existing demo user. */
    public function ensureDemoAccount(): ?array
    {
        $demoFarmId = $this->demoFarmId();
        if ($demoFarmId === null) {
            return null;
        }
        $existing = $this->userByUsername('demo');
        if ($existing !== null) {
            return $existing['role'] === 'demo' ? $this->publicRow($existing) : null;
        }
        if ($this->userByEmail('demo@example.test') !== null) {
            return null;
        }
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO `{$this->users}`
                    (`username`, `name`, `email`, `password_hash`, `role`, `farms`, `active`, `two_factor`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                'demo', 'Demo account', 'demo@example.test',
                farm_password_hash(bin2hex(random_bytes(32))),
                'demo', (string) $demoFarmId, 1, 0,
            ]);
        } catch (PDOException) {
            return null;
        }
        $user = $this->userById((int) $this->pdo->lastInsertId());
        return $user === null ? null : $this->publicRow($user);
    }

    /** The active demo account, or null when it is missing, disabled or has no demo farm. */
    public function demoUser(): ?array
    {
        if ($this->demoFarmId() === null) {
            return null;
        }
        $user = $this->userByUsername('demo');
        if ($user === null || $user['role'] !== 'demo' || !$user['active']) {
            return null;
        }
        return $this->publicRow($user);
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
        $active = array_key_exists('active', $data) ? (bool) $data['active'] : true;
        $twoFactor = array_key_exists('two_factor', $data) ? (bool) $data['two_factor'] : false;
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
                    (`username`, `name`, `email`, `password_hash`, `role`, `farms`, `active`, `two_factor`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $username, $name, $email, $hash, $role, $farms,
                $active ? 1 : 0, $twoFactor ? 1 : 0,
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
        $active = array_key_exists('active', $data) ? (bool) $data['active'] : (bool) $current['active'];
        $twoFactor = array_key_exists('two_factor', $data) ? (bool) $data['two_factor'] : (bool) $current['two_factor'];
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
                SET `name` = ?, `email` = ?, `role` = ?, `farms` = ?, `active` = ?, `two_factor` = ?"
            . ($hash !== null ? ', `password_hash` = ?' : '')
            . ' WHERE `id` = ?';
        $params = [$name, $email, $role, $farms, $active ? 1 : 0, $twoFactor ? 1 : 0];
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

    public function updateProfile(int $id, string $name, string $email): array
    {
        return $this->updateUser($id, ['name' => $name, 'email' => $email]);
    }

    public function changePassword(int $id, string $currentPassword, string $newPassword): void
    {
        $user = $this->userById($id);
        if ($user === null) {
            throw new InvalidArgumentException('That user was not found.');
        }
        if (!farm_password_verify($currentPassword, $user['password_hash'])) {
            throw new InvalidArgumentException('The current password is not right.');
        }
        $this->setPassword($id, $newPassword);
    }

    public function setPassword(int $id, string $newPassword): void
    {
        $this->validatePassword($newPassword);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->users}` SET `password_hash` = ?, `updated_at` = CURRENT_TIMESTAMP WHERE `id` = ?"
        );
        $stmt->execute([farm_password_hash($newPassword), $id]);
    }

    public function setActive(int $id, bool $active): array
    {
        return $this->updateUser($id, ['active' => $active]);
    }

    public function setTwoFactor(int $id, bool $enabled): array
    {
        return $this->updateUser($id, ['two_factor' => $enabled]);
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
                    u.`farms`, u.`active`, u.`two_factor`, u.`last_login_at`, u.`created_at`, u.`updated_at`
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
