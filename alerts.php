<?php
// list ng alerts na ongoing pa + yung mga nangyari in the last 24 hours
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('admin', 'supervisor');

function render_alerts(): void
{
    $active = array_map('alert_view', rows(ALERT_SELECT . ' WHERE a.status IN (' . placeholders(ACTIVE_STATUSES)
                                            . ') ORDER BY a.triggered_at DESC', ACTIVE_STATUSES));
    $recent = array_map('alert_view', rows(ALERT_SELECT . " WHERE a.status IN ('RESOLVED', 'FALSE_ALARM')
                                            AND a.received_at > ? ORDER BY a.triggered_at DESC", [now_dt(-86400)]));
    ?>
    <div class="panel">
      <h2>Active</h2>
      <div class="tablewrap"><table>
        <thead><tr><th>#</th><th>Type</th><th>Worker</th><th>Location</th><th>Triggered</th><th>Status</th><th>Handler</th><th style="min-width:260px">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($active as $a): ?>
          <tr class="<?= $a['needs_ack'] ? 'hl' : '' ?>">
            <td><a href="<?= url('alert.php?id=' . $a['id']) ?>"><?= $a['id'] ?></a></td>
            <td><b><?= h($a['type_label']) ?></b><?= $a['impact_g'] ? '<div class="muted small">' . sprintf('%.1f', $a['impact_g']) . ' g</div>' : '' ?></td>
            <td><?= h($a['worker_name']) ?> <span class="muted small"><?= h($a['worker_code']) ?></span>
              <?= $a['worker_ok_at'] ? '<div><span class="badge ok">Worker says "I\'m OK"</span></div>' : '' ?></td>
            <td><?= h($a['location']) ?><?= $a['loc_time'] ? '<div class="muted small">' . fmt_time($a['loc_time']) . '</div>' : '' ?></td>
            <td><?= fmt_time($a['triggered_at']) ?><div class="muted small"><?= ago($a['triggered_at']) ?></div></td>
            <td><?= status_badge($a['status']) ?><?= $a['pending'] ? '<div class="muted small">Cancel window: ' . $a['pending_seconds'] . ' s left</div>' : '' ?></td>
            <td><?= h($a['handler_name'] ?: '-') ?></td>
            <td><div class="row">
              <?php if (in_array($a['status'], ['NEW', 'ESCALATED'], true)): ?><button class="btn sm danger" data-act="acknowledge" data-id="<?= $a['id'] ?>">Acknowledge</button><?php endif; ?>
              <?php if ($a['status'] !== 'RESPONDING'): ?><button class="btn sm warn" data-act="responding" data-id="<?= $a['id'] ?>">Responding</button><?php endif; ?>
              <button class="btn sm ok" data-act="resolve" data-id="<?= $a['id'] ?>">Resolve</button>
              <button class="btn sm" data-act="false_alarm" data-id="<?= $a['id'] ?>">False alarm</button>
              <button class="btn sm" data-act="note" data-id="<?= $a['id'] ?>">Note</button>
            </div></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$active): ?><tr><td colspan="8" class="empty">No active alerts.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div>
    <div class="panel">
      <div class="row between"><h2>Closed in the last 24 hours</h2><a href="<?= url('incidents.php') ?>">Full incident records →</a></div>
      <div class="tablewrap"><table>
        <thead><tr><th>#</th><th>Type</th><th>Worker</th><th>Triggered</th><th>Status</th><th>Closed by</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $a): ?>
          <tr><td><a href="<?= url('alert.php?id=' . $a['id']) ?>"><?= $a['id'] ?></a></td><td><?= h($a['type_label']) ?></td>
            <td><?= h($a['worker_name']) ?></td><td><?= fmt_time($a['triggered_at']) ?></td>
            <td><?= status_badge($a['status']) ?></td><td><?= h($a['resolved_name'] ?: '-') ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$recent): ?><tr><td colspan="6" class="empty">Nothing closed in the last 24 hours.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div>
    <?php
}

if (isset($_GET['partial'])) {
    render_alerts();
    exit;
}
$title = 'Alerts';
require __DIR__ . '/includes/header.php';
?>
<h1>Emergency alerts</h1>
<div data-live="alerts.php?partial=1"><?php render_alerts(); ?></div>
<?php require __DIR__ . '/includes/footer.php'; ?>
