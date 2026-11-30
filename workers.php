<?php
// list ng workers, dito pwede sila i-off or i-on ulit
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('admin', 'supervisor');

if (is_post()) {
    $w = row('SELECT * FROM workers WHERE id = ?', [(int)input('id')]);
    if ($w) {
        $active = $w['active'] ? 0 : 1;
        // pag na-off yung worker, free na yung hat niya para magamit ng iba
        q('UPDATE workers SET active = ?, device_id = IF(? = 0, NULL, device_id) WHERE id = ?', [$active, $active, $w['id']]);
        q('UPDATE users SET active = ? WHERE id = ?', [$active, $w['user_id']]);
        audit($active ? 'worker_reactivated' : 'worker_deactivated', $w['worker_code']);
        flash("Worker {$w['worker_code']} " . ($active ? 'reactivated.' : 'deactivated.'));
    }
    redirect('workers.php');
}

$list = rows('SELECT w.*, u.name, u.username FROM workers w JOIN users u ON u.id = w.user_id ORDER BY w.active DESC, u.name');
$title = 'Workers';
require __DIR__ . '/includes/header.php';
?>
<div class="row between">
  <h1>Workers</h1>
  <a class="btn primary" href="<?= url('worker_form.php') ?>">Register worker</a>
</div>
<div class="panel tablewrap">
  <table>
    <thead><tr><th>Worker ID</th><th>Name</th><th>Login</th><th>Type</th><th>Linked hat</th><th>Assigned area</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($list as $w): ?>
      <tr class="<?= $w['active'] ? '' : 'inactive' ?>">
        <td class="mono"><?= h($w['worker_code']) ?></td>
        <td><?= h($w['name']) ?></td>
        <td class="mono"><?= h($w['username']) ?></td>
        <td><?= h(WORKER_TYPES[$w['worker_type']] ?? $w['worker_type']) ?></td>
        <td class="mono"><?= h($w['device_id'] ?: '-') ?></td>
        <td><?= h($w['assigned_area'] ?: '-') ?></td>
        <td><?= $w['active'] ? '<span class="badge ok">Active</span>' : '<span class="badge grey">Deactivated</span>' ?></td>
        <td class="row">
          <a class="btn sm" href="<?= url('worker_form.php?id=' . $w['id']) ?>">Edit</a>
          <form method="post" onsubmit="return confirm('<?= $w['active'] ? 'Deactivate this worker? Their login is disabled and the hat is unlinked.' : 'Reactivate this worker?' ?>')">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= $w['id'] ?>">
            <button class="btn sm"><?= $w['active'] ? 'Deactivate' : 'Reactivate' ?></button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="8" class="empty">No workers registered yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
