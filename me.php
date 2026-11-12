<?php
// para sa technicians: connection ng hat mo, battery, last location, at area kung saan ka naka-assign
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('technician');
$workerId = val('SELECT id FROM workers WHERE user_id = ?', [$me['id']]);

function render_me(?int $workerId): void
{
    $rows = $workerId ? worker_rows($workerId, true) : [];
    $w = $rows[0] ?? null;
    if (!$w) {
        echo '<div class="panel empty">Your account is not linked to a worker record yet. Ask your supervisor.</div>';
        return;
    }
    $st = $w['state'];
    $loc = $w['location'];
    ?>
    <?php if ($w['alerts']): ?>
      <div class="panel" style="border-color:var(--bad)">
        <h2>You have an open alert</h2>
        <?php foreach ($w['alerts'] as $a): ?><p><?= h(ALERT_TYPES[$a['type']]) ?> <?= status_badge($a['status']) ?> <a href="<?= url('me_alerts.php') ?>">details</a></p><?php endforeach; ?>
      </div>
    <?php endif; ?>
    <div class="grid3">
      <div class="panel"><h2>Hat connection</h2>
        <?php if (!$w['device_id']): ?><div class="big-status"><span class="badge grey">No hat assigned</span></div>
        <?php else: ?>
          <div class="big-status"><span class="badge <?= $st['online'] ? 'ok' : 'bad' ?>"><?= $st['online'] ? 'Connected' : ($st['status'] === 'never' ? 'Never connected' : 'No contact') ?></span></div>
          <div class="muted small">Hat <?= h($w['device_id']) ?> · last packet <?= ago($w['last_seen']) ?><br><?= h(COMM_LABELS[$st['comm']]) ?></div>
        <?php endif; ?></div>
      <div class="panel"><h2>Battery</h2>
        <div class="big-status"><?= $w['device_id'] ? battery_html($w['battery'] === null ? null : (int)$w['battery'], $st['low_battery']) : '-' ?></div>
        <div class="muted small"><?= $st['low_battery'] ? 'Low battery - charge your hat soon.' : '' ?></div></div>
      <div class="panel"><h2>Last location update</h2>
        <div class="big-status"><?= $loc ? ($loc['stale'] ? '<span class="badge warn">Last known</span> ' : '') . h($loc['label']) : 'None yet' ?></div>
        <div class="muted small"><?= $loc ? strtoupper($loc['source']) . ' · ' . fmt_dt($loc['time']) . ' (' . ago($loc['time']) . ')' : '' ?></div></div>
    </div>
    <div class="panel"><h2>Current assigned area</h2><p class="big-status"><?= h($w['assigned_area'] ?: 'Not assigned') ?></p></div>
    <?php
}

if (isset($_GET['partial'])) {
    render_me($workerId ? (int)$workerId : null);
    exit;
}
$title = 'My status';
require __DIR__ . '/includes/header.php';
?>
<h1>My status</h1>
<div data-live="me.php?partial=1"><?php render_me($workerId ? (int)$workerId : null); ?></div>
<?php require __DIR__ . '/includes/footer.php'; ?>
