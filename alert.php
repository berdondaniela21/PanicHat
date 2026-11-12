<?php
// dito makikita yung isang alert and lahat ng info about it (buttons, timeline, escalations, notes)
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('admin', 'supervisor');

$row = get_alert((int)($_GET['id'] ?? 0));
if (!$row) {
    http_response_code(404);
    $code = 404;
    $message = 'Alert not found.';
    require __DIR__ . '/includes/error_page.php';
    exit;
}
$a = alert_view($row);
[$events, $notes, $escalations] = alert_timeline((int)$a['id']);
audit('view_incident', "alert #{$a['id']}");

$title = "Alert #{$a['id']}";
require __DIR__ . '/includes/header.php';
?>
<div class="row between">
  <h1>Alert #<?= $a['id'] ?>: <?= h($a['type_label']) ?> <?= status_badge($a['status']) ?></h1>
  <a href="<?= url('incidents.php') ?>">← Incident records</a>
</div>
<div class="grid2">
  <div>
    <div class="panel">
      <h2>Details</h2>
      <dl class="kv">
        <dt>Worker</dt><dd><b><?= h($a['worker_name']) ?></b> <?= $a['worker_code'] ? '(' . h($a['worker_code']) . ', ' . h(WORKER_TYPES[$a['worker_type']] ?? $a['worker_type']) . ')' : '' ?></dd>
        <dt>Device</dt><dd class="mono"><?= h($a['device_id']) ?></dd>
        <dt>Type</dt><dd><?= h($a['type_label']) ?><?= $a['impact_g'] ? sprintf(' · peak impact %.1f g', $a['impact_g']) : '' ?></dd>
        <dt>Location</dt><dd><?= h($a['location']) ?><?= $a['loc_time'] ? ' <span class="muted small">reported ' . fmt_dt($a['loc_time']) . '</span>' : '' ?></dd>
        <dt>Triggered</dt><dd><?= fmt_dt($a['triggered_at']) ?></dd>
        <dt>Received</dt><dd><?= fmt_dt($a['received_at']) ?></dd>
        <dt>Acknowledged</dt><dd><?= fmt_dt($a['acknowledged_at']) ?><?= $a['ack_name'] ? ' by ' . h($a['ack_name']) : '' ?></dd>
        <dt>Responding</dt><dd><?= fmt_dt($a['responding_at']) ?></dd>
        <dt>Escalated</dt><dd><?= fmt_dt($a['escalated_at']) ?></dd>
        <dt>Closed</dt><dd><?= fmt_dt($a['resolved_at']) ?><?= $a['resolved_name'] ? ' by ' . h($a['resolved_name']) : '' ?></dd>
        <dt>Handled by</dt><dd><?= h($a['handler_name'] ?: '-') ?></dd>
        <dt>Worker "I'm OK"</dt><dd><?= fmt_dt($a['worker_ok_at']) ?></dd>
      </dl>
    </div>
    <div class="panel">
      <h2><?= $a['active'] ? 'Actions' : 'Add a note' ?></h2>
      <label for="note">Note <?= $a['active'] ? '(optional)' : '' ?></label>
      <textarea id="note" placeholder="What was done, who went, outcome..."></textarea>
      <p class="row">
        <?php if ($a['active']): ?>
          <?php if (in_array($a['status'], ['NEW', 'ESCALATED'], true)): ?><button class="btn danger" data-act="acknowledge" data-id="<?= $a['id'] ?>" data-reload>Acknowledge</button><?php endif; ?>
          <?php if ($a['status'] !== 'RESPONDING'): ?><button class="btn warn" data-act="responding" data-id="<?= $a['id'] ?>" data-reload>Responding</button><?php endif; ?>
          <button class="btn ok" data-act="resolve" data-id="<?= $a['id'] ?>" data-reload>Resolve</button>
          <button class="btn" data-act="false_alarm" data-id="<?= $a['id'] ?>" data-reload>Mark false alarm</button>
        <?php endif; ?>
        <button class="btn" data-act="note" data-id="<?= $a['id'] ?>" data-reload>Add note<?= $a['active'] ? ' only' : '' ?></button>
      </p>
    </div>
  </div>
  <div>
    <div class="panel">
      <h2>Timeline</h2>
      <ul class="timeline">
        <?php foreach ($events as $e): ?>
          <li class="<?= str_contains($e['event'], 'Escalated') ? 'k-esc' : '' ?>"><div class="t"><?= fmt_dt($e['time']) ?></div>
            <b><?= h($e['event']) ?></b><?= $e['user_name'] ? ' · ' . h($e['user_name']) : '' ?>
            <?= $e['detail'] ? '<div class="muted small">' . h($e['detail']) . '</div>' : '' ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php if ($escalations): ?>
    <div class="panel">
      <h2>Escalations sent</h2>
      <table><tr><th>Recipient</th><th>Sent</th></tr>
        <?php foreach ($escalations as $x): ?><tr><td><?= h($x['recipient'] ?: '-') ?></td><td><?= fmt_dt($x['time_sent']) ?></td></tr><?php endforeach; ?>
      </table>
    </div>
    <?php endif; ?>
    <div class="panel">
      <h2>Notes</h2>
      <?php foreach ($notes as $n): ?>
        <p><span class="muted small"><?= fmt_dt($n['time']) ?> · <?= h($n['user_name']) ?></span><br><?= nl2br(h($n['text'])) ?></p>
      <?php endforeach; ?>
      <?php if (!$notes): ?><p class="muted">No notes yet.</p><?php endif; ?>
    </div>
  </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
