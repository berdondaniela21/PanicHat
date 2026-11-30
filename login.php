<?php
require __DIR__ . '/includes/bootstrap.php';

$username = input('username');
if (is_post()) {
    $key = client_ip() . ':' . strtolower($username);
    if (login_blocked($key)) {
        flash('Too many failed attempts. Wait a minute and try again.', 'error');
    } else {
        $u = row('SELECT * FROM users WHERE username = ?', [$username]);
        if ($u && $u['active'] && password_verify($_POST['password'] ?? '', $u['password_hash'])) {
            clear_login_failures($key);
            login_user($u);
            audit('login', '', $u);
            $next = $_GET['next'] ?? '';
            if (str_starts_with($next, BASE_URL . '/') && !str_contains($next, '//')) {
                header("Location: $next");
                exit;
            }
            redirect('index.php');
        }
        record_login_failure($key);
        audit('login_failed', "username=$username", ['id' => null, 'username' => $username]);
        flash('Wrong username or password, or the account is deactivated.', 'error');
    }
} elseif (current_user()) {
    redirect('index.php');
}

$title = 'Log in';
require __DIR__ . '/includes/header.php';
?>
<div class="login">
  <div class="brand">Panic Hat</div>
  <form class="panel" method="post">
    <?= csrf_field() ?>
    <h2>Log in</h2>
    <label for="username">Username</label>
    <input type="text" id="username" name="username" value="<?= h($username) ?>" autocomplete="username" required autofocus>
    <label for="password">Password</label>
    <input type="password" id="password" name="password" autocomplete="current-password" required>
    <p><button class="btn primary" style="width:100%">Log in</button></p>
    <?php if (SIM_ENABLED && val('SELECT COUNT(*) FROM users WHERE username = ?', ['admin'])): ?>
      <p class="muted small">Demo logins: <span class="mono">admin / admin1234</span>, <span class="mono">supervisor / super1234</span>, <span class="mono">tech1 / tech1234</span></p>
    <?php endif; ?>
    <p class="muted small">Forgotten password? Ask your supervisor or administrator to reset it.</p>
  </form>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
