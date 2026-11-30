<?php
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();
$list = rows('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 200', [$me['id']]);
$kinds = ['warning' => 'warn', 'escalation' => 'bad', 'ack' => 'ok', 'ok' => 'ok'];

$title = 'Notifications';
require __DIR__ . '/includes/header.php';
?>
<div class="row between">
  <h1>Notifications</h1>
  <button class="btn" id="markRead">Mark all as read</button>
</div>
<div class="panel">
  <table>
    <thead><tr><th>Time</th><th>Type</th><th>Message</th></tr></thead>
    <tbody>
    <?php foreach ($list as $n): ?>
      <tr style="<?= $n['is_read'] ? '' : 'font-weight:600' ?>">
        <td><?= fmt_dt($n['time']) ?></td>
        <td><span class="badge <?= $kinds[$n['kind']] ?? '' ?>"><?= h($n['kind']) ?></span></td>
        <td><?= h($n['text']) ?>
          <?php if ($n['alert_id']): ?>
            <?php if ($me['role'] === 'technician'): ?><a href="<?= url('me_alerts.php') ?>">view</a>
            <?php else: ?><a href="<?= url('alert.php?id=' . $n['alert_id']) ?>">view alert #<?= $n['alert_id'] ?></a><?php endif; ?>
          <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="3" class="empty">No notifications.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<script>
document.getElementById("markRead").addEventListener("click", async () => {
  await PH.api("POST", "api/misc.php?do=read_notifications", {});
  location.reload();
});
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
