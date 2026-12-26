<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/FarmRuntime.php';
require_once dirname(__DIR__) . '/lib/FarmPage.php';

$config = FarmRuntime::loadConfig();
FarmRuntime::requireInstalled('install');
[$store, $accounts, $access, $pdo] = FarmRuntime::openApp($config);
$base = FarmRuntime::baseUrl($config);
$background = $store->loginBackground();
$token = trim((string) ($_POST['token'] ?? $_GET['token'] ?? ''));
$error = '';
$status = 200;
$badPassword = false;
$reset = $accounts->findPasswordReset($token);
if ($reset === null) {
    $error = 'This password reset link is not valid or has expired. Ask for a new link.';
    $status = 400;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $reset !== null) {
    if (!FarmPage::verifyCsrf()) {
        $error = 'The form expired. Reload the page and try again.';
        $status = 400;
    } else {
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirm'] ?? '');
        if ($password !== $confirm) {
            $error = 'The two passwords do not match.';
            $badPassword = true;
            $status = 400;
        } else {
            try {
                $result = $accounts->consumePasswordReset($token, $password);
                $store->revokeSession((string) $result['username'], 0, '');
                $store->audit(
                    (string) $result['username'],
                    'password_reset',
                    'Set a new password with an email reset link',
                    0,
                    FarmRuntime::clientIp()
                );
                header('Location: ' . $base . 'login?reset=1', true, 303);
                exit;
            } catch (Throwable $exception) {
                $error = $exception->getMessage();
                $status = 400;
                if ($accounts->findPasswordReset($token) === null) {
                    $reset = null;
                }
            }
        }
    }
}

http_response_code($status);
FarmPage::begin('Set a new password', null, [
    'base' => $base,
    'loginBackground' => (string) ($background['url'] ?? ''),
    'loginBackgroundPosition' => (string) ($background['position'] ?? 'center'),
    'loginBackgroundOverlay' => (string) ($background['overlay'] ?? 'normal'),
]);
?>
<section class="page-card login-card" aria-labelledby="reset-title">
    <img class="login-logo" src="<?= $base ?>assets/logo.svg" alt="AgronomyTas" width="64" height="64">
    <?php if ($error !== ''): ?>
        <?php FarmPage::alert('error', $error, 'form-error'); ?>
    <?php endif; ?>
    <h1 id="reset-title">Set a new password</h1>
    <?php if ($reset === null): ?>
        <p><a href="<?= $base ?>forgot-password">Ask for a new reset link</a></p>
        <p><a href="<?= $base ?>login">Back to sign in</a></p>
    <?php else: ?>
        <p class="hint">Choose a new password for <strong><?= FarmPage::escape($reset['user']['username']) ?></strong>. Use at least 8 characters.</p>
        <form method="post" action="<?= $base ?>reset-password" class="stack">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="token" value="<?= FarmPage::escape($token) ?>">
            <div class="form-row">
                <label class="field">New password
                    <input id="reset-password" name="password" type="password" autocomplete="new-password" required minlength="8" maxlength="200"<?= FarmPage::invalid($badPassword, true) ?>>
                </label>
                <label class="field">Confirm new password
                    <input id="reset-password-confirm" name="password_confirm" type="password" autocomplete="new-password" required minlength="8" maxlength="200"<?= FarmPage::invalid($badPassword) ?>>
                </label>
            </div>
            <label class="checkbox-field show-password">
                <input type="checkbox" data-show-password aria-controls="reset-password reset-password-confirm">
                <span>Show passwords</span>
            </label>
            <div class="actions">
                <button type="submit" class="btn">Set password</button>
                <a href="<?= $base ?>login">Back to sign in</a>
            </div>
        </form>
    <?php endif; ?>
</section>
<?php FarmPage::end(); ?>
