<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/FarmRuntime.php';
require_once dirname(__DIR__) . '/lib/FarmPage.php';

$config = FarmRuntime::loadConfig();
FarmRuntime::requireInstalled('install');
[$store, $accounts, $access, $pdo] = FarmRuntime::openApp($config);
$base = FarmRuntime::baseUrl($config);
$background = $store->loginBackground();
$error = '';
$sent = false;
$badLogin = false;
$values = ['login' => ''];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $values['login'] = trim((string) ($_POST['login'] ?? ''));
    $ip = FarmRuntime::clientIp();
    if (!FarmPage::verifyCsrf()) {
        $error = 'The form expired. Reload the page and try again.';
        http_response_code(400);
    } elseif ($values['login'] === '') {
        $error = 'Enter your email address or username.';
        $badLogin = true;
        http_response_code(400);
    } else {
        $account = $accounts->userByLogin($values['login']);
        if ($account !== null && $account['active'] && $account['email'] !== '') {
            $reset = $accounts->createPasswordReset((int) $account['id']);
            if ($reset !== null) {
                $link = $base . 'reset-password?token=' . rawurlencode($reset['token']);
                $name = $account['name'] !== '' ? $account['name'] : $account['username'];
                $body = "Hello {$name},\n\n"
                    . "Use this link to set a new password for your AgronomyTas account:\n{$link}\n\n"
                    . "The link works once and expires in 1 hour. If you did not ask for a reset, ignore this message.\n";
                $sentMail = FarmMail::send($config, $account['email'], 'Reset your AgronomyTas password', $body);
                $store->audit(
                    (string) $account['username'],
                    'password_reset_requested',
                    $sentMail ? 'Sent password reset email' : 'Password reset email could not be sent',
                    0,
                    $ip
                );
            }
        }
        $sent = true;
        http_response_code(200);
    }
}

FarmPage::begin('Forgot password', null, [
    'base' => $base,
    'loginBackground' => (string) ($background['url'] ?? ''),
    'loginBackgroundPosition' => (string) ($background['position'] ?? 'center'),
    'loginBackgroundOverlay' => (string) ($background['overlay'] ?? 'normal'),
    'loginLayout' => true,
]);
?>
<section class="page-card login-card" aria-labelledby="forgot-title">
    <div class="login-brand">
        <img class="login-logo" src="<?= $base ?>assets/logo.svg" alt="" width="48" height="48">
        <span class="login-title">AgronomyTas</span>
    </div>
    <?php if ($error !== ''): ?>
        <?php FarmPage::alert('error', $error, 'form-error'); ?>
    <?php endif; ?>
    <h1 id="forgot-title">Forgot your password?</h1>
    <?php if ($sent): ?>
        <?php FarmPage::alert('ok', 'If an account matches that email address or username, we sent a password reset link. Check your email.'); ?>
        <p class="hint">The link works once and expires after 1 hour.</p>
        <p><a href="<?= $base ?>login">Back to sign in</a></p>
    <?php else: ?>
        <p class="hint">Enter the email address or username for your account. We will email you a link to set a new password.</p>
        <form method="post" action="<?= $base ?>forgot-password" class="stack">
            <?= FarmPage::csrfField() ?>
            <label class="field">Email address or username
                <input name="login" value="<?= FarmPage::escape($values['login']) ?>" required maxlength="190"
                    autocomplete="username" autocapitalize="none" spellcheck="false"<?= FarmPage::invalid($badLogin, true) ?>>
            </label>
            <div class="actions">
                <button type="submit" class="btn">Send reset link</button>
                <a href="<?= $base ?>login">Back to sign in</a>
            </div>
        </form>
    <?php endif; ?>
</section>
<?php FarmPage::end(); ?>
