<?php
// supervisor lang: gumawa or mag-edit ng supervisor/worker account
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('supervisor');

$target = null;
if (isset($_GET['id'])) {
    $target = row("SELECT * FROM users WHERE id = ? AND role IN ('supervisor', 'worker')", [(int)$_GET['id']]);
    if (!$target) redirect('users.php');
}
$f = $target ?: ['name' => '', 'username' => '', 'role' => 'worker'];

if (is_post()) {
    $f['name'] = input('name');
    $f['role'] = input('role');
    if (!$target) $f['username'] = input('username');
    $pw = $_POST['password'] ?? '';
    $errors = [];
    if (!$f['name']) $errors[] = 'Name is required.';
    if (!in_array($f['role'], STAFF, true)) $errors[] = 'Role must be supervisor or worker.';
    if (!$target && !valid_id($f['username'])) $errors[] = 'Username must be 1-32 letters, digits, dot, dash or underscore.';
    if ((!$target || $pw !== '') && ($p = password_problem($pw))) $errors[] = $p;
    if ($target && $target['role'] === 'supervisor' && $f['role'] !== 'supervisor'
        && !val("SELECT COUNT(*) FROM users WHERE role = 'supervisor' AND active = 1 AND id != ?", [$target['id']])) {
        $errors[] = 'You cannot demote the last active supervisor.';
    }
    if (!$errors) {
        try {
            if ($target) {
                q('UPDATE users SET name = ?, role = ? WHERE id = ?', [$f['name'], $f['role'], $target['id']]);
                if ($pw !== '') {
                    $hash = password_hash($pw, PASSWORD_DEFAULT);
                    $self = $target['id'] == $me['id'];
                    q('UPDATE users SET password_hash = ?, must_change = ? WHERE id = ?', [$hash, $self ? 0 : 1, $target['id']]);
                    if ($self) login_user(['id' => $me['id'], 'password_hash' => $hash]);
                }
                audit('user_updated', "{$target['username']} role={$f['role']}" . ($pw !== '' ? ' (password reset)' : ''));
            } else {
                q('INSERT INTO users (username, name, role, password_hash, must_change, created_at) VALUES (?, ?, ?, ?, 1, ?)',
                  [$f['username'], $f['name'], $f['role'], password_hash($pw, PASSWORD_DEFAULT), now_dt()]);
                audit('user_created', "{$f['username']} ({$f['role']})");
            }
            flash('Account saved.');
            redirect('users.php');
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') throw $e;
            $errors[] = 'That username is already taken.';
        }
    }
    foreach ($errors as $e) flash($e, 'error');
}

$title = $target ? 'Edit account' : 'New account';
require __DIR__ . '/includes/header.php';
?>
<h1><?= $target ? 'Edit account ' . h($target['username']) : 'New supervisor / worker account' ?></h1>
<form class="panel" method="post" style="max-width:640px">
  <?= csrf_field() ?>
  <div class="formgrid">
    <div><label for="name">Full name</label><input type="text" id="name" name="name" value="<?= h($f['name']) ?>" required></div>
    <div><label for="username">Username</label>
      <?php if ($target): ?><input type="text" value="<?= h($target['username']) ?>" disabled>
      <?php else: ?><input type="text" id="username" name="username" value="<?= h($f['username']) ?>" required><?php endif; ?></div>
    <div><label for="role">Role</label>
      <select id="role" name="role">
        <option value="worker" <?= $f['role'] !== 'supervisor' ? 'selected' : '' ?>>Worker - monitors hats, handles alerts</option>
        <option value="supervisor" <?= $f['role'] === 'supervisor' ? 'selected' : '' ?>>Supervisor - full control</option>
      </select></div>
    <div><label for="password"><?= $target ? 'Reset password (leave blank to keep)' : 'Temporary password (8+ characters)' ?></label>
      <input type="password" id="password" name="password" autocomplete="new-password" minlength="8" <?= $target ? '' : 'required' ?>></div>
  </div>
  <p class="row"><button class="btn primary">Save</button><a class="btn" href="<?= url('users.php') ?>">Cancel</a></p>
</form>
<?php require __DIR__ . '/includes/footer.php'; ?>
