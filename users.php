<?php
// admin lang: list ng supervisor at admin accounts
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('admin');

$activeAdmins = fn(int $except) => (int)val("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1 AND id != ?", [$except]);

if (is_post()) {
    $u = row("SELECT * FROM users WHERE id = ? AND role IN ('admin', 'supervisor')", [(int)input('id')]);
    if (!$u) {
        flash('Account not found.', 'error');
    } elseif ($u['id'] == $me['id']) {
        flash('You cannot deactivate your own account.', 'error');
    } elseif ($u['active'] && $u['role'] === 'admin' && !$activeAdmins((int)$u['id'])) {
        flash('You cannot deactivate the last active admin.', 'error');
    } else {
        q('UPDATE users SET active = ? WHERE id = ?', [$u['active'] ? 0 : 1, $u['id']]);
        audit($u['active'] ? 'user_deactivated' : 'user_reactivated', $u['username']);
        flash('Account updated.');
    }
    redirect('users.php');
}

$list = rows("SELECT * FROM users WHERE role IN ('admin', 'supervisor') ORDER BY active DESC, role, name");
$title = 'Accounts';
require __DIR__ . '/includes/header.php';
?>
<div class="row between">
  <h1>Supervisor &amp; admin accounts</h1>
  <a class="btn primary" href="<?= url('user_form.php') ?>">New account</a>
</div>
<p class="muted">Technician logins are managed on the <a href="<?= url('workers.php') ?>">Workers</a> page.</p>
<div class="panel tablewrap">
  <table>
    <thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Status</th><th>Created</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($list as $u): ?>
      <tr class="<?= $u['active'] ? '' : 'inactive' ?>">
        <td><?= h($u['name']) ?><?= $u['id'] == $me['id'] ? ' <span class="muted small">(you)</span>' : '' ?></td>
        <td class="mono"><?= h($u['username']) ?></td>
        <td><span class="badge <?= $u['role'] === 'admin' ? 'bad' : '' ?>"><?= h($u['role']) ?></span></td>
        <td><?= $u['active'] ? '<span class="badge ok">Active</span>' : '<span class="badge grey">Deactivated</span>' ?>
            <?= $u['must_change'] ? '<span class="badge warn">Must change password</span>' : '' ?></td>
        <td><?= fmt_dt($u['created_at']) ?></td>
        <td class="row">
          <a class="btn sm" href="<?= url('user_form.php?id=' . $u['id']) ?>">Edit</a>
          <?php if ($u['id'] != $me['id']): ?>
          <form method="post" onsubmit="return confirm('<?= $u['active'] ? 'Deactivate' : 'Reactivate' ?> this account?')">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= $u['id'] ?>">
            <button class="btn sm"><?= $u['active'] ? 'Deactivate' : 'Reactivate' ?></button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
