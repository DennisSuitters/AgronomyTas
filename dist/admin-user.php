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
    FarmPage::begin('User', $user, ['base' => $base]);
    FarmPage::alert('error', 'Only a manager can open this page.');
    echo '<section class="page-card"><p><a href="' . FarmPage::escape($base) . '">Back to the map</a></p></section>';
    FarmPage::end();
    exit;
}

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
$currentAccount = $accounts->userByUsername((string) $user['username']);
$editing = null;
if ($id > 0) {
    $editing = $accounts->userById($id);
    if ($editing === null) {
        http_response_code(404);
        FarmPage::begin('User not found', $user, ['base' => $base]);
        FarmPage::alert('error', 'That user was not found.');
        echo '<section class="page-card"><p><a href="' . FarmPage::escape($base) . 'users">Back to users</a></p></section>';
        FarmPage::end();
        exit;
    }
}
$error = '';
$badUsername = false;
$badEmail = false;
$badPassword = false;
$badConfirmPassword = false;
$values = [
    'username' => $editing['username'] ?? '',
    'name' => $editing['name'] ?? '',
    'email' => $editing['email'] ?? '',
    'role' => $editing['role'] ?? 'viewer',
    'farms' => $editing !== null ? FarmAccounts::farmsInput($editing['farms']) : '*',
    'active' => $editing['active'] ?? true,
    'two_factor' => $editing['two_factor'] ?? false,
];

if ($isPost) {
    $values = [
        'username' => trim((string) ($_POST['username'] ?? '')),
        'name' => trim((string) ($_POST['name'] ?? '')),
        'email' => trim((string) ($_POST['email'] ?? '')),
        'role' => (string) ($_POST['role'] ?? 'viewer'),
        'farms' => trim((string) ($_POST['farms'] ?? '*')),
        'active' => isset($_POST['active']) && (string) $_POST['active'] === '1',
        'two_factor' => isset($_POST['two_factor']) && (string) $_POST['two_factor'] === '1',
    ];
    if (!FarmPage::verifyCsrf()) {
        $error = 'The form expired. Reload the page and try again.';
        http_response_code(400);
    } elseif ($editing === null) {
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirm'] ?? '');
        if ($password !== $confirm) {
            $error = 'The two passwords do not match.';
            $badPassword = true;
            $badConfirmPassword = true;
            http_response_code(400);
        } elseif ($password === '') {
            $error = 'Enter a password for the new user.';
            $badPassword = true;
            http_response_code(400);
        } else {
            try {
                $created = $accounts->createUser([
                    'username' => $values['username'],
                    'name' => $values['name'],
                    'email' => $values['email'],
                    'password' => $password,
                    'role' => $values['role'],
                    'farms' => $values['farms'],
                    'active' => $values['active'],
                    'two_factor' => $values['two_factor'],
                ]);
                $store->audit((string) $user['username'], 'user_created', 'Created user ' . $created['username'], 0, FarmRuntime::clientIp());
                FarmRuntime::flash('ok', 'User ' . $created['username'] . ' was created.');
                header('Location: ' . $base . 'users', true, 303);
                exit;
            } catch (Throwable $exception) {
                $error = $exception->getMessage();
                $lower = strtolower($error);
                if (str_contains($lower, 'username')) {
                    $badUsername = true;
                } elseif (str_contains($lower, 'email')) {
                    $badEmail = true;
                } elseif (str_contains($lower, 'password')) {
                    $badPassword = true;
                }
                http_response_code(400);
            }
        }
    } else {
        if ($currentAccount !== null && (int) $currentAccount['id'] === (int) $editing['id']) {
            if (!$values['active']) {
                $error = 'You cannot disable your own account.';
            } elseif ($values['role'] !== 'manager') {
                $error = 'You cannot remove your own manager role. Ask another manager to do that.';
            }
            if ($error !== '') {
                http_response_code(400);
            }
        }
        if ($error === '') {
            $password = (string) ($_POST['password'] ?? '');
            if ($password !== '') {
                $confirm = (string) ($_POST['password_confirm'] ?? '');
                if ($password !== $confirm) {
                    $error = 'The two passwords do not match.';
                    $badPassword = true;
                    $badConfirmPassword = true;
                    http_response_code(400);
                }
            }
        }
        if ($error === '') {
            try {
                $data = [
                    'name' => $values['name'],
                    'email' => $values['email'],
                    'role' => $values['role'],
                    'farms' => $values['farms'],
                    'active' => $values['active'],
                    'two_factor' => $values['two_factor'],
                ];
                if ($password !== '') {
                    $data['password'] = $password;
                }
                $updated = $accounts->updateUser((int) $editing['id'], $data);
                $store->audit((string) $user['username'], 'user_updated', 'Updated user ' . $updated['username'], 0, FarmRuntime::clientIp());
                FarmRuntime::flash('ok', 'User ' . $updated['username'] . ' was saved.');
                header('Location: ' . $base . 'users', true, 303);
                exit;
            } catch (Throwable $exception) {
                $error = $exception->getMessage();
                $lower = strtolower($error);
                if (str_contains($lower, 'email')) {
                    $badEmail = true;
                } elseif (str_contains($lower, 'password')) {
                    $badPassword = true;
                }
                http_response_code(400);
            }
        }
    }
}

$farms = [];
try {
    $farms = $store->farms();
} catch (Throwable) {
    $farms = [];
}

FarmPage::begin($editing === null ? 'Add user' : 'Edit ' . $editing['username'], $user, ['base' => $base]);
if ($error !== '') {
    FarmPage::alert('error', $error, 'form-error');
}
?>
<section class="page-card" aria-labelledby="user-title">
    <h1 id="user-title"><?= $editing === null ? 'Add user' : 'Edit user' ?></h1>
    <p class="hint">
        <?= $editing === null
            ? 'Create a SQL account that can sign in on the login page.'
            : 'Change this user’s details, role, farm access, active state or password.' ?>
    </p>
    <form method="post" action="<?= $base ?><?= $editing !== null ? 'users/' . (int) $editing['id'] : 'users/add' ?>" class="stack">
        <?= FarmPage::csrfField() ?>
        <?php if ($editing !== null): ?>
            <input type="hidden" name="id" value="<?= (int) $editing['id'] ?>">
        <?php endif; ?>
        <div class="form-row">
            <label class="field">Username
                <input name="username" value="<?= FarmPage::escape($values['username']) ?>" required maxlength="120"
                    autocapitalize="none" spellcheck="false"<?= $editing !== null ? ' readonly' : '' ?><?= FarmPage::invalid($badUsername, true) ?>>
                <small>Letters, numbers, dots, dashes, underscores and @.</small>
            </label>
            <label class="field">Display name
                <input name="name" value="<?= FarmPage::escape($values['name']) ?>" maxlength="120" autocomplete="off">
            </label>
        </div>
        <div class="form-row">
            <label class="field">Email address
                <input name="email" type="email" value="<?= FarmPage::escape($values['email']) ?>" required maxlength="190" autocomplete="off"<?= FarmPage::invalid($badEmail, true) ?>>
                <small>Needed for password reset links and email two-step sign-in.</small>
            </label>
            <label class="field">Role
                <select name="role">
                    <?php foreach (FarmAccounts::ROLES as $role): ?>
                        <option value="<?= FarmPage::escape($role) ?>"<?= $values['role'] === $role ? ' selected' : '' ?>>
                            <?= FarmPage::escape(ucfirst($role)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <small>Demo accounts can view every feature but cannot change farm data.</small>
            </label>
        </div>
        <label class="field">Farms allowed
            <input name="farms" value="<?= FarmPage::escape($values['farms']) ?>" required maxlength="400" autocomplete="off">
            <small>Use <code>*</code> for every farm, or comma-separated farm numbers such as <code>1,2</code>.
                <?php if ($farms !== []): ?>
                    Current farms:
                    <?php foreach ($farms as $index => $farm): ?>
                        <?= $index > 0 ? ', ' : '' ?><?= (int) $farm['id'] ?> = <?= FarmPage::escape($farm['name'] ?? '') ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            </small>
        </label>
        <div class="form-row">
            <label class="field"><?= $editing === null ? 'Password' : 'New password (optional)' ?>
                <input id="user-password" name="password" type="password" autocomplete="new-password" minlength="8" maxlength="200"<?= $editing === null ? ' required' : '' ?><?= FarmPage::invalid($badPassword, true) ?>>
                <small>At least 8 characters. Leave empty to keep the current password.</small>
            </label>
            <label class="field">Confirm password
                <input id="user-password-confirm" name="password_confirm" type="password" autocomplete="new-password" minlength="8" maxlength="200"<?= $editing === null ? ' required' : '' ?><?= FarmPage::invalid($badConfirmPassword, $badConfirmPassword) ?>>
            </label>
        </div>
        <label class="checkbox-field show-password">
            <input type="checkbox" data-show-password aria-controls="user-password user-password-confirm">
            <span>Show passwords</span>
        </label>
        <input type="hidden" name="active" value="0">
        <label class="checkbox-field">
            <input type="checkbox" name="active" value="1"<?= $values['active'] ? ' checked' : '' ?>>
            <span>Account is active</span>
            <small>Turn this off to block sign-in and end access for this user.</small>
        </label>
        <input type="hidden" name="two_factor" value="0">
        <label class="checkbox-field">
            <input type="checkbox" name="two_factor" value="1"<?= $values['two_factor'] ? ' checked' : '' ?>>
            <span>Require an email code when this user signs in</span>
            <small>The user can also change this on their settings page.</small>
        </label>
        <div class="actions">
            <button type="submit" class="btn"><?= $editing === null ? 'Create user' : 'Save user' ?></button>
            <a href="<?= $base ?>users">Cancel</a>
        </div>
    </form>
</section>
<?php FarmPage::end(); ?>
