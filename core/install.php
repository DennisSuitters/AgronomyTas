<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/FarmRuntime.php';
require_once dirname(__DIR__) . '/lib/FarmPage.php';
require_once dirname(__DIR__) . '/lib/FarmStore.php';
require_once dirname(__DIR__) . '/lib/FarmAccounts.php';

$config = FarmRuntime::loadConfig();
$requirements = FarmRuntime::requirements();
$criticalOk = FarmRuntime::criticalOk($requirements);
$base = FarmRuntime::baseUrl($config);
$usingHttps = FarmRuntime::isHttps($config);
FarmRuntime::startSession($config);

$checkPdo = null;
$dbReady = false;
$dbError = '';
try {
    $checkPdo = FarmRuntime::connect($config);
    $checkPdo->query('SELECT 1');
    $dbReady = true;
} catch (Throwable $exception) {
    $dbError = $exception->getMessage();
}

$existingTables = 0;
if ($dbReady && $checkPdo !== null) {
    try {
        $existingTables = (int) $checkPdo->query(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        )->fetchColumn();
    } catch (Throwable) {
        $existingTables = 0;
    }
}
// A site that already has setup files or database tables needs a setup key.
$needsInstallKey = FarmRuntime::hasLocalConfig() || $existingTables > 0;
$installKey = trim((string) getenv('FARM_INSTALL_KEY'));
if ($needsInstallKey && $installKey === '') {
    http_response_code(403);
    FarmPage::begin('Install locked', null, ['base' => $base]);
    ?>
    <section class="page-card">
        <h1>Install is locked</h1>
        <p>This site already has setup files or database tables. To install again, set <code>FARM_INSTALL_KEY</code> on the server, then open this page with that key.</p>
        <p><a class="btn" href="<?= $base ?>login">Go to sign in</a></p>
    </section>
    <?php
    FarmPage::end();
    exit;
}

if (FarmRuntime::isInstalled($config)) {
    FarmPage::begin('Installed', null, ['base' => $base]);
    ?>
    <section class="page-card">
        <h1>Already installed</h1>
        <p>This app already has a database connection and at least one active user.</p>
        <p><a class="btn" href="<?= $base ?>login">Go to sign in</a></p>
    </section>
    <?php
    FarmPage::requirementsBox($requirements, true);
    FarmPage::end();
    exit;
}

$dsn = (string) ($config['dsn'] ?? '');
$defaults = [
    'db_host' => '127.0.0.1',
    'db_port' => '3306',
    'db_name' => '',
    'db_user' => (string) ($config['user'] ?? ''),
    'db_prefix' => (string) ($config['prefix'] ?? 'farm_'),
    'admin_username' => '',
    'admin_name' => '',
    'admin_email' => '',
];
if (preg_match('/host=([^;]+)/', $dsn, $match)) {
    $defaults['db_host'] = trim($match[1], "() \t\n\r\0\x0B'\"");
}
if (preg_match('/port=(\d+)/', $dsn, $match)) {
    $defaults['db_port'] = $match[1];
}
if (preg_match('/dbname=([^;]+)/', $dsn, $match)) {
    $defaults['db_name'] = trim($match[1]);
}
$values = $defaults;
$error = '';
$errorField = '';
$status = 200;
$existingDbName = (string) ($values['db_name'] ?? '');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    foreach (array_keys($values) as $key) {
        if (isset($_POST[$key])) {
            $values[$key] = trim((string) $_POST[$key]);
        }
    }
    $adminPassword = (string) ($_POST['admin_password'] ?? '');
    $adminConfirm = (string) ($_POST['admin_password_confirm'] ?? '');
    if (!$criticalOk) {
        $error = 'This server does not meet the requirements. Fix the missing PHP functions before you install.';
        $status = 503;
    } elseif (!FarmPage::verifyCsrf()) {
        $error = 'The form expired. Reload the page and try again.';
        $status = 400;
    } elseif ($needsInstallKey && !hash_equals($installKey, (string) ($_POST['install_key'] ?? $_GET['key'] ?? ''))) {
        $error = 'Enter the setup key.';
        $errorField = 'install_key';
        $status = 400;
    } elseif ($values['admin_username'] === '') {
        $error = 'Enter a username for the first administrator.';
        $errorField = 'admin_username';
        $status = 400;
    } elseif ($values['admin_email'] === '' || filter_var($values['admin_email'], FILTER_VALIDATE_EMAIL) === false) {
        $error = 'Enter a valid email address for the first administrator.';
        $errorField = 'admin_email';
        $status = 400;
    } elseif (strlen($adminPassword) < 8) {
        $error = 'Use an administrator password with at least 8 characters.';
        $errorField = 'admin_password';
        $status = 400;
    } elseif ($adminPassword !== $adminConfirm) {
        $error = 'The two administrator passwords do not match.';
        $errorField = 'admin_password_confirm';
        $status = 400;
    } else {
        try {
            if (!$dbReady) {
                $host = $values['db_host'];
                $port = (int) $values['db_port'];
                $dbName = $values['db_name'];
                $dbUser = $values['db_user'];
                $prefix = $values['db_prefix'];
                if ($host === '' || preg_match('/[;\s\x00-\x1f]/', $host)) {
                    throw new InvalidArgumentException('Enter a valid database host.');
                }
                if ($port < 1 || $port > 65535) {
                    throw new InvalidArgumentException('Enter a database port between 1 and 65535.');
                }
                if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
                    throw new InvalidArgumentException('The database name may use letters, numbers and underscores.');
                }
                if ($dbUser === '') {
                    throw new InvalidArgumentException('Enter the database user name.');
                }
                if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
                    throw new InvalidArgumentException('The table prefix may use letters, numbers and underscores.');
                }
                $dbPassword = (string) ($_POST['db_password'] ?? '');
                $newDsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $dbName . ';charset=utf8mb4';
                $serverDsn = 'mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4';
                $options = [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ];
                try {
                    $pdo = new PDO($newDsn, $dbUser, $dbPassword, $options);
                } catch (PDOException $connectError) {
                    $message = $connectError->getMessage();
                    if (str_contains($message, 'Unknown database') || str_contains($message, '1049')) {
                        $serverPdo = new PDO($serverDsn, $dbUser, $dbPassword, $options);
                        $serverPdo->exec(
                            "CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
                        );
                        $pdo = new PDO($newDsn, $dbUser, $dbPassword, $options);
                    } else {
                        throw new RuntimeException(
                            'Could not connect to the database. Check the host, database name, user and password.',
                            0,
                            $connectError
                        );
                    }
                }
                $local = FarmRuntime::localConfigValues($config, $newDsn, $dbUser, $dbPassword, $prefix);
                FarmRuntime::saveLocalConfig($local);
                $config = array_replace($config, $local);
                $existingDbName = $dbName;
            } else {
                $pdo = $checkPdo;
                $prefix = (string) ($config['prefix'] ?? 'farm_');
                $currentMode = strtolower(trim((string) ($config['auth']['mode'] ?? 'login')));
                if (!FarmRuntime::hasLocalConfig() || $currentMode !== 'login') {
                    $local = FarmRuntime::localConfigValues(
                        $config,
                        (string) ($config['dsn'] ?? ''),
                        (string) ($config['user'] ?? ''),
                        (string) ($config['password'] ?? ''),
                        $prefix
                    );
                    FarmRuntime::saveLocalConfig($local);
                    $config['auth'] = $local['auth'];
                }
            }
            $prefix = (string) ($config['prefix'] ?? 'farm_');
            $store = new FarmStore($pdo, $prefix, $config);
            $store->ensureSchema();
            $store->seedIfEmpty();
            $accounts = new FarmAccounts($pdo, $prefix, $config);
            $accounts->ensureDefaults();
            if ($accounts->activeUserCount() > 0) {
                throw new RuntimeException('This database already has an active user. Go to the sign-in page.');
            }
            $created = $accounts->createUser([
                'username' => $values['admin_username'],
                'name' => $values['admin_name'],
                'email' => $values['admin_email'],
                'password' => $adminPassword,
                'role' => 'manager',
                'farms' => '*',
                'active' => true,
            ]);
            $store->audit(
                'installer',
                'install',
                'Installed the app and created user ' . $created['username'],
                1,
                FarmRuntime::clientIp()
            );
            // Send HTTP visitors to HTTPS when this install runs over HTTPS.
            FarmRuntime::setHttpsRedirect($usingHttps);
            header('Location: ' . FarmRuntime::baseUrl($config) . 'login?installed=1', true, 303);
            exit;
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
            $lower = strtolower($error);
            if (str_contains($lower, 'host')) {
                $errorField = 'db_host';
            } elseif (str_contains($lower, 'port')) {
                $errorField = 'db_port';
            } elseif (str_contains($lower, 'database name')) {
                $errorField = 'db_name';
            } elseif (str_contains($lower, 'prefix')) {
                $errorField = 'db_prefix';
            } elseif (str_contains($lower, 'database user')) {
                $errorField = 'db_user';
            } elseif (str_contains($lower, 'database') || str_contains($lower, 'connect')) {
                $errorField = 'db_user';
            } elseif (str_contains(strtolower($error), 'email')) {
                $errorField = 'admin_email';
            } elseif (str_contains(strtolower($error), 'username')) {
                $errorField = 'admin_username';
            } elseif (str_contains(strtolower($error), 'password')) {
                $errorField = 'admin_password';
            }
            $status = 400;
        }
    }
}

http_response_code($status);
FarmPage::begin('Install', null, ['base' => $base]);
if ($error !== '') {
    FarmPage::alert('error', $error, 'form-error');
}
?>
<section class="page-card" aria-labelledby="install-title">
    <span class="hint">Setup</span>
    <h1 id="install-title">Install AgronomyTas</h1>
    <?php if (!$criticalOk): ?>
        <?php FarmPage::alert('error', 'Installation is off until the missing PHP functions are available on this server.'); ?>
    <?php endif; ?>
    <?php if ($dbReady): ?>
        <p>The database connection is ready<?= $existingDbName !== '' ? ' (database ' . FarmPage::escape($existingDbName) . ')' : '' ?>.
            Table prefix: <code><?= FarmPage::escape((string) ($config['prefix'] ?? 'farm_')) ?></code>.
            Create the first administrator account.</p>
    <?php else: ?>
        <p>Enter the database details and the first administrator account. The app creates its tables and example farm data.</p>
        <?php if ($dbError !== ''): ?>
            <p class="hint">The current database setup is not ready yet. Enter the connection details below.</p>
        <?php endif; ?>
    <?php endif; ?>
    <p class="hint" id="https-note"><?php if ($usingHttps): ?>
        This page uses HTTPS. The installer adds a redirect from HTTP to HTTPS to <code>.htaccess</code> when it finishes.
    <?php else: ?>
        This page uses HTTP. The installer does not add an HTTPS redirect to <code>.htaccess</code>.
    <?php endif; ?></p>
    <form method="post" action="<?= $base ?>install" class="stack" autocomplete="off">
        <?= FarmPage::csrfField() ?>
        <?php if (!$dbReady): ?>
            <h2>Database</h2>
            <div class="form-row">
                <label class="field">Database host
                    <input name="db_host" value="<?= FarmPage::escape($values['db_host']) ?>" required maxlength="120" placeholder="127.0.0.1"<?= FarmPage::invalid($errorField === 'db_host', true) ?>>
                </label>
                <label class="field">Port
                    <input name="db_port" value="<?= FarmPage::escape($values['db_port']) ?>" required inputmode="numeric" pattern="[0-9]+" maxlength="5"<?= FarmPage::invalid($errorField === 'db_port', $errorField === 'db_port') ?>>
                </label>
            </div>
            <div class="form-row">
                <label class="field">Database name
                    <input name="db_name" value="<?= FarmPage::escape($values['db_name']) ?>" required maxlength="64" autocapitalize="none" spellcheck="false" placeholder="farm"<?= FarmPage::invalid($errorField === 'db_name', $errorField === 'db_name') ?>>
                </label>
                <label class="field">Table prefix
                    <input name="db_prefix" value="<?= FarmPage::escape($values['db_prefix']) ?>" required maxlength="32" autocapitalize="none" spellcheck="false"<?= FarmPage::invalid($errorField === 'db_prefix', $errorField === 'db_prefix') ?>>
                    <small>Letters, numbers and underscores. Use <code>farm_</code> unless you need another prefix.</small>
                </label>
            </div>
            <div class="form-row">
                <label class="field">Database user
                    <input name="db_user" value="<?= FarmPage::escape($values['db_user']) ?>" required maxlength="120" autocapitalize="none" spellcheck="false"<?= FarmPage::invalid($errorField === 'db_user', $errorField === 'db_user') ?>>
                </label>
                <label class="field">Database password
                    <input id="install-db-password" name="db_password" type="password" autocomplete="new-password" maxlength="255">
                    <small>Kept in core/config.local.php, which is not in version control.</small>
                </label>
            </div>
        <?php endif; ?>
        <?php if ($needsInstallKey): ?>
            <label class="field">Setup key
                <input name="install_key" type="password" autocomplete="off" maxlength="200" required value="">
                <small>Set on the server as <code>FARM_INSTALL_KEY</code>.</small>
            </label>
        <?php endif; ?>
        <h2>First administrator</h2>
        <div class="form-row">
            <label class="field">Username
                <input name="admin_username" value="<?= FarmPage::escape($values['admin_username']) ?>" required maxlength="120" autocapitalize="none" spellcheck="false"<?= FarmPage::invalid($errorField === 'admin_username', $errorField === 'admin_username') ?>>
                <small>Letters, numbers, dots, dashes, underscores and @.</small>
            </label>
            <label class="field">Display name
                <input name="admin_name" value="<?= FarmPage::escape($values['admin_name']) ?>" maxlength="120" autocomplete="off">
            </label>
        </div>
        <label class="field">Email address
            <input name="admin_email" type="email" value="<?= FarmPage::escape($values['admin_email']) ?>" required maxlength="190" autocomplete="off"<?= FarmPage::invalid($errorField === 'admin_email', $errorField === 'admin_email') ?>>
            <small>Used for password resets and email two-step sign-in.</small>
        </label>
        <div class="form-row">
            <label class="field">Admin password
                <input id="install-admin-password" name="admin_password" type="password" autocomplete="new-password" required minlength="8" maxlength="200"<?= FarmPage::invalid($errorField === 'admin_password', $errorField === 'admin_password') ?>>
            </label>
            <label class="field">Confirm admin password
                <input id="install-admin-password-confirm" name="admin_password_confirm" type="password" autocomplete="new-password" required minlength="8" maxlength="200"<?= FarmPage::invalid($errorField === 'admin_password_confirm', $errorField === 'admin_password_confirm') ?>>
            </label>
        </div>
        <label class="checkbox-field show-password">
            <input type="checkbox" data-show-password aria-controls="install-db-password install-admin-password install-admin-password-confirm">
            <span>Show passwords</span>
        </label>
        <p class="hint">Use at least 8 characters for the administrator password.</p>
        <div class="actions">
            <button type="submit" class="btn"<?= $criticalOk ? '' : ' disabled' ?>>Install app</button>
        </div>
    </form>
</section>
<?php
FarmPage::requirementsBox($requirements, true);
FarmPage::end();
