<?php
// para sa technicians: mga past SOS at fall alerts mo, sino sumagot, at yung "I'm OK" button
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('technician');
$workerId = val('SELECT id FROM workers WHERE user_id = ?', [$me['id']]);

function render_my_alerts($workerId): void
{
    $list = $workerId ? array_map('alert_view', rows(ALERT_SELECT . ' WHERE a.worker_id = ? ORDER BY a.triggered_at DESC', [$workerId])) : [];
    ?>
    <div class="panel tablewrap"><table>
      <thead><tr><th>#</th><th>Type</th><th>Time</th><th>Status</th><th>Acknowledged by</th><th>Handled by</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($list as $a): ?>
        <tr class="<?= $a['active'] ? 'hl' : '' ?>">
          <td><?= $a['id'] ?></td>
          <td><?= h($a['type_label']) ?></td>
          <td><?= fmt_dt($a['triggered_at']) ?></td>
          <td><?= status_badge($a['status']) ?><?= $a['pending'] ? '<div class="muted small">Press cancel on your hat within ' . $a['pending_seconds'] . ' s if you are OK.</div>' : '' ?></td>
          <td><?= $a['ack_name'] ? h($a['ack_name']) . '<div class="muted small">' . fmt_dt($a['acknowledged_at']) . '</div>' : '<span class="muted">Not yet</span>' ?></td>
          <td><?= h($a['handler_name'] ?: '-') ?></td>
          <td><?php if ($a['active'] && !$a['worker_ok_at']): ?><button class="btn sm ok" data-ok="<?= $a['id'] ?>">I'm OK (false alarm)</button>
              <?php elseif ($a['worker_ok_at']): ?><span class="badge ok">You confirmed OK</span><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$list): ?><tr><td colspan="7" class="empty">You have no alerts.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
    <?php
}

if (isset($_GET['partial'])) {
    render_my_alerts($workerId);
    exit;
}
$title = 'My alerts';
require __DIR__ . '/includes/header.php';
?>
<h1>My alerts</h1>
<div data-live="me_alerts.php?partial=1"><?php render_my_alerts($workerId); ?></div>
<p class="muted small">Pressing "I'm OK" tells your supervisor you are safe. They will close the alert.</p>
<script>
document.addEventListener("click", async e => {
  const b = e.target.closest("[data-ok]");
  if (!b || !confirm("Confirm you are OK and this was a false alarm?")) return;
  b.disabled = true;
  try { await PH.api("POST", "api/alert_ok.php", { id: Number(b.dataset.ok) }); PH.refreshLive(); }
  catch (err) { PH.toast(err.message, "warning"); b.disabled = false; }
});
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
