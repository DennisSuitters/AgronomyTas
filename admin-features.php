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
    FarmPage::begin('Features', $user, ['base' => $base]);
    FarmPage::alert('error', 'Only a manager can open the features page.');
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
            FarmRuntime::flash('ok', 'Feature settings saved: ' . implode(', ', $changes) . '.');
        } else {
            FarmRuntime::flash('ok', 'No feature settings changed.');
        }
        header('Location: ' . $base . 'features', true, 303);
        exit;
    }
}

$flags = $accounts->featureFlags();

FarmPage::begin('Features', $user, ['base' => $base]);
if ($error !== '') {
    FarmPage::alert('error', $error);
}
?>
<section class="page-card" aria-labelledby="features-title">
    <h1 id="features-title">Features</h1>
    <p class="hint">Turn features on or off for every user. A disabled feature is hidden in the editor
        and its API routes return a “feature disabled” error.</p>
    <?php if ($error !== ''): ?>
        <?php /* error is shown above */ ?>
    <?php endif; ?>
    <form method="post" action="<?= $base ?>features" class="stack">
        <?= FarmPage::csrfField() ?>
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
<?php FarmPage::end(); ?>
