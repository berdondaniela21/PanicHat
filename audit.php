<?php
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('supervisor');

$search = trim($_GET['q'] ?? '');
$list = $search
    ? rows('SELECT * FROM audit_log WHERE who LIKE ? OR action LIKE ? OR detail LIKE ? ORDER BY id DESC LIMIT 500',
           array_fill(0, 3, "%$search%"))
    : rows('SELECT * FROM audit_log ORDER BY id DESC LIMIT 500');

$title = 'Audit log';
require __DIR__ . '/includes/header.php';
?>
<h1>Audit log</h1>
<form class="panel row" method="get">
  <input type="search" name="q" value="<?= h($search) ?>" placeholder="Filter by user, action or detail (e.g. view_locations, login_failed)" style="flex:1;min-width:220px">
  <button class="btn primary">Filter</button>
  <?php if ($search): ?><a class="btn" href="<?= url('audit.php') ?>">Clear</a><?php endif; ?>
</form>
<div class="panel tablewrap">
  <p class="muted small">Newest 500 entries. Logins, account and hat changes, settings, alert actions, exports, backups and every view of the live monitor are recorded.</p>
  <table>
    <thead><tr><th>Time</th><th>User</th><th>Action</th><th>Detail</th><th>IP</th></tr></thead>
    <tbody>
    <?php foreach ($list as $r): ?>
      <tr>
        <td><?= fmt_dt($r['time']) ?></td>
        <td class="mono"><?= h($r['who'] ?: '-') ?></td>
        <td><span class="badge <?= str_contains($r['action'], 'failed') ? 'bad' : (str_starts_with($r['action'], 'view_') ? 'warn' : '') ?>"><?= h($r['action']) ?></span></td>
        <td class="small"><?= h($r['detail']) ?></td>
        <td class="mono small"><?= h($r['ip']) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="5" class="empty">No entries.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
