<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/FarmRuntime.php';
require_once __DIR__ . '/lib/FarmPage.php';

$config = FarmRuntime::loadConfig();
$base = FarmRuntime::baseUrl($config);
$requirements = FarmRuntime::requirements();
$criticalOk = FarmRuntime::criticalOk($requirements);
FarmRuntime::requireInstalled('install');

[$store, $accounts, $access, $pdo] = FarmRuntime::openApp($config);
$mode = $access->mode();

if (isset($_GET['restart'])) {
    $access->cancelTwoFactor();
    header('Location: ' . $base . 'login', true, 303);
    exit;
}

$current = $access->user();
if ($current !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . $base, true, 302);
    exit;
}

$error = '';
$twoFactorStep = $access->hasPendingTwoFactor();
$status = 200;
$info = '';
$usernameValue = '';
$badUsername = false;
$badPassword = false;
$badCode = false;
if (isset($_GET['installed'])) {
    $info = 'Installation finished. Sign in with your new account.';
} elseif (isset($_GET['logged_out'])) {
    $info = 'You signed out.';
} elseif (isset($_GET['reset'])) {
    $info = 'Your password changed. Sign in with the new password.';
} elseif (isset($_GET['expired'])) {
    $info = 'Your session ended. Sign in again.';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $ip = FarmRuntime::clientIp();
    if (!$criticalOk) {
        $error = 'This server does not meet the requirements. Sign-in is off until the missing PHP functions are available.';
        $status = 503;
    } elseif ($mode !== 'login') {
        $error = 'Sign in is not enabled. Set auth.mode to login in config.local.php.';
        $status = 400;
    } elseif (!FarmPage::verifyCsrf()) {
        $error = 'The form expired. Reload the page and try again.';
        $status = 400;
    } elseif (isset($_POST['demo'])) {
        $user = $access->loginDemo();
        if ($user === null) {
            $error = 'The demo account is not available.';
            $status = 403;
        } else {
            $store->registerSession(
                $access->sessionKey(),
                (string) $user['username'],
                (string) $user['name'],
                $ip,
                (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
            );
            $store->audit((string) $user['username'], 'login', 'Signed in with the read-only demo account', 0, $ip);
            header('Location: ' . $base, true, 303);
            exit;
        }
    } elseif (isset($_POST['resend'])) {
        if (!$access->hasPendingTwoFactor()) {
            $error = 'Your sign-in code expired. Enter your username and password again.';
            $twoFactorStep = false;
            $status = 401;
        } else {
            $resend = $access->resendTwoFactor();
            $twoFactorStep = true;
            if ($resend === 'sent') {
                $store->audit('', 'two_factor_sent', 'Resent email sign-in code', 0, $ip);
                $info = 'A new code was sent to your email address.';
            } elseif ($resend === 'wait') {
                $error = 'Wait 30 seconds before you ask for another code, or sign in again.';
                $status = 429;
            } else {
                $error = 'The sign-in code could not be sent. Check the mail settings on the server.';
                $status = 500;
            }
        }
    } elseif (isset($_POST['code']) || ($access->hasPendingTwoFactor() && !isset($_POST['username']))) {
        $code = trim((string) ($_POST['code'] ?? ''));
        if (!$access->hasPendingTwoFactor()) {
            $error = 'Your sign-in code expired. Enter your username and password again.';
            $twoFactorStep = false;
            $status = 401;
        } else {
            $record = $access->verifyTwoFactorCode($code);
            if ($record === null) {
                $store->audit('', 'login_failed', 'Wrong or expired email code', 0, $ip);
                $error = 'That code is not right or has expired. Try again, or sign in again.';
                $badCode = true;
                $twoFactorStep = $access->hasPendingTwoFactor();
                $status = 401;
            } else {
                $store->clearLoginFailures((string) $record['username'], $ip);
                $user = $access->completeLogin($record);
                $store->registerSession(
                    $access->sessionKey(),
                    (string) $user['username'],
                    (string) $user['name'],
                    $ip,
                    (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
                );
                $store->audit((string) $user['username'], 'login', 'Signed in with email code', 0, $ip);
                header('Location: ' . $base, true, 303);
                exit;
            }
        }
    } else {
        $username = trim((string) ($_POST['username'] ?? ''));
        $usernameValue = $username;
        $password = (string) ($_POST['password'] ?? '');
        $lock = $store->loginLockSeconds($username, $ip);
        $detail = 'Locked for ' . $lock . ' seconds';
        if ($lock <= 0) {
            $lock = $store->ipLoginLockSeconds($ip);
            $detail = 'Address locked for ' . $lock . ' seconds';
        }
        if ($lock > 0) {
            $store->audit($username, 'login_locked', $detail, 0, $ip);
            $error = 'Too many sign-in tries. Try again in ' . $lock . ' seconds.';
            $badUsername = true;
            $badPassword = true;
            $status = 429;
        } else {
            $record = $access->authenticate($username, $password);
            if ($record === null) {
                $store->recordLoginFailure($username, $ip, $access->maxFailed(), $access->lockoutSeconds());
                $store->recordIpLoginFailure($ip, $access->ipMaxFailed(), $access->ipLockoutSeconds());
                $store->audit($username, 'login_failed', 'Wrong username or password', 0, $ip);
                $error = 'That username or password is not right.';
                $badUsername = true;
                $badPassword = true;
                $status = 401;
            } else {
                $store->clearLoginFailures($username, $ip);
                if (!empty($record['two_factor'])) {
                    if (!$access->beginTwoFactor($record)) {
                        $store->audit($username, 'login_failed', 'Could not send the email sign-in code', 0, $ip);
                        $error = 'The sign-in code could not be sent. Check the mail settings on the server.';
                        $status = 500;
                    } else {
                        $store->audit($username, 'two_factor_sent', 'Sent email sign-in code', 0, $ip);
                        $twoFactorStep = true;
                    }
                } else {
                    $user = $access->completeLogin($record);
                    $store->registerSession(
                        $access->sessionKey(),
                        (string) $user['username'],
                        (string) $user['name'],
                        $ip,
                        (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
                    );
                    $store->audit((string) $user['username'], 'login', 'Signed in', 0, $ip);
                    header('Location: ' . $base, true, 303);
                    exit;
                }
            }
        }
    }
}

http_response_code($status);
$background = $store->loginBackground();
$backgroundUrl = (string) ($background['url'] ?? '');
$backgroundPosition = (string) ($background['position'] ?? 'center');
$backgroundOverlay = (string) ($background['overlay'] ?? 'normal');
$demoAvailable = $mode === 'login' && $criticalOk && $accounts->demoUser() !== null;
FarmPage::begin('Sign in', null, [
    'base' => $base,
    'loginBackground' => $backgroundUrl,
    'loginBackgroundPosition' => $backgroundPosition,
    'loginBackgroundOverlay' => $backgroundOverlay,
]);
?>
<section class="page-card login-card is-narrow" aria-labelledby="login-title">
    <img class="login-logo" src="<?= $base ?>assets/logo.svg" alt="AgronomyTas" width="64" height="64">
    <?php if ($info !== ''): ?>
        <?php FarmPage::alert('info', $info); ?>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <?php FarmPage::alert('error', $error, 'form-error'); ?>
    <?php endif; ?>
    <?php if (!$criticalOk): ?>
        <?php FarmPage::alert('error', 'Sign-in is off because required PHP functions are missing. Check this server.'); ?>
    <?php endif; ?>
    <?php if ($twoFactorStep): ?>
        <h1 id="login-title">Check your email</h1>
        <p>Enter the 6-digit code we sent to your email address.</p>
        <form method="post" action="<?= $base ?>login" class="stack" autocomplete="off">
            <?= FarmPage::csrfField() ?>
            <label class="field">Email code
                <input name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code"<?= FarmPage::invalid($badCode, true) ?>>
                <small>The code expires after 10 minutes.</small>
            </label>
            <div class="actions">
                <button type="submit" class="btn"<?= $criticalOk ? '' : ' disabled' ?>>Verify code</button>
                <a href="<?= $base ?>login?restart=1">Use a different account</a>
            </div>
        </form>
        <div class="hint">Did not get the code?
            <form method="post" action="<?= $base ?>login" class="inline-form">
                <?= FarmPage::csrfField() ?>
                <button type="submit" name="resend" value="1" class="link-button">Send a new code</button>
            </form>
        </div>
    <?php else: ?>
        <h1 id="login-title">Sign in</h1>
        <p class="hint">Use your username and password. A manager can create accounts or reset a password for you.</p>
        <form method="post" action="<?= $base ?>login" class="stack">
            <?= FarmPage::csrfField() ?>
            <label class="field">Username
                <input name="username" value="<?= FarmPage::escape($usernameValue) ?>" autocomplete="username" required maxlength="120" autocapitalize="none" spellcheck="false"<?= FarmPage::invalid($badUsername, $badUsername && $usernameValue === '') ?>>
            </label>
            <label class="field">Password
                <input id="login-password" name="password" type="password" autocomplete="current-password" required maxlength="200"<?= FarmPage::invalid($badPassword, $badPassword && $usernameValue !== '') ?>>
            </label>
            <label class="checkbox-field show-password">
                <input type="checkbox" data-show-password aria-controls="login-password">
                <span>Show password</span>
            </label>
            <div class="actions">
                <button type="submit" class="btn"<?= $criticalOk ? '' : ' disabled' ?>>Sign in</button>
                <a href="<?= $base ?>forgot-password">Forgot your password?</a>
            </div>
        </form>
        <?php if ($demoAvailable): ?>
            <div class="demo-box" id="demo">
                <h2>Explore the demo</h2>
                <p class="hint">Open the example farm in read-only mode. You can view the features, but the app blocks changes.</p>
                <form method="post" action="<?= $base ?>login" class="stack">
                    <?= FarmPage::csrfField() ?>
                    <button type="submit" name="demo" value="1" class="btn secondary">Open the demo farm</button>
                </form>
            </div>
        <?php endif; ?>
        <p class="docs-link"><a href="<?= $base ?>docs">Read the documentation</a></p>
    <?php endif; ?>
</section>
<?php FarmPage::requirementsBox($requirements); ?>
<?php FarmPage::end(); ?>
