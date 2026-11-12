<?php
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();

if (is_post()) {
    $new = $_POST['new'] ?? '';
    if (!password_verify($_POST['current'] ?? '', $me['password_hash'])) {
        flash('Current password is wrong.', 'error');
    } elseif ($new !== ($_POST['confirm'] ?? '')) {
        flash('The new passwords do not match.', 'error');
    } elseif ($p = password_problem($new)) {
        flash($p, 'error');
    } else {
        $hash = password_hash($new, PASSWORD_DEFAULT);
        q('UPDATE users SET password_hash = ?, must_change = 0 WHERE id = ?', [$hash, $me['id']]);
        audit('password_changed');
        login_user(['id' => $me['id'], 'password_hash' => $hash]);
        flash('Password changed.');
        redirect('index.php');
    }
    redirect('password.php');
}

$title = 'Change password';
require __DIR__ . '/includes/header.php';
?>
<div class="login">
  <form class="panel" method="post">
    <?= csrf_field() ?>
    <h2>Change password</h2>
    <?php if ($me['must_change']): ?><p class="flash ok">Please choose your own password before continuing.</p><?php endif; ?>
    <label for="current">Current password</label>
    <input type="password" id="current" name="current" autocomplete="current-password" required>
    <label for="new">New password (at least 8 characters)</label>
    <input type="password" id="new" name="new" autocomplete="new-password" minlength="8" required>
    <label for="confirm">Repeat new password</label>
    <input type="password" id="confirm" name="confirm" autocomplete="new-password" minlength="8" required>
    <p class="row"><button class="btn primary">Change password</button>
      <?php if (!$me['must_change']): ?><a class="btn" href="<?= url('index.php') ?>">Cancel</a><?php endif; ?></p>
  </form>
  <?php if ($me['must_change']): ?>
    <form method="post" action="<?= url('logout.php') ?>"><?= csrf_field() ?><button class="btn sm">Log out</button></form>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
