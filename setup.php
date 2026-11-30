<?php
// first time setup: gumagawa ng tables at ng first admin account (or demo data)
// gagana lang to pag wala pang kahit isang account
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/demo.php';

$hasTables = (bool)val("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'users'", [DB_NAME]);
if ($hasTables && val('SELECT COUNT(*) FROM users')) {
    redirect('login.php');
}

$error = null;
if (is_post()) {
    if (!$hasTables) {
        run_schema();
    }
    if (input('mode') === 'demo') {
        seed_demo();
        set_setting('gateway_key', bin2hex(random_bytes(16)));
        flash('Demo data loaded. Log in as admin / admin1234, supervisor / super1234 or tech1 / tech1234.');
        redirect('login.php');
    }
    $name = input('name');
    $username = input('username');
    $pw = $_POST['password'] ?? '';
    if (!$name || !valid_id($username)) {
        $error = 'Enter a name and a username (letters, digits, dot, dash, underscore).';
    } elseif ($p = password_problem($pw)) {
        $error = $p;
    } elseif ($pw !== ($_POST['confirm'] ?? '')) {
        $error = 'The passwords do not match.';
    } else {
        q("INSERT INTO users (username, name, role, password_hash, created_at) VALUES (?, ?, 'admin', ?, ?)",
          [$username, $name, password_hash($pw, PASSWORD_DEFAULT), now_dt()]);
        set_setting('gateway_key', bin2hex(random_bytes(16)));
        flash('Admin account created. Log in to continue.');
        redirect('login.php');
    }
}

$title = 'Setup';
require __DIR__ . '/includes/header.php';
?>
<div class="login" style="max-width:520px">
  <div class="brand">Panic Hat setup</div>
  <?php if ($error): ?><div class="flash error"><?= h($error) ?></div><?php endif; ?>
  <form class="panel" method="post">
    <?= csrf_field() ?>
    <h2>Create the first admin account</h2>
    <?php if (!$hasTables): ?><p class="muted small">The database tables will be created in <b><?= h(DB_NAME) ?></b>.</p><?php endif; ?>
    <label for="name">Full name</label><input type="text" id="name" name="name" value="<?= h(input('name')) ?>">
    <label for="username">Username</label><input type="text" id="username" name="username" value="<?= h(input('username') ?: 'admin') ?>">
    <label for="password">Password (8+ characters)</label><input type="password" id="password" name="password">
    <label for="confirm">Repeat password</label><input type="password" id="confirm" name="confirm">
    <p><button class="btn primary" name="mode" value="admin">Create admin</button></p>
  </form>
  <form class="panel" method="post">
    <?= csrf_field() ?>
    <h2>Or load demo data</h2>
    <p class="muted small">Creates demo accounts, 4 workers with hats and 6 BLE beacons, so you can try it with the Simulator.</p>
    <table class="small">
      <tr><th>Login</th><th>Password</th><th>Role</th></tr>
      <?php foreach (DEMO_USERS as [$u, , $r, $p]): ?><tr><td class="mono"><?= h($u) ?></td><td class="mono"><?= h($p) ?></td><td><?= h($r) ?></td></tr><?php endforeach; ?>
      <tr><td class="mono">tech1 … tech4</td><td class="mono">tech1234</td><td>technician</td></tr>
    </table>
    <p><button class="btn" name="mode" value="demo">Load demo data</button></p>
  </form>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
