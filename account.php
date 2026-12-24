<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/FarmRuntime.php';
require_once __DIR__ . '/lib/FarmPage.php';

$config = FarmRuntime::loadConfig();
$base = FarmRuntime::baseUrl($config);
FarmRuntime::requireInstalled('install');
[$store, $accounts, $access, $pdo] = FarmRuntime::openApp($config);
$user = FarmRuntime::requireLogin($access);
$account = $accounts->userByUsername((string) $user['username']);
$isManager = ($user['role'] ?? '') === 'manager';
$isDemo = ($user['role'] ?? '') === 'demo';
$error = '';
$badProfileName = false;
$badProfileEmail = false;
$badCurrentPassword = false;
$badNewPassword = false;
$badConfirmPassword = false;
$badTwoFactor = false;
$badBackground = false;
$ip = FarmRuntime::clientIp();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if ($isDemo) {
        $error = 'The demo account is read-only.';
        http_response_code(403);
    } elseif (!FarmPage::verifyCsrf()) {
        $error = 'The form expired. Reload the page and try again.';
        http_response_code(400);
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $errorStatus = 400;
        try {
            if ($action === 'login_background' || $action === 'login_background_remove') {
                if (!$isManager) {
                    $errorStatus = 403;
                    throw new RuntimeException('Only a manager can change the login page background.');
                }
                if ($action === 'login_background_remove') {
                    $store->clearLoginBackground();
                    $store->audit((string) $user['username'], 'login_background_removed', 'Removed the login page background', 0, $ip);
                    FarmRuntime::flash('ok', 'The login page background was removed.');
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
                        FarmRuntime::flash('ok', 'The login page preview and overlay were saved.');
                    } else {
                        $savedName = $store->uploadLoginBackground($file, $position, $overlay);
                        $store->audit(
                            (string) $user['username'],
                            'login_background_changed',
                            'Changed the login page background: ' . $savedName,
                            0,
                            $ip
                        );
                        FarmRuntime::flash('ok', 'The login page background was saved.');
                    }
                }
                header('Location: ' . $base . 'account', true, 303);
                exit;
            }
            if ($account === null) {
                throw new RuntimeException('This account is set in config.php, not in the users table. Add it in the database to change these settings.');
            }
            if ($action === 'profile') {
                $accounts->updateProfile(
                    (int) $account['id'],
                    (string) ($_POST['name'] ?? ''),
                    (string) ($_POST['email'] ?? '')
                );
                $store->audit((string) $user['username'], 'profile_changed', 'Changed own profile', 0, $ip);
                FarmRuntime::flash('ok', 'Your profile was saved.');
                header('Location: ' . $base . 'account', true, 303);
                exit;
            }
            if ($action === 'password') {
                $currentPassword = (string) ($_POST['current_password'] ?? '');
                $newPassword = (string) ($_POST['new_password'] ?? '');
                $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
                if ($newPassword !== $confirmPassword) {
                    throw new InvalidArgumentException('The two new passwords do not match.');
                }
                $accounts->changePassword((int) $account['id'], $currentPassword, $newPassword);
                $store->revokeSession((string) $user['username'], 0, $access->sessionKey());
                $store->audit((string) $user['username'], 'password_changed', 'Changed own password', 0, $ip);
                FarmRuntime::flash('ok', 'Your password was changed. Other sessions were signed out.');
                header('Location: ' . $base . 'account', true, 303);
                exit;
            }
            if ($action === 'two_factor') {
                $enabled = isset($_POST['two_factor']) && (string) $_POST['two_factor'] === '1';
                if ($enabled && trim((string) $account['email']) === '') {
                    throw new InvalidArgumentException('Add an email address before you turn on email two-step sign-in.');
                }
                $accounts->setTwoFactor((int) $account['id'], $enabled);
                $store->audit(
                    (string) $user['username'],
                    'two_factor_changed',
                    $enabled ? 'Turned on email two-step sign-in' : 'Turned off email two-step sign-in',
                    0,
                    $ip
                );
                FarmRuntime::flash('ok', $enabled
                    ? 'Email two-step sign-in is on. We will email you a 6-digit code when you sign in.'
                    : 'Email two-step sign-in is off.');
                header('Location: ' . $base . 'account', true, 303);
                exit;
            }
            throw new RuntimeException('Unknown settings action.');
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
            http_response_code($errorStatus);
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'login_background' || $action === 'login_background_remove') {
                $badBackground = $isManager;
            } elseif ($action === 'two_factor') {
                $badTwoFactor = true;
            } elseif ($action === 'password') {
                if (str_contains($error, 'do not match')) {
                    $badConfirmPassword = true;
                } elseif (str_contains(strtolower($error), 'current password')) {
                    $badCurrentPassword = true;
                } else {
                    $badNewPassword = true;
                }
            } elseif ($action === 'profile') {
                if (str_contains(strtolower($error), 'email')) {
                    $badProfileEmail = true;
                } else {
                    $badProfileName = true;
                }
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

FarmPage::begin('Settings', $user, ['base' => $base]);
if ($error !== '') {
    FarmPage::alert('error', $error, 'form-error');
}
?>
<section class="page-card" aria-labelledby="settings-title">
    <h1 id="settings-title">Account settings</h1>
    <p class="hint">Signed in as <strong><?= FarmPage::escape($user['name']) ?></strong>
        (<?= FarmPage::escape($user['username']) ?>) · <?= FarmPage::escape($user['role']) ?> ·
        <?= FarmPage::escape(FarmAccounts::farmsLabel($account['farms'] ?? $user['farms'])) ?></p>
</section>

<?php if ($account === null): ?>
    <section class="page-card">
        <?php FarmPage::alert('warn', 'This account is set in config.php. Add the account to the users table to change these settings.'); ?>
        <p><a href="<?= $base ?>">Back to the map</a></p>
    </section>
<?php endif; ?>

<?php if ($isDemo): ?>
    <section class="page-card">
        <?php FarmPage::alert('info', 'The demo account is read-only. You can view the map and data, but you cannot change account settings.'); ?>
        <p><a href="<?= $base ?>">Back to the map</a></p>
    </section>
<?php endif; ?>

<?php if (!$isDemo && $isManager): ?>
    <section class="page-card" aria-labelledby="login-background-title">
        <h2 id="login-background-title">Login page background</h2>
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
<?php endif; ?>

<?php if (!$isDemo && $account !== null): ?>
    <section class="page-card" aria-labelledby="profile-title">
        <h2 id="profile-title">Profile</h2>
        <form method="post" action="<?= $base ?>account" class="stack">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="action" value="profile">
            <label class="field">Username
                <input value="<?= FarmPage::escape($account['username']) ?>" readonly>
                <small>A manager can create a new account if you need a new username.</small>
            </label>
            <label class="field">Display name
                <input name="name" value="<?= FarmPage::escape($account['name']) ?>" required maxlength="120" autocomplete="name"<?= FarmPage::invalid($badProfileName, true) ?>>
            </label>
            <label class="field">Email address
                <input name="email" type="email" value="<?= FarmPage::escape($account['email']) ?>" required maxlength="190" autocomplete="email"<?= FarmPage::invalid($badProfileEmail, $badProfileEmail) ?>>
                <small>Used for password reset links and email sign-in codes.</small>
            </label>
            <div class="actions">
                <button type="submit" class="btn">Save profile</button>
            </div>
        </form>
    </section>

    <section class="page-card" aria-labelledby="password-title">
        <h2 id="password-title">Change password</h2>
        <form method="post" action="<?= $base ?>account" class="stack">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="action" value="password">
            <label class="field">Current password
                <input id="account-current-password" name="current_password" type="password" autocomplete="current-password" required maxlength="200"<?= FarmPage::invalid($badCurrentPassword, true) ?>>
            </label>
            <div class="form-row">
                <label class="field">New password
                    <input id="account-new-password" name="new_password" type="password" autocomplete="new-password" required minlength="8" maxlength="200"<?= FarmPage::invalid($badNewPassword, true) ?>>
                </label>
                <label class="field">Confirm new password
                    <input id="account-confirm-password" name="confirm_password" type="password" autocomplete="new-password" required minlength="8" maxlength="200"<?= FarmPage::invalid($badConfirmPassword, $badConfirmPassword) ?>>
                </label>
            </div>
            <label class="checkbox-field show-password">
                <input type="checkbox" data-show-password aria-controls="account-current-password account-new-password account-confirm-password">
                <span>Show passwords</span>
            </label>
            <p class="hint">Use at least 8 characters. Changing your password signs out your other sessions.</p>
            <div class="actions">
                <button type="submit" class="btn">Change password</button>
            </div>
        </form>
    </section>

    <section class="page-card" aria-labelledby="two-factor-title">
        <h2 id="two-factor-title">Email two-step sign-in</h2>
        <p>When this is on, you enter your password first. Then we email a 6-digit code to
            <strong><?= FarmPage::escape($account['email']) ?></strong> and you enter the code to finish signing in.</p>
        <?php if ($account['email'] === ''): ?>
            <?php FarmPage::alert('warn', 'Add an email address in your profile first.'); ?>
        <?php endif; ?>
        <form method="post" action="<?= $base ?>account" class="stack">
            <?= FarmPage::csrfField() ?>
            <input type="hidden" name="action" value="two_factor">
            <input type="hidden" name="two_factor" value="0">
            <label class="checkbox-field">
                <input type="checkbox" name="two_factor" value="1"<?= $account['two_factor'] ? ' checked' : '' ?><?= $account['email'] === '' ? ' disabled' : '' ?><?= FarmPage::invalid($badTwoFactor, true) ?>>
                <span>Require an email code when I sign in</span>
                <small>The server must be able to send email for the code to arrive.</small>
            </label>
            <div class="actions">
                <button type="submit" class="btn">Save two-step sign-in</button>
            </div>
        </form>
    </section>
<?php endif; ?>
<?php FarmPage::end(); ?>
