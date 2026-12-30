<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/FarmRuntime.php';
require_once dirname(__DIR__) . '/lib/FarmPage.php';
require_once dirname(__DIR__) . '/lib/FarmUpdater.php';

$config = FarmRuntime::loadConfig();
$base = FarmRuntime::baseUrl($config);
FarmRuntime::requireInstalled('install');
[$store, $accounts, $access, $pdo] = FarmRuntime::openApp($config);
$user = FarmRuntime::requireLogin($access);
$account = $accounts->userByUsername((string) $user['username']);
$isManager = ($user['role'] ?? '') === 'manager';
$isDemo = ($user['role'] ?? '') === 'demo';
$updater = new FarmUpdater(
    null,
    FarmUpdater::REPOSITORY,
    (string) ($config['update_public_key'] ?? '')
);
$updateCheck = is_array($_SESSION['farm_update_check'] ?? null) ? $_SESSION['farm_update_check'] : null;
if ($updateCheck !== null && (string) ($updateCheck['current'] ?? '') !== $updater->currentVersion()) {
    $updateCheck = null;
}
$error = '';
$errorSection = '';
$badBackground = false;
$ip = FarmRuntime::clientIp();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $preferenceForm = (string) ($_POST['preference_form'] ?? '');
    $postSection = '';
    if ($preferenceForm === 'weather' && $isManager) {
        $postSection = 'weather';
    } elseif ($preferenceForm === 'sensors' && $isManager) {
        $postSection = 'sensors';
    } elseif (($preferenceForm === 'features' || ($action === '' && isset($_POST['features']))) && $isManager) {
        $postSection = 'features';
    } elseif ($action === 'theme') {
        $postSection = 'theme';
    } elseif (($action === 'login_background' || $action === 'login_background_remove') && $isManager) {
        $postSection = 'login-background';
    } elseif (in_array($action, ['update_check', 'update_upload', 'update_latest'], true) && $isManager) {
        $postSection = 'updates';
    }
    if (!FarmPage::verifyCsrf()) {
        $error = 'The form expired. Reload the page and try again.';
        $errorSection = $postSection;
        http_response_code(400);
    } elseif ($isDemo && $action !== 'theme') {
        $error = 'The demo account is read-only.';
        $errorSection = $postSection;
        http_response_code(403);
    } else {
        $errorStatus = 400;
        try {
            if ($preferenceForm !== '' || ($action === '' && isset($_POST['features']))) {
                if (!$isManager) {
                    $errorStatus = 403;
                    throw new RuntimeException('Only a manager can change site settings.');
                }
                if ($preferenceForm === 'sensors') {
                    $sensorAction = (string) ($_POST['sensor_action'] ?? 'save');
                    try {
                        if ($sensorAction === 'run') {
                            if (empty($_POST['enabled'])) {
                                throw new FarmStoreError(400, 'Turn on scheduled sensor import before running it.');
                            }
                            $store->saveSensorSourceSettings($_POST);
                            $result = $store->importSensorSource(true);
                            if (empty($result['ok'])) {
                                $detail = trim(implode(' ', is_array($result['errors'] ?? null) ? $result['errors'] : []));
                                throw new FarmStoreError(502, 'Sensor import failed: ' . ($detail !== '' ? $detail : (string) ($result['message'] ?? 'Unknown error.')));
                            }
                            FarmRuntime::flash('ok', (string) ($result['message'] ?? 'Sensor import finished.'), 'sensors');
                        } else {
                            $store->saveSensorSourceSettings($_POST);
                            FarmRuntime::flash('ok', 'Sensor import settings saved.', 'sensors');
                        }
                    } catch (Throwable $failure) {
                        FarmRuntime::flash('error', $failure->getMessage(), 'sensors');
                    }
                    header('Location: ' . $base . 'account#sensors-title', true, 303);
                    exit;
                }
                if ($preferenceForm === 'weather') {
                    $weatherAction = (string) ($_POST['weather_action'] ?? '');
                    $audit = static function (string $message) use ($store, $user, $ip): void {
                        $store->audit((string) $user['username'], 'preference_update', $message, 0, $ip);
                    };
                    try {
                        if ($weatherAction === 'provider') {
                            $provider = (string) ($_POST['provider'] ?? 'forecast');
                            $store->setWeatherProvider($provider);
                            $audit('Weather source: ' . ($provider === 'onecall' ? 'One Call 3.0' : '5-day forecast'));
                            FarmRuntime::flash('ok', $provider === 'onecall'
                                ? 'Forecast source set to One Call 3.0.'
                                : 'Forecast source set to 5-day forecast.', 'weather');
                        } elseif ($weatherAction === 'save-key') {
                            $key = trim((string) ($_POST['api_key'] ?? ''));
                            if ($key === '') {
                                throw new FarmStoreError(400, 'Paste an OpenWeatherMap API key.');
                            }
                            $settings = $store->setWeatherApiKey($key);
                            $warning = trim((string) ($settings['warning'] ?? ''));
                            $audit('Weather API key saved');
                            FarmRuntime::flash(
                                $warning !== '' ? 'error' : 'ok',
                                $warning !== '' ? $warning : 'Weather API key saved.',
                                'weather'
                            );
                        } elseif ($weatherAction === 'test-key') {
                            $key = trim((string) ($_POST['api_key'] ?? ''));
                            try {
                                $result = $store->testWeatherKey($key);
                            } catch (Throwable $failure) {
                                $store->recordWeatherKeyTest(false, $failure->getMessage());
                                throw $failure;
                            }
                            $store->recordWeatherKeyTest(true, (string) ($result['message'] ?? ''));
                            FarmRuntime::flash('ok', (string) ($result['message'] ?? 'OpenWeatherMap accepted the key.'), 'weather');
                        } elseif ($weatherAction === 'clear-key') {
                            $settings = $store->setWeatherApiKey('');
                            $audit('Weather API key cleared');
                            FarmRuntime::flash('ok', !empty($settings['configured'])
                                ? 'Saved key cleared. The config key is still in use.'
                                : 'Weather key cleared.', 'weather');
                        } elseif ($weatherAction === 'save-location') {
                            $location = trim((string) ($_POST['location'] ?? ''));
                            if ($location === '') {
                                throw new FarmStoreError(400, 'Enter a town, postcode or lat,lng coordinates.');
                            }
                            $store->setWeatherLocation($location);
                            $audit('Weather location saved');
                            FarmRuntime::flash('ok', 'Weather location saved.', 'weather');
                        } elseif ($weatherAction === 'clear-location') {
                            $store->setWeatherLocation('');
                            $audit('Weather location cleared');
                            FarmRuntime::flash('ok', 'Weather now uses the farm centre.', 'weather');
                        } else {
                            throw new FarmStoreError(400, 'Choose a weather action.');
                        }
                    } catch (Throwable $failure) {
                        FarmRuntime::flash('error', $failure->getMessage(), 'weather');
                    }
                } else {
                    $before = $accounts->featureMap();
                    $changes = [];
                    foreach (array_keys(FarmAccounts::FEATURES) as $key) {
                        $enabled = isset($_POST['features'][$key]) && (string) $_POST['features'][$key] === '1';
                        if (($before[$key] ?? true) !== $enabled) {
                            $accounts->setFeatureEnabled($key, $enabled);
                            $changes[] = FarmAccounts::featureLabel($key) . ($enabled ? ' on' : ' off');
                        }
                    }
                    if ($changes !== []) {
                        $store->audit(
                            (string) $user['username'],
                            'feature_update',
                            'Feature flags: ' . implode(', ', $changes),
                            0,
                            $ip
                        );
                        FarmRuntime::flash('ok', 'Settings saved: ' . implode(', ', $changes) . '.', 'features');
                    } else {
                        FarmRuntime::flash('ok', 'No settings changed.', 'features');
                    }
                }
                $anchor = $preferenceForm === 'weather' ? 'weather-title' : ($preferenceForm === 'sensors' ? 'sensors-title' : 'features-title');
                header('Location: ' . $base . 'account#' . $anchor, true, 303);
                exit;
            }
            if ($action === 'theme') {
                $theme = strtolower(trim((string) ($_POST['theme'] ?? '')));
                if (!in_array($theme, ['light', 'dark', 'hc'], true)) {
                    throw new InvalidArgumentException('Choose Light, Dark or High contrast.');
                }
                $access->setUserTheme((string) $user['username'], $theme);
                $store->audit((string) $user['username'], 'theme_changed', 'Changed theme: ' . $theme, 0, $ip);
                FarmRuntime::flash('ok', 'Theme saved.', 'theme');
                header('Location: ' . $base . 'account#theme-title', true, 303);
                exit;
            }
            if ($action === 'login_background' || $action === 'login_background_remove') {
                if (!$isManager) {
                    $errorStatus = 403;
                    throw new RuntimeException('Only a manager can change the login page background.');
                }
                if ($action === 'login_background_remove') {
                    $store->clearLoginBackground();
                    $store->audit((string) $user['username'], 'login_background_removed', 'Removed the login page background', 0, $ip);
                    FarmRuntime::flash('ok', 'The login page background was removed.', 'login-background');
                } else {
                    $position = trim((string) ($_POST['position'] ?? 'center'));
                    $overlay = trim((string) ($_POST['overlay'] ?? 'normal'));
                    $file = $_FILES['background'] ?? null;
                    $hasBackground = $store->loginBackground() !== null;
                    $noNewFile = !is_array($file)
                        || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE;
                    if ($noNewFile && !$hasBackground) {
                        throw new RuntimeException('Choose an image file.');
                    }
                    if ($noNewFile && $hasBackground) {
                        $savedName = $store->updateLoginBackgroundView($position, $overlay);
                        $store->audit(
                            (string) $user['username'],
                            'login_background_changed',
                            'Changed the login page focal point or overlay',
                            0,
                            $ip
                        );
                        FarmRuntime::flash('ok', 'The login page preview and overlay were saved.', 'login-background');
                    } else {
                        $savedName = $store->uploadLoginBackground($file, $position, $overlay);
                        $store->audit(
                            (string) $user['username'],
                            'login_background_changed',
                            'Changed the login page background: ' . $savedName,
                            0,
                            $ip
                        );
                        FarmRuntime::flash('ok', 'The login page background was saved.', 'login-background');
                    }
                }
                header('Location: ' . $base . 'account#login-background-title', true, 303);
                exit;
            }
            if (in_array($action, ['update_check', 'update_upload', 'update_latest'], true)) {
                if (!$isManager) {
                    $errorStatus = 403;
                    throw new RuntimeException('Only a manager can update the app.');
                }
                if ($action === 'update_check') {
                    $result = $updater->check();
                    $_SESSION['farm_update_check'] = $result;
                    FarmRuntime::flash(
                        'ok',
                        !empty($result['update_available'])
                            ? 'Update available: v' . $result['latest'] . ' (installed v' . $result['current'] . '). Download the release from GitHub, then upload the archive below.'
                            : 'This copy is up to date: v' . $result['current'] . '.',
                        'updates'
                    );
                    header('Location: ' . $base . 'account#updates', true, 303);
                    exit;
                }
                $result = $action === 'update_latest'
                    ? $updater->installLatest()
                    : $updater->installUpload(is_array($_FILES['package'] ?? null) ? $_FILES['package'] : []);
                unset($_SESSION['farm_update_check']);
                $from = (string) ($result['from'] ?? '');
                $to = (string) ($result['to'] ?? '');
                $store->audit(
                    (string) $user['username'],
                    'app_update',
                    'Updated the app from v' . ($from !== '' ? $from : 'unknown') . ' to v' . $to
                        . ($action === 'update_latest' ? ' (downloaded)' : ' (uploaded)'),
                    0,
                    $ip
                );
                FarmRuntime::flash('ok', 'Updated from v' . ($from !== '' ? $from : 'unknown') . ' to v' . $to . '. The update archive was removed.', 'updates');
                header('Location: ' . $base . 'account#updates', true, 303);
                exit;
            }
            throw new RuntimeException('Unknown settings action.');
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
            $errorSection = $postSection;
            http_response_code($errorStatus);
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'login_background' || $action === 'login_background_remove') {
                $badBackground = $isManager;
            }
        }
    }
}

if ($account !== null) {
    $account = $accounts->userByUsername((string) $user['username']) ?? $account;
}
$background = $store->loginBackground();
$bgUrl = (string) ($background['url'] ?? '');
$bgPosition = (string) ($background['position'] ?? 'center');
$bgOverlay = (string) ($background['overlay'] ?? 'normal');
$overlayAlpha = match ($bgOverlay) { 'light' => '.25', 'strong' => '.70', default => '.48' };
$themeValue = FarmAccounts::normalizeTheme($user['theme'] ?? 'light');
$flags = $isManager ? $accounts->featureFlags() : [];
$weather = $isManager ? $store->weatherSettings() : null;
$weatherState = $weather === null ? '' : ($weather['configured']
    ? ($weather['source'] === 'config' ? 'Config key' : 'Saved key')
    : 'No key');
$weatherMode = ($weather['mode'] ?? 'forecast') === 'onecall' ? 'onecall' : 'forecast';
$weatherTest = $weather['last_test'] ?? null;
$weatherTestTime = $weatherTest ? gmdate('Y-m-d H:i', (int) strtotime($weatherTest['at'])) . ' UTC' : '';
$sensorSource = $isManager ? $store->sensorSourceSettings() : [];

$renderSectionMessages = static function (string $section) use ($error, $errorSection): void {
    FarmPage::sectionFlashes($section);
    if ($error !== '' && $errorSection === $section) {
        FarmPage::alert('error', $error, 'form-error');
    }
};
FarmPage::begin('Settings', $user, ['base' => $base]);
if ($error !== '' && $errorSection === '') {
    FarmPage::alert('error', $error, 'form-error');
}
?>
<section class="page-card" aria-labelledby="settings-title">
    <h1 id="settings-title">Settings</h1>
    <p class="hint">Choose the app theme. A manager can change your account details on the Users page. Signed in as
        <strong><?= FarmPage::escape($user['name']) ?></strong>
        (<?= FarmPage::escape($user['username']) ?>) · <?= FarmPage::escape($user['role']) ?> ·
        <?= FarmPage::escape(FarmAccounts::farmsLabel($account['farms'] ?? $user['farms'])) ?></p>
</section>

<?php if ($account === null): ?>
    <section class="page-card">
        <?php FarmPage::alert('warn', 'This account is set in core/config.php. Ask the site owner to change its name, email or password.'); ?>
        <p><a href="<?= $base ?>">Back to the map</a></p>
    </section>
<?php endif; ?>

<?php if ($isDemo): ?>
    <section class="page-card">
        <?php FarmPage::alert('info', 'The demo account is read-only. You can view the map and data and change the theme. Other changes are blocked.'); ?>
        <p><a href="<?= $base ?>">Back to the map</a></p>
    </section>
<?php endif; ?>

<section class="page-card" aria-labelledby="theme-title">
    <h2 id="theme-title">Theme</h2>
    <?php $renderSectionMessages('theme'); ?>
    <p class="hint">Choose how the app looks. Your choice is saved on your user account.</p>
    <form method="post" action="<?= $base ?>account" class="stack">
        <?= FarmPage::csrfField() ?>
        <input type="hidden" name="action" value="theme">
        <label class="field">Theme
            <select name="theme">
                <option value="light"<?= $themeValue === 'light' ? ' selected' : '' ?>>Light</option>
                <option value="dark"<?= $themeValue === 'dark' ? ' selected' : '' ?>>Dark</option>
                <option value="hc"<?= $themeValue === 'hc' ? ' selected' : '' ?>>High contrast</option>
            </select>
        </label>
        <div class="actions">
            <button type="submit" class="btn">Save theme</button>
        </div>
    </form>
</section>

<?php if ($isManager): ?>
<div class="settings-group" id="site-settings" aria-labelledby="site-settings-title">
    <h2 id="site-settings-title">Site settings</h2>
    <p class="hint">Manager controls for features, weather, the sign-in page and farm tools.</p>
    <section class="page-card" aria-labelledby="features-title">
        <h2 id="features-title">Features</h2>
        <?php $renderSectionMessages('features'); ?>
        <p class="hint">Turn features on or off for every user. A disabled feature is hidden in the editor
            and its API routes return a “feature disabled” error.</p>
        <form method="post" action="<?= $base ?>account" class="stack">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="preference_form" value="features">
            <?php foreach ($flags as $flag): ?>
                <div class="feature-row">
                    <label class="checkbox-field">
                        <input type="checkbox" name="features[<?= FarmPage::escape($flag['key']) ?>]" value="1"<?= $flag['enabled'] ? ' checked' : '' ?>>
                        <span><?= FarmPage::escape($flag['label']) ?>
                            <span class="badge <?= $flag['enabled'] ? 'on' : 'off' ?>"><?= $flag['enabled'] ? 'On' : 'Off' ?></span>
                        </span>
                        <small><?= FarmPage::escape($flag['description']) ?></small>
                    </label>
                </div>
            <?php endforeach; ?>
            <div class="actions">
                <button type="submit" class="btn">Save features</button>
                <a href="<?= $base ?>users">Manage users</a>
            </div>
        </form>
    </section>

    <section class="page-card" id="updates" aria-labelledby="updates-title">
        <h2 id="updates-title">Updates</h2>
        <?php $renderSectionMessages('updates'); ?>
        <p class="hint">Only a manager can check for updates and update the app. Use <strong>Update to latest release</strong> to download and install the latest GitHub release. You can also upload a release archive from GitHub by hand. No key or other setting is needed. The app uses the files in <code>dist/</code> from the archive to update this copy, keeps <code>core/config.local.php</code>, uploads and backups, and removes the archive from the <code>updates/</code> folder.</p>
        <p><strong>Installed version:</strong> v<?= FarmPage::escape($updater->currentVersion()) ?></p>
        <?php if ($updateCheck !== null): ?>
        <p role="status"><strong>GitHub check:</strong> latest release v<?= FarmPage::escape((string) ($updateCheck['latest'] ?? '')) ?> ·
            <?= !empty($updateCheck['update_available']) ? 'Update available.' : 'This copy is up to date.' ?>
            <a href="<?= FarmPage::escape((string) ($updateCheck['url'] ?? $updater->releasesUrl())) ?>" target="_blank" rel="noopener noreferrer">Open release on GitHub</a></p>
        <?php endif; ?>
        <form method="post" action="<?= $base ?>account" class="stack">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="action" value="update_check">
            <div class="actions">
                <button type="submit" class="btn">Check GitHub for updates</button>
                <a href="<?= FarmPage::escape($updater->releasesUrl()) ?>" target="_blank" rel="noopener noreferrer">Releases on GitHub</a>
            </div>
        </form>
        <form method="post" action="<?= $base ?>account" class="stack" data-confirm="Download and install the latest release? The app files will be replaced. A backup of the replaced files is kept in updates/.">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="action" value="update_latest">
            <?php $upToDate = $updateCheck !== null && empty($updateCheck['update_available']); ?>
            <div class="actions">
                <button type="submit" class="btn"<?= $upToDate ? ' disabled' : '' ?>>Update to latest release</button>
                <?php if ($upToDate): ?><span class="hint">This copy is up to date.</span><?php endif; ?>
            </div>
        </form>
        <p class="hint">Or upload a release archive by hand:</p>
        <form method="post" action="<?= $base ?>account" enctype="multipart/form-data" class="stack">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="action" value="update_upload">
            <label class="field">Release archive (.zip)
                <input name="package" type="file" accept=".zip,application/zip" required>
                <small>Upload the full ZIP from GitHub. The app keeps <code>core/config.local.php</code>, uploads, backups and the <code>updates/</code> folder.</small>
            </label>
            <div class="actions">
                <button type="submit" class="btn">Upload and update</button>
            </div>
        </form>
    </section>

    <section class="page-card" aria-labelledby="weather-title">
        <h2 id="weather-title">Weather API key</h2>
        <?php $renderSectionMessages('weather'); ?>
        <p class="hint">The forecast shows in the widget on the map. The saved key and forecast source apply to every farm, so the widget shows on all farm locations. Each farm has its own weather location. The key is saved on the server and is never shown again. You can also set the key in core/config.php or the environment.</p>
        <p><strong>Status:</strong> <?= FarmPage::escape($weatherState) ?> ·
            OpenWeatherMap <?= $weatherMode === 'onecall' ? 'One Call 3.0' : '5-day forecast' ?> ·
            <?= FarmPage::escape($weather['location'] ? 'Location: ' . $weather['location']['label'] : 'Location: farm centre') ?></p>
        <?php if ($weatherTest): ?>
        <p data-weather-last-test><strong>Last key test:</strong> <?= $weatherTestTime ?> ·
            <?= $weatherTest['ok'] ? 'Accepted' : 'Failed' ?><?= $weatherTest['message'] !== '' ? ' · ' . FarmPage::escape($weatherTest['message']) : '' ?></p>
        <?php endif; ?>
        <form method="post" action="<?= $base ?>account" class="stack">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="preference_form" value="weather">
            <input type="hidden" name="weather_action" value="provider">
            <label class="field">Forecast source
                <select name="provider">
                    <option value="forecast"<?= $weatherMode === 'forecast' ? ' selected' : '' ?>>5-day forecast (5-day key)</option>
                    <option value="onecall"<?= $weatherMode === 'onecall' ? ' selected' : '' ?>>One Call 3.0 (One Call key, 8 days)</option>
                </select>
            </label>
            <p class="hint">A 5-day key fails One Call 3.0. Use a One Call key for One Call 3.0.</p>
            <div class="actions">
                <button type="submit" class="btn">Save source</button>
            </div>
        </form>
        <form method="post" action="<?= $base ?>account" class="stack" data-confirm="Clear the weather key for every farm?" data-confirm-action="clear-key">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="preference_form" value="weather">
            <label class="field">OpenWeatherMap API key
                <input name="api_key" type="password" maxlength="100" autocomplete="off" placeholder="Paste your API key">
            </label>
            <div class="actions">
                <button type="submit" class="btn" name="weather_action" value="save-key">Save API key</button>
                <button type="submit" class="btn" name="weather_action" value="test-key">Test key</button>
                <button type="submit" class="btn" name="weather_action" value="clear-key">Clear saved key</button>
            </div>
        </form>
        <form method="post" action="<?= $base ?>account" class="stack">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="preference_form" value="weather">
            <label class="field">Weather location for <?= FarmPage::escape($store->farmName()) ?>
                <input name="location" maxlength="120" autocomplete="off" placeholder="Town, postcode or lat,lng" value="<?= FarmPage::escape($weather['location']['label'] ?? '') ?>">
            </label>
            <div class="actions">
                <button type="submit" class="btn" name="weather_action" value="save-location">Save location</button>
                <button type="submit" class="btn" name="weather_action" value="clear-location" formnovalidate>Use farm centre</button>
            </div>
        </form>
    </section>

    <section class="page-card" aria-labelledby="sensors-title">
        <h2 id="sensors-title">Scheduled sensor import</h2>
        <?php $renderSectionMessages('sensors'); ?>
        <p class="hint">Pull live readings from a public sensor source on a schedule. Run <code>php bin/sync-sensors.php</code> from cron; each farm imports only when its interval has passed. Imported devices get a stable device ID and repeat readings are skipped. <strong>Run import now</strong> saves the form and runs only when <strong>Run scheduled sensor import</strong> is checked.</p>
        <p><strong>Last run:</strong>
            <?= $sensorSource['last_run_at'] ? FarmPage::escape(gmdate('Y-m-d H:i', (int) strtotime($sensorSource['last_run_at'] . ' UTC')) . ' UTC') : 'Never' ?>
            <?= $sensorSource['last_status'] !== '' ? ' · ' . FarmPage::escape($sensorSource['last_status']) : '' ?>
            <?= $sensorSource['last_message'] !== '' ? ' · ' . FarmPage::escape($sensorSource['last_message']) : '' ?></p>
        <form method="post" action="<?= $base ?>account" class="stack">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="preference_form" value="sensors">
            <label class="checkbox-field">
                <input type="checkbox" name="enabled" value="1"<?= !empty($sensorSource['enabled']) ? ' checked' : '' ?>>
                <span>Run scheduled sensor import</span>
            </label>
            <label class="field">Source
                <select name="provider">
                    <option value="sensor-community"<?= ($sensorSource['provider'] ?? '') === 'sensor-community' ? ' selected' : '' ?>>Sensor.Community (country feed)</option>
                    <option value="open-meteo"<?= ($sensorSource['provider'] ?? '') === 'open-meteo' ? ' selected' : '' ?>>Open-Meteo air quality (lat, lng)</option>
                </select>
            </label>
            <label class="field">Country code (Sensor.Community)
                <input name="country" maxlength="2" value="<?= FarmPage::escape((string) ($sensorSource['country'] ?? 'DE')) ?>">
            </label>
            <label class="field">Sensor limit (Sensor.Community)
                <input name="limit" type="number" min="1" max="20" value="<?= (int) ($sensorSource['limit'] ?? 3) ?>">
            </label>
            <label class="field">Latitude (Open-Meteo)
                <input name="lat" type="number" step="any" value="<?= $sensorSource['lat'] !== null ? FarmPage::escape((string) $sensorSource['lat']) : '' ?>">
            </label>
            <label class="field">Longitude (Open-Meteo)
                <input name="lng" type="number" step="any" value="<?= $sensorSource['lng'] !== null ? FarmPage::escape((string) $sensorSource['lng']) : '' ?>">
            </label>
            <label class="field">Interval (minutes)
                <input name="interval_minutes" type="number" min="15" max="1440" value="<?= (int) ($sensorSource['interval_minutes'] ?? 60) ?>">
            </label>
            <div class="actions">
                <button type="submit" class="btn" name="sensor_action" value="save">Save sensor import</button>
                <button type="submit" class="btn" name="sensor_action" value="run" formnovalidate>Run import now</button>
            </div>
        </form>
    </section>

    <section class="page-card" aria-labelledby="login-background-title">
        <h2 id="login-background-title">Login page background</h2>
        <?php $renderSectionMessages('login-background'); ?>
        <p>Add a photo or image behind the sign-in form. Visitors see it on the login page before they sign in.</p>
        <div class="login-bg-stage" id="login-bg-stage" style="--preview-overlay: <?= $overlayAlpha ?>"<?= $background === null ? ' hidden' : '' ?>>
            <img id="login-bg-image" src="<?= FarmPage::escape($bgUrl) ?>"
                 style="object-position: <?= FarmPage::escape($bgPosition) ?>"<?= $background === null ? ' alt=""' : ' alt="Current login page background"' ?>>
            <span class="login-bg-sample">Sign in</span>
        </div>
        <p class="hint" id="login-bg-preview-hint">Preview of the sign-in page crop and dark overlay.</p>
        <?php if ($background !== null): ?>
            <p class="hint">Current file: <?= FarmPage::escape((string) ($background['name'] ?: $background['file'])) ?></p>
            <form method="post" action="<?= $base ?>account" class="stack">
                <?= FarmPage::csrfField() ?>
                <input type="hidden" name="action" value="login_background_remove">
                <div class="actions">
                    <button type="submit" class="btn secondary">Remove background</button>
                </div>
            </form>
        <?php else: ?>
            <p class="hint">No background image is set. The login page uses the plain page colour.</p>
        <?php endif; ?>
        <form method="post" action="<?= $base ?>account" enctype="multipart/form-data" class="stack">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="action" value="login_background">
            <label class="field"><?= $background !== null ? 'Replace image (optional)' : 'Image file' ?>
                <input id="login-bg-file" name="background" type="file" accept="image/jpeg,image/png,image/webp,image/gif"<?= $background !== null ? '' : ' required' ?><?= FarmPage::invalid($badBackground, true) ?>>
                <small>JPEG, PNG, WebP or GIF, up to 8 MB. The app resizes the image to 2560 by 1680 pixels or less, converts it to JPEG and removes photo metadata.</small>
            </label>
            <label class="field">Focal point
                <select name="position" id="login-bg-position">
                    <?php foreach (FarmStore::LOGIN_BG_POSITIONS as $position): ?>
                        <option value="<?= FarmPage::escape($position) ?>"<?= $bgPosition === $position ? ' selected' : '' ?>><?= FarmPage::escape(ucfirst($position)) ?></option>
                    <?php endforeach; ?>
                </select>
                <small>Choose the part of the photo to keep in view when the screen crops it.</small>
            </label>
            <label class="field">Dark overlay
                <select name="overlay" id="login-bg-overlay">
                    <?php foreach (['light' => 'Light', 'normal' => 'Normal', 'strong' => 'Strong'] as $key => $label): ?>
                        <option value="<?= FarmPage::escape($key) ?>"<?= $bgOverlay === $key ? ' selected' : '' ?>><?= FarmPage::escape($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <small>Makes the sign-in text easier to read over a busy photo.</small>
            </label>
            <div class="actions">
                <button type="submit" class="btn"><?= $background !== null ? 'Save background changes' : 'Upload background' ?></button>
            </div>
        </form>
        <script>
            (function () {
                var forms = document.querySelectorAll('form[data-confirm]');
                forms.forEach(function (form) {
                    form.addEventListener('submit', function (event) {
                        var submitter = event.submitter;
                        var expectedAction = form.getAttribute('data-confirm-action');
                        if (expectedAction && (!submitter || submitter.value !== expectedAction)) return;
                        if (!window.confirm(form.getAttribute('data-confirm') || 'Continue?')) event.preventDefault();
                    });
                });
                var stage = document.getElementById('login-bg-stage');
                var image = document.getElementById('login-bg-image');
                var fileInput = document.getElementById('login-bg-file');
                var position = document.getElementById('login-bg-position');
                var overlay = document.getElementById('login-bg-overlay');
                if (!stage || !image || !position || !overlay) return;
                var alpha = { light: '.25', normal: '.48', strong: '.70' };
                function update() {
                    image.style.objectPosition = position.value;
                    stage.style.setProperty('--preview-overlay', alpha[overlay.value] || '.48');
                }
                position.addEventListener('change', update);
                overlay.addEventListener('change', update);
                fileInput?.addEventListener('change', function () {
                    var file = fileInput.files && fileInput.files[0];
                    if (!file) return;
                    image.src = URL.createObjectURL(file);
                    image.alt = 'Preview of the new login page background';
                    stage.hidden = false;
                    update();
                });
            })();
        </script>
    </section>

    <?php FarmPage::editorMount(
        'preferences',
        'Farm tools',
        'Backup safety, outside-editor alerts, treatment withdrawal rules, API access, security, map data, backup, offline storage, app lock, waiting changes and bin.'
    ); ?>
</div>
<?php endif; ?>
<?php FarmPage::end(); ?>
