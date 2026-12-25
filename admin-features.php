<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/FarmRuntime.php';
require_once __DIR__ . '/lib/FarmPage.php';

$config = FarmRuntime::loadConfig();
FarmRuntime::requireInstalled('install');
[$store, $accounts, $access, $pdo] = FarmRuntime::openApp($config);
$user = FarmRuntime::requireLogin($access);
$base = FarmRuntime::baseUrl($config);

if (($user['role'] ?? '') !== 'manager') {
    http_response_code(403);
    FarmPage::begin('Preferences', $user, ['base' => $base]);
    FarmPage::alert('error', 'Only a manager can open the preferences page.');
    echo '<section class="page-card"><p><a href="' . FarmPage::escape($base) . '">Back to the map</a></p></section>';
    FarmPage::end();
    exit;
}

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!FarmPage::verifyCsrf()) {
        $error = 'The form expired. Reload the page and try again.';
        http_response_code(400);
    } else {
        $form = (string) ($_POST['preference_form'] ?? 'features');
        if ($form === 'weather') {
            $action = (string) ($_POST['weather_action'] ?? '');
            $audit = static function (string $message) use ($store, $user): void {
                $store->audit((string) $user['username'], 'preference_update', $message, 0, FarmRuntime::clientIp());
            };
            try {
                if ($action === 'provider') {
                    $provider = (string) ($_POST['provider'] ?? 'forecast');
                    $store->setWeatherProvider($provider);
                    $audit('Weather source: ' . ($provider === 'onecall' ? 'One Call 3.0' : '5-day forecast'));
                    FarmRuntime::flash('ok', $provider === 'onecall'
                        ? 'Forecast source set to One Call 3.0.'
                        : 'Forecast source set to 5-day forecast.');
                } elseif ($action === 'save-key') {
                    $key = trim((string) ($_POST['api_key'] ?? ''));
                    if ($key === '') {
                        throw new FarmStoreError(400, 'Paste an OpenWeatherMap API key.');
                    }
                    $settings = $store->setWeatherApiKey($key);
                    $warning = trim((string) ($settings['warning'] ?? ''));
                    $audit('Weather API key saved');
                    FarmRuntime::flash(
                        $warning !== '' ? 'error' : 'ok',
                        $warning !== '' ? $warning : 'Weather API key saved.'
                    );
                } elseif ($action === 'test-key') {
                    $key = trim((string) ($_POST['api_key'] ?? ''));
                    try {
                        $result = $store->testWeatherKey($key);
                    } catch (Throwable $failure) {
                        $store->recordWeatherKeyTest(false, $failure->getMessage());
                        throw $failure;
                    }
                    $store->recordWeatherKeyTest(true, (string) ($result['message'] ?? ''));
                    FarmRuntime::flash('ok', (string) ($result['message'] ?? 'OpenWeatherMap accepted the key.'));
                } elseif ($action === 'clear-key') {
                    $settings = $store->setWeatherApiKey('');
                    $audit('Weather API key cleared');
                    FarmRuntime::flash('ok', !empty($settings['configured'])
                        ? 'Saved key cleared. The config key is still in use.'
                        : 'Weather key cleared.');
                } elseif ($action === 'save-location') {
                    $location = trim((string) ($_POST['location'] ?? ''));
                    if ($location === '') {
                        throw new FarmStoreError(400, 'Enter a town, postcode or lat,lng coordinates.');
                    }
                    $store->setWeatherLocation($location);
                    $audit('Weather location saved');
                    FarmRuntime::flash('ok', 'Weather location saved.');
                } elseif ($action === 'clear-location') {
                    $store->setWeatherLocation('');
                    $audit('Weather location cleared');
                    FarmRuntime::flash('ok', 'Weather now uses the farm centre.');
                } else {
                    throw new FarmStoreError(400, 'Choose a weather action.');
                }
                header('Location: ' . $base . 'preferences', true, 303);
                exit;
            } catch (Throwable $failure) {
                FarmRuntime::flash('error', $failure->getMessage());
                header('Location: ' . $base . 'preferences', true, 303);
                exit;
            }
        }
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
                FarmRuntime::clientIp()
            );
            FarmRuntime::flash('ok', 'Preferences saved: ' . implode(', ', $changes) . '.');
        } else {
            FarmRuntime::flash('ok', 'No preferences changed.');
        }
        header('Location: ' . $base . 'preferences', true, 303);
        exit;
    }
}

$flags = $accounts->featureFlags();
$weather = $store->weatherSettings();
$weatherState = $weather['configured']
    ? ($weather['source'] === 'config' ? 'Config key' : 'Saved key')
    : 'No key';
$weatherMode = ($weather['mode'] ?? 'forecast') === 'onecall' ? 'onecall' : 'forecast';
$weatherTest = $weather['last_test'] ?? null;
$weatherTestTime = $weatherTest ? gmdate('Y-m-d H:i', (int) strtotime($weatherTest['at'])) . ' UTC' : '';

FarmPage::begin('Preferences', $user, ['base' => $base]);
if ($error !== '') {
    FarmPage::alert('error', $error);
}
?>
<section class="page-card" aria-labelledby="preferences-title">
    <h1 id="preferences-title">Preferences</h1>
    <p class="hint">Turn features on or off for every user. A disabled feature is hidden in the editor
        and its API routes return a “feature disabled” error.</p>
    <form method="post" action="<?= $base ?>preferences" class="stack">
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
            <button type="submit" class="btn">Save preferences</button>
            <a href="<?= $base ?>users">Manage users</a>
        </div>
    </form>
</section>
<section class="page-card" aria-labelledby="weather-title">
    <h1 id="weather-title">Weather API key</h1>
    <p class="hint">The forecast shows in the widget on the map. The key is saved on the server and is
        never shown again. You can also set the key in config.php or the environment.</p>
    <p><strong>Status:</strong> <?= FarmPage::escape($weatherState) ?> ·
        OpenWeatherMap <?= $weatherMode === 'onecall' ? 'One Call 3.0' : '5-day forecast' ?> ·
        <?= FarmPage::escape($weather['location'] ? 'Location: ' . $weather['location']['label'] : 'Location: farm centre') ?></p>
    <?php if ($weatherTest): ?>
    <p data-weather-last-test><strong>Last key test:</strong> <?= $weatherTestTime ?> ·
        <?= $weatherTest['ok'] ? 'Accepted' : 'Failed' ?><?= $weatherTest['message'] !== '' ? ' · ' . FarmPage::escape($weatherTest['message']) : '' ?></p>
    <?php endif; ?>
    <form method="post" action="<?= $base ?>preferences" class="stack">
        <?= FarmPage::csrfField() ?>
        <input type="hidden" name="preference_form" value="weather">
        <input type="hidden" name="weather_action" value="provider">
        <label>Forecast source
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
    <form method="post" action="<?= $base ?>preferences" class="stack">
        <?= FarmPage::csrfField() ?>
        <input type="hidden" name="preference_form" value="weather">
        <label>OpenWeatherMap API key
            <input name="api_key" type="password" maxlength="100" autocomplete="off" placeholder="Paste your API key">
        </label>
        <div class="actions">
            <button type="submit" class="btn" name="weather_action" value="save-key">Save API key</button>
            <button type="submit" class="btn" name="weather_action" value="test-key">Test key</button>
            <button type="submit" class="btn" name="weather_action" value="clear-key">Clear saved key</button>
        </div>
    </form>
    <form method="post" action="<?= $base ?>preferences" class="stack">
        <?= FarmPage::csrfField() ?>
        <input type="hidden" name="preference_form" value="weather">
        <label>Weather location
            <input name="location" maxlength="120" autocomplete="off" placeholder="Town, postcode or lat,lng" value="<?= FarmPage::escape($weather['location']['label'] ?? '') ?>">
        </label>
        <div class="actions">
            <button type="submit" class="btn" name="weather_action" value="save-location">Save location</button>
            <button type="submit" class="btn" name="weather_action" value="clear-location" formnovalidate>Use farm centre</button>
        </div>
    </form>
</section>
<?php
FarmPage::editorMount(
    'preferences',
    'Farm tools',
    'Backup safety, outside-editor alerts, treatment withdrawal rules, API access, security, map data, backup, offline storage, app lock, waiting changes and bin.'
);
FarmPage::end();
?>
