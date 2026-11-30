<?php
// lahat ng incidents nandito, pwede mo rin i-search
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/incidents.php';
$me = require_login('admin', 'supervisor');

$f = incident_filters();
$list = incident_search($f, 500);
$workers = rows('SELECT w.id, w.worker_code, u.name FROM workers w JOIN users u ON u.id = w.user_id ORDER BY u.name');
$qs = http_build_query($f);
$sel = fn($k, $v) => (($f[$k] ?? '') === (string)$v) ? 'selected' : '';

$title = 'Incident records';
require __DIR__ . '/includes/header.php';
?>
<div class="row between">
  <h1>Incident records</h1>
  <div class="row">
    <a class="btn" href="<?= url('export.php?format=csv&' . $qs) ?>">Export CSV</a>
    <a class="btn" href="<?= url('export.php?format=pdf&' . $qs) ?>">Export PDF</a>
  </div>
</div>
<form class="panel filters" method="get">
  <div><label for="from">From</label><input type="date" id="from" name="from" value="<?= h($f['from'] ?? '') ?>"></div>
  <div><label for="to">To</label><input type="date" id="to" name="to" value="<?= h($f['to'] ?? '') ?>"></div>
  <div><label for="worker">Worker</label>
    <select id="worker" name="worker"><option value="">All workers</option>
      <?php foreach ($workers as $w): ?><option value="<?= $w['id'] ?>" <?= $sel('worker', $w['id']) ?>><?= h($w['name']) ?> (<?= h($w['worker_code']) ?>)</option><?php endforeach; ?>
    </select></div>
  <div><label for="type">Type</label>
    <select id="type" name="type"><option value="">All types</option>
      <?php foreach (ALERT_TYPES as $k => $v): ?><option value="<?= $k ?>" <?= $sel('type', $k) ?>><?= h($v) ?></option><?php endforeach; ?>
    </select></div>
  <div><label for="status">Status</label>
    <select id="status" name="status"><option value="">All statuses</option>
      <option value="ACTIVE" <?= $sel('status', 'ACTIVE') ?>>Any active</option>
      <?php foreach (ALL_STATUSES as $s): ?><option value="<?= $s ?>" <?= $sel('status', $s) ?>><?= ucwords(strtolower(str_replace('_', ' ', $s))) ?></option><?php endforeach; ?>
    </select></div>
  <div><label for="q">Search</label><input type="search" id="q" name="q" value="<?= h($f['q'] ?? '') ?>" placeholder="Name, room, note..."></div>
  <div class="row"><button class="btn primary">Search</button><a class="btn" href="<?= url('incidents.php') ?>">Clear</a></div>
</form>
<div class="panel">
  <p class="muted small"><?= count($list) ?> record<?= count($list) === 1 ? '' : 's' ?><?= count($list) === 500 ? ' (showing the newest 500; narrow the search or export for all)' : '' ?></p>
  <div class="tablewrap"><table>
    <thead><tr><th>#</th><th>Type</th><th>Worker</th><th>Location</th><th>Triggered</th><th>Acknowledged</th><th>Closed</th><th>Status</th><th>Handler</th></tr></thead>
    <tbody>
    <?php foreach ($list as $a): ?>
      <tr>
        <td><a href="<?= url('alert.php?id=' . $a['id']) ?>"><?= $a['id'] ?></a></td>
        <td><?= h($a['type_label']) ?></td>
        <td><?= h($a['worker_name']) ?> <span class="muted small"><?= h($a['worker_code']) ?></span></td>
        <td><?= h($a['location']) ?></td>
        <td><?= fmt_dt($a['triggered_at']) ?></td>
        <td><?= fmt_dt($a['acknowledged_at']) ?><?= $a['ack_name'] ? '<div class="muted small">' . h($a['ack_name']) . '</div>' : '' ?></td>
        <td><?= fmt_dt($a['resolved_at']) ?></td>
        <td><?= status_badge($a['status']) ?></td>
        <td><?= h($a['handler_name'] ?: '-') ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="9" class="empty">No incidents match.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
