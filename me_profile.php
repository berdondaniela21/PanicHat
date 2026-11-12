<?php
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('technician');
$w = row('SELECT * FROM workers WHERE user_id = ?', [$me['id']]);

$title = 'My profile';
require __DIR__ . '/includes/header.php';
?>
<h1>My profile</h1>
<div class="panel" style="max-width:640px">
  <dl class="kv">
    <dt>Name</dt><dd><?= h($me['name']) ?></dd>
    <dt>Username</dt><dd class="mono"><?= h($me['username']) ?></dd>
    <dt>Worker ID</dt><dd class="mono"><?= h($w['worker_code'] ?? '-') ?></dd>
    <dt>Role</dt><dd><?= h($w ? (WORKER_TYPES[$w['worker_type']] ?? $w['worker_type']) : '-') ?></dd>
    <dt>Assigned hat</dt><dd class="mono"><?= h(($w['device_id'] ?? null) ?: 'None') ?></dd>
    <dt>Assigned area</dt><dd><?= h(($w['assigned_area'] ?? null) ?: '-') ?></dd>
  </dl>
  <p><a class="btn" href="<?= url('password.php') ?>">Change password</a></p>
  <p class="muted small">To correct your details, ask your supervisor.</p>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
