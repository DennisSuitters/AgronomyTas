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
    FarmPage::begin('Users', $user, ['base' => $base]);
    echo '<section class="page-card">';
    FarmPage::alert('error', 'Only a manager can open the users page.');
    echo '<p><a href="' . FarmPage::escape($base) . '">Back to the map</a></p></section>';
    FarmPage::end();
    exit;
}

$currentAccount = $accounts->userByUsername((string) $user['username']);
$users = array_values(array_filter(
    $accounts->listUsers(),
    static fn (array $row): bool => FarmAccess::canManageUser($user, $row)
));
$farmNames = [];
try {
    foreach ($store->farms() as $farm) {
        $farmNames[(int) $farm['id']] = (string) ($farm['name'] ?? ('Farm ' . (int) $farm['id']));
    }
} catch (Throwable) {
    $farmNames = [];
}

FarmPage::begin('Users', $user, ['base' => $base]);
?>
<section class="page-card is-wide" aria-labelledby="users-title">
    <div class="actions" style="justify-content: space-between; margin-bottom: 10px;">
        <div>
            <h1 id="users-title">Users</h1>
            <p class="hint">Accounts are stored in SQL and sign in on the public login page.</p>
        </div>
        <a class="btn" href="<?= $base ?>users/add">Add user</a>
    </div>
    <?php FarmPage::sectionFlashes('users'); ?>
    <?php if ($users === []): ?>
        <p>No users found.</p>
    <?php else: ?>
        <div class="table-wrap" role="region" aria-label="Users table, scroll sideways for more columns" tabindex="0">
            <table class="data users-table">
                <thead>
                    <tr>
                        <th scope="col">Username</th>
                        <th scope="col">Name</th>
                        <th scope="col">Email</th>
                        <th scope="col">Role</th>
                        <th scope="col">Farms</th>
                        <th scope="col">Alerts</th>
                        <th scope="col">Status</th>
                        <th scope="col">2FA</th>
                        <th scope="col">Last sign-in</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $row): ?>
                    <tr>
                        <td>
                            <?= FarmPage::escape($row['username']) ?>
                            <?php if ($currentAccount !== null && (int) $currentAccount['id'] === (int) $row['id']): ?>
                                <small class="muted">(you)</small>
                            <?php endif; ?>
                        </td>
                        <td><?= FarmPage::escape($row['name']) ?></td>
                        <td><?= FarmPage::escape($row['email']) ?></td>
                        <td><?= FarmPage::escape($row['role']) ?></td>
                        <td><?= FarmPage::escape(FarmAccounts::farmsLabel($row['farms'])) ?></td>
                        <td><?= FarmPage::escape(FarmAccounts::notifyLabel($row['notify'] ?? [], $farmNames)) ?></td>
                        <td><span class="badge <?= $row['active'] ? 'on' : 'off' ?>"><?= $row['active'] ? 'Active' : 'Disabled' ?></span></td>
                        <td><?= $row['two_factor'] ? 'On' : 'Off' ?></td>
                        <td><?= FarmPage::escape($row['last_login_at'] !== '' ? $row['last_login_at'] . ' UTC' : 'Never') ?></td>
                        <td><a href="<?= $base ?>users/<?= (int) $row['id'] ?>">View / edit</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <p class="hint" style="margin-top: 12px;">To change which features are on, open <a href="<?= $base ?>account#site-settings">Settings → Site settings</a>.</p>
</section>
<?php FarmPage::end(); ?>
