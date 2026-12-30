<?php
declare(strict_types=1);

/*
 * Database settings.
 *
 * Precedence, highest first:
 *   1. core/config.local.php (a file that is kept out of version control)
 *   2. environment variables FARM_DSN, FARM_DB_USER, FARM_DB_PASSWORD, FARM_TABLE_PREFIX
 *   3. the defaults below
 *
 * A core/config.local.php file can set only the keys it needs. The other keys keep
 * their value from the environment or from the defaults.
 */

$config = [
    'dsn' => getenv('FARM_DSN') ?: 'mysql:host=127.0.0.1;dbname=aurora;charset=utf8mb4',
    // No default login here. Set the database user and password in
    // core/config.local.php or in the environment, so no credential is in git.
    'user' => getenv('FARM_DB_USER') ?: '',
    'password' => getenv('FARM_DB_PASSWORD') ?: '',
    'prefix' => getenv('FARM_TABLE_PREFIX') ?: 'farm_',
    // Public base URL used in password reset links. Empty uses the server name.
    'site_url' => getenv('FARM_SITE_URL') ?: '',
    // Hosts that may be used when site_url is empty, separated by commas.
    'allowed_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) (getenv('FARM_ALLOWED_HOSTS') ?: ''))
    ))),
    // Optional base64 Ed25519 public key. When set, update archives must be signed.
    'update_public_key' => getenv('FARM_UPDATE_PUBLIC_KEY') ?: '',
    'auth' => [
        'mode' => getenv('FARM_AUTH_MODE') ?: 'login',
        'users' => json_decode(getenv('FARM_AUTH_USERS') ?: '[]', true) ?: [],
        'session_name' => getenv('FARM_SESSION_NAME') ?: 'farm_editor_session',
        'idle_timeout' => (int) (getenv('FARM_AUTH_IDLE_TIMEOUT') !== false ? getenv('FARM_AUTH_IDLE_TIMEOUT') : 1800),
        'absolute_timeout' => (int) (getenv('FARM_AUTH_ABSOLUTE_TIMEOUT') !== false ? getenv('FARM_AUTH_ABSOLUTE_TIMEOUT') : 43200),
        'max_failed' => (int) (getenv('FARM_AUTH_MAX_FAILED') !== false ? getenv('FARM_AUTH_MAX_FAILED') : 5),
        'lockout_seconds' => (int) (getenv('FARM_AUTH_LOCKOUT_SECONDS') !== false ? getenv('FARM_AUTH_LOCKOUT_SECONDS') : 300),
        'ip_max_failed' => (int) (getenv('FARM_AUTH_IP_MAX_FAILED') !== false ? getenv('FARM_AUTH_IP_MAX_FAILED') : 20),
        'ip_lockout_seconds' => (int) (getenv('FARM_AUTH_IP_LOCKOUT_SECONDS') !== false ? getenv('FARM_AUTH_IP_LOCKOUT_SECONDS') : 600),
        'share_secret' => getenv('FARM_SHARE_SECRET') ?: '',
        // Minutes a sign-in email code stays valid, and the number of tries.
        'two_factor_ttl' => (int) (getenv('FARM_2FA_TTL') !== false ? getenv('FARM_2FA_TTL') : 600),
        'two_factor_max_attempts' => (int) (getenv('FARM_2FA_ATTEMPTS') !== false ? getenv('FARM_2FA_ATTEMPTS') : 5),
    ],
    'mail' => [
        // From address for password reset links and email sign-in codes.
        'from' => getenv('FARM_MAIL_FROM') ?: (getenv('FARM_NOTIFY_FROM') ?: ''),
        'from_name' => getenv('FARM_MAIL_FROM_NAME') ?: 'AgronomyTas',
        // Write messages to this file instead of sending them. Useful for tests.
        'log_file' => getenv('FARM_MAIL_LOG') ?: '',
        // Seconds a password reset link stays valid.
        'reset_ttl' => (int) (getenv('FARM_RESET_TTL') !== false ? getenv('FARM_RESET_TTL') : 3600),
    ],
    'weather' => [
        'openweather_api_key' => getenv('FARM_OPENWEATHER_API_KEY') ?: '',
        // Forecast source: forecast (5-day key) or onecall (One Call 3.0 key, 8 days).
        'provider' => getenv('FARM_WEATHER_PROVIDER') ?: 'forecast',
        // Optional secret to encrypt a saved key. Falls back to auth.share_secret or backups.key.
        'key_secret' => getenv('FARM_WEATHER_KEY_SECRET') ?: '',
        // Forecast cache and stale fallback times in seconds.
        'cache_seconds' => (int) (getenv('FARM_WEATHER_CACHE_SECONDS') !== false ? getenv('FARM_WEATHER_CACHE_SECONDS') : 600),
        'stale_seconds' => (int) (getenv('FARM_WEATHER_STALE_SECONDS') !== false ? getenv('FARM_WEATHER_STALE_SECONDS') : 86400),
        // For tests only. Leave empty to use https://api.openweathermap.org.
        'base_url' => getenv('FARM_OPENWEATHER_BASE_URL') ?: '',
    ],
    'photos' => [
        // Folder for photo files. Empty uses uploads/photos next to the app.
        'dir' => getenv('FARM_PHOTO_DIR') ?: (getenv('FARM_UPLOAD_DIR') ? rtrim((string) getenv('FARM_UPLOAD_DIR'), '/') . '/photos' : ''),
        // Public URL of that folder. Empty keeps uploads/photos.
        'url' => getenv('FARM_PHOTO_URL') ?: '',
        'quota_bytes' => (int) (getenv('FARM_PHOTO_QUOTA_BYTES') !== false ? getenv('FARM_PHOTO_QUOTA_BYTES') : 52428800),
    ],
    'backups' => [
        'dir' => getenv('FARM_BACKUP_DIR') ?: '',
        'keep' => (int) (getenv('FARM_BACKUP_KEEP') !== false ? getenv('FARM_BACKUP_KEEP') : 7),
        'key' => getenv('FARM_BACKUP_KEY') ?: '',
        'remote_url' => getenv('FARM_BACKUP_REMOTE_URL') ?: '',
        'remote_token' => getenv('FARM_BACKUP_REMOTE_TOKEN') ?: '',
    ],
    'notifications' => [
        // Farm-wide alert destinations. Users can also opt in per farm on their account.
        'email_to' => getenv('FARM_NOTIFY_EMAIL') ?: '',
        'from' => getenv('FARM_NOTIFY_FROM') ?: '',
        'webhook_url' => getenv('FARM_NOTIFY_WEBHOOK') ?: '',
        'webhook_token' => getenv('FARM_NOTIFY_TOKEN') ?: '',
    ],
    // Old rows are deleted after these numbers of days. Set a value to 0 to keep rows.
    'retention' => [
        'auth_log_days' => (int) (getenv('FARM_RETENTION_AUTH_LOG_DAYS') !== false ? getenv('FARM_RETENTION_AUTH_LOG_DAYS') : 365),
        'history_days' => (int) (getenv('FARM_RETENTION_HISTORY_DAYS') !== false ? getenv('FARM_RETENTION_HISTORY_DAYS') : 730),
        'client_ops_days' => (int) (getenv('FARM_RETENTION_CLIENT_OPS_DAYS') !== false ? getenv('FARM_RETENTION_CLIENT_OPS_DAYS') : 30),
        'snapshot_days' => (int) (getenv('FARM_RETENTION_SNAPSHOT_DAYS') !== false ? getenv('FARM_RETENTION_SNAPSHOT_DAYS') : 90),
        'sensor_readings_days' => (int) (getenv('FARM_RETENTION_SENSOR_READINGS_DAYS') !== false ? getenv('FARM_RETENTION_SENSOR_READINGS_DAYS') : 365),
    ],
];

$local = __DIR__ . '/config.local.php';
if (is_file($local)) {
    $overrides = require $local;
    if (is_array($overrides)) {
        $config = array_replace($config, $overrides);
    }
}

return $config;
