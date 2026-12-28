<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/FarmRuntime.php';
require_once dirname(__DIR__) . '/lib/FarmPage.php';

$config = FarmRuntime::loadConfig();
FarmRuntime::requireInstalled('install');
[$store, $accounts, $access, $pdo] = FarmRuntime::openApp($config);
$user = FarmRuntime::requireLogin($access);
$base = FarmRuntime::baseUrl($config);

if (($user['role'] ?? '') !== 'manager') {
    http_response_code(403);
    FarmPage::begin('User', $user, ['base' => $base]);
    echo '<section class="page-card">';
    FarmPage::alert('error', 'Only a manager can open this page.');
    echo '<p><a href="' . FarmPage::escape($base) . '">Back to the map</a></p></section>';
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
        echo '<section class="page-card">';
        FarmPage::alert('error', 'That user was not found.');
        echo '<p><a href="' . FarmPage::escape($base) . 'users">Back to users</a></p></section>';
        FarmPage::end();
        exit;
    }
    if (!FarmAccess::canManageUser($user, $editing)) {
        http_response_code(403);
        FarmPage::begin('User', $user, ['base' => $base]);
        echo '<section class="page-card">';
        FarmPage::alert('error', 'You can only manage users on your own farms.');
        echo '<p><a href="' . FarmPage::escape($base) . 'users">Back to users</a></p></section>';
        FarmPage::end();
        exit;
    }
}
$error = '';
$badUsername = false;
$badEmail = false;
$badPassword = false;
$badConfirmPassword = false;
$badWebhookUrl = false;
$canManageFarms = FarmAccess::allFarms($user);
$selfEdit = $editing !== null && $currentAccount !== null
    && (int) $currentAccount['id'] === (int) $editing['id'];
$allowedRoles = ($canManageFarms || $selfEdit)
    ? FarmAccounts::ROLES
    : array_values(array_diff(FarmAccounts::ROLES, ['manager']));
$fallbackFarms = $editing !== null
    ? FarmAccounts::farmsInput($editing['farms'])
    : ($canManageFarms ? '*' : FarmAccounts::farmsInput($user['farms']));
$values = [
    'username' => $editing['username'] ?? '',
    'name' => $editing['name'] ?? '',
    'email' => $editing['email'] ?? '',
    'role' => $editing['role'] ?? 'viewer',
    'farms' => $fallbackFarms,
    'webhook_url' => (string) ($editing['webhook_url'] ?? ''),
    'notify' => $editing['notify'] ?? [],
    'active' => $editing['active'] ?? true,
    'two_factor' => $editing['two_factor'] ?? false,
    'can_manage_plants' => $editing['can_manage_plants'] ?? false,
];
$farms = [];
try {
    $farms = $store->farms();
} catch (Throwable) {
    $farms = [];
}
$farmNames = [];
foreach ($farms as $farm) {
    $farmNames[(int) $farm['id']] = (string) ($farm['name'] ?? ('Farm ' . (int) $farm['id']));
}

if ($isPost) {
    $values = [
        'username' => trim((string) ($_POST['username'] ?? '')),
        'name' => trim((string) ($_POST['name'] ?? '')),
        'email' => trim((string) ($_POST['email'] ?? '')),
        'role' => (string) ($_POST['role'] ?? 'viewer'),
        'farms' => $canManageFarms ? trim((string) ($_POST['farms'] ?? '')) : $fallbackFarms,
        'webhook_url' => trim((string) ($_POST['webhook_url'] ?? '')),
        'notify' => isset($_POST['notify']) && is_array($_POST['notify']) ? $_POST['notify'] : [],
        'active' => isset($_POST['active']) && (string) $_POST['active'] === '1',
        'two_factor' => isset($_POST['two_factor']) && (string) $_POST['two_factor'] === '1',
        'can_manage_plants' => isset($_POST['can_manage_plants']) && (string) $_POST['can_manage_plants'] === '1',
    ];
    if (!in_array($values['role'], $allowedRoles, true)) {
        $values['role'] = 'viewer';
    }
    $postedFarms = $canManageFarms ? FarmAccounts::normalizeFarms($values['farms']) : [];
    $effectiveFarms = FarmAccounts::normalizeFarms($values['farms']);
    $notifyFarmIds = $effectiveFarms === '*' ? array_keys($farmNames) : $effectiveFarms;
    $cleanNotify = [];
    foreach (FarmAccounts::normalizeNotify($values['notify']) as $farmId => $channels) {
        if (in_array((int) $farmId, $notifyFarmIds, true)) {
            $cleanNotify[(string) $farmId] = $channels;
        }
    }
    $values['notify'] = $cleanNotify;
    if (!FarmPage::verifyCsrf()) {
        $error = 'The form expired. Reload the page and try again.';
        http_response_code(400);
    } elseif ($canManageFarms && $postedFarms === []) {
        $error = 'Choose at least one allowed farm.';
        http_response_code(400);
    } elseif ($canManageFarms && $postedFarms !== '*' && array_diff($postedFarms, array_keys($farmNames)) !== []) {
        $error = 'Choose farms from the list.';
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
                    'webhook_url' => $values['webhook_url'],
                    'notify' => $values['notify'],
                    'active' => $values['active'],
                    'two_factor' => $values['two_factor'],
                    'can_manage_plants' => $values['can_manage_plants'],
                ]);
                $store->audit((string) $user['username'], 'user_created', 'Created user ' . $created['username'], 0, FarmRuntime::clientIp());
                FarmRuntime::flash('ok', 'User ' . $created['username'] . ' was created.', 'users');
                header('Location: ' . $base . 'users', true, 303);
                exit;
            } catch (Throwable $exception) {
                $error = $exception->getMessage();
                $lower = strtolower($error);
                if (str_contains($lower, 'username')) {
                    $badUsername = true;
                } elseif (str_contains($lower, 'webhook')) {
                    $badWebhookUrl = true;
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
                    'webhook_url' => $values['webhook_url'],
                    'notify' => $values['notify'],
                    'active' => $values['active'],
                    'two_factor' => $values['two_factor'],
                    'can_manage_plants' => $values['can_manage_plants'],
                ];
                if ($password !== '') {
                    $data['password'] = $password;
                }
                $updated = $accounts->updateUser((int) $editing['id'], $data);
                $store->audit((string) $user['username'], 'user_updated', 'Updated user ' . $updated['username'], 0, FarmRuntime::clientIp());
                FarmRuntime::flash('ok', 'User ' . $updated['username'] . ' was saved.', 'users');
                header('Location: ' . $base . 'users', true, 303);
                exit;
            } catch (Throwable $exception) {
                $error = $exception->getMessage();
                $lower = strtolower($error);
                if (str_contains($lower, 'webhook')) {
                    $badWebhookUrl = true;
                } elseif (str_contains($lower, 'email')) {
                    $badEmail = true;
                } elseif (str_contains($lower, 'password')) {
                    $badPassword = true;
                }
                http_response_code(400);
            }
        }
    }
}

$selectedFarms = FarmAccounts::normalizeFarms($values['farms']);
$notifyMap = FarmAccounts::normalizeNotify($values['notify'] ?? []);
$visibleNotifyFarmIds = $selectedFarms === '*' ? array_keys($farmNames) : $selectedFarms;
$farmTags = [];
if ($selectedFarms === '*') {
    $farmTags[] = ['value' => '*', 'label' => 'All farms'];
} else {
    foreach ($selectedFarms as $farmId) {
        $farmTags[] = ['value' => (string) $farmId, 'label' => $farmNames[$farmId] ?? ('Farm ' . $farmId)];
    }
}

FarmPage::begin($editing === null ? 'Add user' : 'Edit ' . $editing['username'], $user, ['base' => $base]);
?>
<section class="page-card" aria-labelledby="user-title">
    <h1 id="user-title"><?= $editing === null ? 'Add user' : 'Edit user' ?></h1>
    <p class="hint">
        <?= $editing === null
            ? 'Create a SQL account that can sign in on the login page.'
            : 'Change this user’s details, role, farm access, active state or password.' ?>
    </p>
    <?php if ($error !== ''): ?>
        <?php FarmPage::alert('error', $error, 'form-error'); ?>
    <?php endif; ?>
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
        <div class="field" data-farms-input data-can-edit="<?= $canManageFarms ? '1' : '0' ?>">
            <span id="farms-label">Farms allowed</span>
            <div class="tag-input">
                <div class="tag-list" data-tag-list aria-labelledby="farms-label">
                    <?php foreach ($farmTags as $tag): ?>
                        <span class="tag" data-tag="<?= FarmPage::escape($tag['value']) ?>">
                            <span><?= FarmPage::escape($tag['label']) ?></span>
                            <?php if ($canManageFarms): ?>
                                <button type="button" class="tag-remove" data-tag-remove="<?= FarmPage::escape($tag['value']) ?>" aria-label="Remove <?= FarmPage::escape($tag['label']) ?>">&times;</button>
                            <?php endif; ?>
                        </span>
                    <?php endforeach; ?>
                </div>
                <?php if ($canManageFarms): ?>
                    <select class="tag-select" data-tag-select aria-label="Add an allowed farm">
                        <option value="">Add farm…</option>
                        <option value="*">All farms</option>
                        <?php foreach ($farms as $farm): ?>
                            <option value="<?= (int) $farm['id'] ?>"><?= FarmPage::escape($farmNames[(int) $farm['id']]) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>
            <input type="hidden" name="farms" value="<?= FarmPage::escape($values['farms']) ?>" data-tag-value>
            <small><?= $canManageFarms
                ? 'Choose farms from the list. Use All farms to allow every farm.'
                : 'Only a manager with access to all farms can change this list.' ?></small>
        </div>
        <label class="field">Notification webhook URL (optional)
            <input name="webhook_url" type="url" value="<?= FarmPage::escape($values['webhook_url']) ?>" maxlength="500" placeholder="https://example.com/hook" autocomplete="off"<?= FarmPage::invalid($badWebhookUrl, $badWebhookUrl) ?>>
            <small>Receives a JSON POST when Webhook is on for an allowed farm.</small>
        </label>
        <div class="field" data-notify-input>
            <span id="notify-label">Outside-editor notifications</span>
            <small>Choose alert channels for each farm this user can access. Email goes to the user email address. Webhook uses the URL above.</small>
            <?php if ($farms === []): ?>
                <p class="hint">No farms found.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data notify-table" aria-labelledby="notify-label">
                        <thead>
                            <tr>
                                <th scope="col">Farm</th>
                                <th scope="col">Email</th>
                                <th scope="col">Webhook</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($farms as $farm): ?>
                            <?php
                            $farmId = (int) $farm['id'];
                            $channels = $notifyMap[(string) $farmId] ?? [];
                            $visible = in_array($farmId, $visibleNotifyFarmIds, true);
                            ?>
                            <tr data-notify-farm="<?= $farmId ?>"<?= $visible ? '' : ' hidden' ?>>
                                <td><?= FarmPage::escape($farmNames[$farmId] ?? ('Farm ' . $farmId)) ?></td>
                                <td>
                                    <input type="checkbox" name="notify[<?= $farmId ?>][email]" value="1" aria-label="Email alerts for <?= FarmPage::escape($farmNames[$farmId] ?? ('Farm ' . $farmId)) ?>"<?= in_array('email', $channels, true) ? ' checked' : '' ?><?= $visible ? '' : ' disabled' ?>>
                                </td>
                                <td>
                                    <input type="checkbox" name="notify[<?= $farmId ?>][webhook]" value="1" aria-label="Webhook alerts for <?= FarmPage::escape($farmNames[$farmId] ?? ('Farm ' . $farmId)) ?>"<?= in_array('webhook', $channels, true) ? ' checked' : '' ?><?= $visible ? '' : ' disabled' ?>>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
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
            <small>The server must be able to send email for the code to arrive.</small>
        </label>
        <input type="hidden" name="can_manage_plants" value="0">
        <label class="checkbox-field">
            <input type="checkbox" name="can_manage_plants" value="1"<?= $values['can_manage_plants'] ? ' checked' : '' ?>>
            <span>Allow this user to manage plants</span>
            <small>Plant changes by this user wait for a manager to approve them before they apply.</small>
        </label>
        <div class="actions">
            <button type="submit" class="btn"><?= $editing === null ? 'Create user' : 'Save user' ?></button>
            <a href="<?= $base ?>users">Cancel</a>
        </div>
    </form>
</section>
<?php if ($canManageFarms): ?>
<script>
    (function () {
        var root = document.querySelector('[data-farms-input]');
        if (!root || root.dataset.canEdit !== '1') return;
        var list = root.querySelector('[data-tag-list]');
        var select = root.querySelector('[data-tag-select]');
        var hidden = root.querySelector('[data-tag-value]');
        if (!list || !select || !hidden) return;
        function syncNotify(chosen) {
            var all = chosen.indexOf('*') !== -1;
            Array.from(document.querySelectorAll('[data-notify-farm]')).forEach(function (row) {
                var show = all || chosen.indexOf(row.dataset.notifyFarm) !== -1;
                row.hidden = !show;
                Array.from(row.querySelectorAll('input')).forEach(function (input) {
                    input.disabled = !show;
                });
            });
        }
        function sync() {
            var chosen = Array.from(list.querySelectorAll('.tag'), function (tag) {
                return tag.dataset.tag;
            });
            hidden.value = chosen.join(',');
            syncNotify(chosen);
            Array.from(select.options).forEach(function (option) {
                if (!option.value) return;
                var used = chosen.indexOf(option.value) !== -1;
                option.hidden = used;
                option.disabled = used;
            });
            select.value = '';
        }
        function addTag(value, label) {
            if (!label || Array.from(list.querySelectorAll('.tag')).some(function (tag) {
                return tag.dataset.tag === value;
            })) return;
            if (value === '*') {
                list.innerHTML = '';
            } else {
                var all = Array.from(list.querySelectorAll('.tag')).find(function (tag) {
                    return tag.dataset.tag === '*';
                });
                if (all) all.remove();
            }
            var tag = document.createElement('span');
            tag.className = 'tag';
            tag.dataset.tag = value;
            var text = document.createElement('span');
            text.textContent = label;
            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'tag-remove';
            remove.dataset.tagRemove = value;
            remove.setAttribute('aria-label', 'Remove ' + label);
            remove.textContent = '×';
            tag.appendChild(text);
            tag.appendChild(remove);
            list.appendChild(tag);
            sync();
        }
        select.addEventListener('change', function () {
            var option = select.options[select.selectedIndex];
            if (select.value && option) addTag(select.value, option.textContent);
        });
        list.addEventListener('click', function (event) {
            var button = event.target.closest('[data-tag-remove]');
            if (!button) return;
            var tag = button.closest('.tag');
            if (tag) tag.remove();
            sync();
            select.focus();
        });
        sync();
    })();
</script>
<?php endif; ?>
<?php FarmPage::end(); ?>
