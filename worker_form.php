<?php
// add or edit ng worker (kasama na dito yung technician login nila)
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('admin', 'supervisor');

$worker = null;
if (isset($_GET['id'])) {
    $worker = row('SELECT w.*, u.name, u.username FROM workers w JOIN users u ON u.id = w.user_id WHERE w.id = ?', [(int)$_GET['id']]);
    if (!$worker) redirect('workers.php');
}
// hats na naka-on at wala pang ibang worker na may hawak
$devices = rows('SELECT id, label FROM devices WHERE active = 1 AND (id = ? OR id NOT IN
                 (SELECT device_id FROM workers WHERE device_id IS NOT NULL)) ORDER BY id', [$worker['device_id'] ?? '']);

$f = $worker ?: ['name' => '', 'username' => '', 'worker_code' => '', 'worker_type' => '', 'device_id' => '', 'assigned_area' => ''];
if (is_post()) {
    foreach (['name', 'username', 'worker_code', 'worker_type', 'device_id', 'assigned_area'] as $k) {
        $f[$k] = input($k);
    }
    $pw = $_POST['password'] ?? '';
    $errors = [];
    if (!$f['name']) $errors[] = 'Name is required.';
    if (!valid_id($f['worker_code'])) $errors[] = 'Worker ID must be 1-32 letters, digits, dot, dash or underscore.';
    if (!isset(WORKER_TYPES[$f['worker_type']])) $errors[] = 'Choose a worker type.';
    if ($f['device_id'] && !in_array($f['device_id'], array_column($devices, 'id'), true)) $errors[] = 'That hat is not available.';
    if (!$worker && !valid_id($f['username'])) $errors[] = 'Username must be 1-32 letters, digits, dot, dash or underscore.';
    if ((!$worker || $pw !== '') && ($p = password_problem($pw))) $errors[] = $p;

    if (!$errors) {
        try {
            db()->beginTransaction();
            if ($worker) {
                q('UPDATE users SET name = ? WHERE id = ?', [$f['name'], $worker['user_id']]);
                q('UPDATE workers SET worker_code = ?, worker_type = ?, device_id = ?, assigned_area = ? WHERE id = ?',
                  [$f['worker_code'], $f['worker_type'], $f['device_id'] ?: null, $f['assigned_area'], $worker['id']]);
                if ($pw !== '') {
                    q('UPDATE users SET password_hash = ?, must_change = 1 WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $worker['user_id']]);
                }
                audit('worker_updated', "{$f['worker_code']} {$f['name']} hat=" . ($f['device_id'] ?: '-') . ($pw !== '' ? ' (password reset)' : ''));
            } else {
                q("INSERT INTO users (username, name, role, password_hash, must_change, created_at) VALUES (?, ?, 'technician', ?, 1, ?)",
                  [$f['username'], $f['name'], password_hash($pw, PASSWORD_DEFAULT), now_dt()]);
                q('INSERT INTO workers (worker_code, user_id, worker_type, device_id, assigned_area, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                  [$f['worker_code'], (int)db()->lastInsertId(), $f['worker_type'], $f['device_id'] ?: null, $f['assigned_area'], now_dt()]);
                audit('worker_created', "{$f['worker_code']} {$f['name']} hat=" . ($f['device_id'] ?: '-'));
            }
            db()->commit();
            flash($worker ? 'Worker updated.' : "Worker {$f['name']} registered. They must change the temporary password at first login.");
            redirect('workers.php');
        } catch (PDOException $e) {
            db()->rollBack();
            if ($e->getCode() !== '23000') throw $e;
            $errors[] = 'That username or worker ID is already taken.';
        }
    }
    foreach ($errors as $e) flash($e, 'error');
}

$title = $worker ? 'Edit worker' : 'Register worker';
require __DIR__ . '/includes/header.php';
?>
<h1><?= $worker ? 'Edit worker ' . h($worker['worker_code']) : 'Register worker' ?></h1>
<form class="panel" method="post" style="max-width:760px">
  <?= csrf_field() ?>
  <div class="formgrid">
    <div><label for="name">Full name</label><input type="text" id="name" name="name" value="<?= h($f['name']) ?>" required></div>
    <div><label for="worker_code">Worker ID</label><input type="text" id="worker_code" name="worker_code" value="<?= h($f['worker_code']) ?>" placeholder="W-005" required></div>
    <div><label for="worker_type">Role / trade</label>
      <select id="worker_type" name="worker_type" required><option value="">Choose...</option>
        <?php foreach (WORKER_TYPES as $k => $v): ?><option value="<?= $k ?>" <?= $f['worker_type'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?>
      </select></div>
    <div><label for="device_id">Linked hat</label>
      <select id="device_id" name="device_id"><option value="">No hat</option>
        <?php foreach ($devices as $d): ?><option value="<?= h($d['id']) ?>" <?= $f['device_id'] === $d['id'] ? 'selected' : '' ?>><?= h($d['id']) ?><?= $d['label'] ? ' - ' . h($d['label']) : '' ?></option><?php endforeach; ?>
      </select></div>
    <div style="grid-column:1/-1"><label for="assigned_area">Assigned area</label><input type="text" id="assigned_area" name="assigned_area" value="<?= h($f['assigned_area']) ?>" placeholder="e.g. Building A - Electrical room"></div>
    <?php if ($worker): ?>
      <div><label>Login username</label><input type="text" value="<?= h($worker['username']) ?>" disabled></div>
      <div><label for="password">Reset password (leave blank to keep)</label><input type="password" id="password" name="password" autocomplete="new-password" minlength="8"></div>
    <?php else: ?>
      <div><label for="username">Login username</label><input type="text" id="username" name="username" value="<?= h($f['username']) ?>" required></div>
      <div><label for="password">Temporary password (8+ characters)</label><input type="password" id="password" name="password" autocomplete="new-password" minlength="8" required></div>
    <?php endif; ?>
  </div>
  <p class="muted small">Technicians log in with this account and only see their own status and alerts. They must change a new or reset password at first login.</p>
  <p class="row"><button class="btn primary">Save</button><a class="btn" href="<?= url('workers.php') ?>">Cancel</a></p>
</form>
<?php require __DIR__ . '/includes/footer.php'; ?>
