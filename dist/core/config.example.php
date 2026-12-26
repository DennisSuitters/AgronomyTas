<?php
// Copy this file to core/config.local.php and change the values, or open /install
// in a browser and let the installer write config.local.php for you.
return [
    'dsn' => 'mysql:host=127.0.0.1;dbname=farm;charset=utf8mb4',
    'user' => 'farm_user',
    'password' => 'change-me',
    'prefix' => 'farm_',
    // Public base URL for password reset links. Empty uses the request host.
    'site_url' => '',
    // Standalone sign-in. Accounts live in the SQL users table.
    'auth' => [
        'mode' => 'login',
        'session_name' => 'farm_editor_session',
        'idle_timeout' => 1800,
        'absolute_timeout' => 43200,
        'max_failed' => 5,
        'lockout_seconds' => 300,
        'ip_max_failed' => 20,
        'ip_lockout_seconds' => 600,
        'share_secret' => 'change-this-secret',
        // Minutes a sign-in email code stays valid, and the number of tries.
        'two_factor_ttl' => 600,
        'two_factor_max_attempts' => 5,
    ],
    // Password reset links and email sign-in codes.
    'mail' => [
        'from' => 'farm@example.com',
        'from_name' => 'AgronomyTas',
        // Write mail to a file instead of sending it. Useful for tests.
        'log_file' => '',
        'reset_ttl' => 3600,
    ],
    // Optional photo folder and public URL. Empty uses uploads/photos.
    // 'photos' => [
    //     'dir' => '',
    //     'url' => '',
    //     'quota_bytes' => 52428800,
    // ],
    // Optional OpenWeatherMap key for the weather widget.
    // provider: forecast (5-day key) or onecall (One Call 3.0 key, 8 days).
    // 'weather' => [
    //     'openweather_api_key' => 'change-me',
    //     'provider' => 'forecast',
    //     'key_secret' => 'optional-key-encryption-secret',
    //     'cache_seconds' => 600,
    //     'stale_seconds' => 86400,
    // ],
    // Optional automatic backup folder and copies to keep.
    // 'backups' => [
    //     'dir' => '',
    //     'keep' => 7,
    //     'key' => 'optional-encryption-secret',
    //     'remote_url' => 'https://backup.example/upload',
    //     'remote_token' => 'change-me',
    // ],
    // Optional alerts sent outside the editor. Run bin/send-reminders.php from cron.
    // 'notifications' => [
    //     'email_to' => 'owner@example.com',
    //     'from' => 'farm@example.com',
    //     'webhook_url' => 'https://alerts.example/hook',
    //     'webhook_token' => 'change-me',
    // ],
    // Optional retention limits in days. Set a value to 0 to keep that data.
    // 'retention' => [
    //     'auth_log_days' => 365,
    //     'history_days' => 730,
    //     'client_ops_days' => 30,
    //     'snapshot_days' => 90,
    // ],
];
