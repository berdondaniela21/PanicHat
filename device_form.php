<?php
// admin lang. dito mag-add ng bagong hat or mag-edit (label, key, counter, i-off)
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('admin');

$device = isset($_GET['id']) ? row('SELECT * FROM devices WHERE id = ?', [$_GET['id']]) : null;
if (isset($_GET['id']) && !$device) redirect('devices.php');

if (is_post()) {
    if (!$device) {
        $id = input('id');
        if (!valid_id($id)) {
            flash('Device ID must be 1-32 letters, digits, dot, dash or underscore.', 'error');
        } elseif (val('SELECT COUNT(*) FROM devices WHERE id = ?', [$id])) {
            flash('A hat with that ID already exists.', 'error');
        } else {
            q('INSERT INTO devices (id, label, secret, created_at) VALUES (?, ?, ?, ?)',
              [$id, input('label'), bin2hex(random_bytes(16)), now_dt()]);
            audit('device_created', $id);
            flash('Hat added. Flash the key below into the hat firmware.');
            redirect('device_form.php?id=' . urlencode($id));
        }
    } else {
        $id = $device['id'];
        switch (input('op')) {
            case 'save':
                q('UPDATE devices SET label = ? WHERE id = ?', [input('label'), $id]);
                audit('device_updated', $id);
                flash('Hat saved.');
                break;
            case 'rotate':
                q('UPDATE devices SET secret = ? WHERE id = ?', [bin2hex(random_bytes(16)), $id]);
                audit('device_key_rotated', $id);
                flash('New key generated. The hat must be re-flashed with it before it can report again.');
                break;
            case 'reset_counter':
                q('UPDATE devices SET last_ctr = 0 WHERE id = ?', [$id]);
                audit('device_counter_reset', $id);
                flash('Message counter reset (only do this after re-flashing a hat).');
                break;
            case 'toggle':
                $active = $device['active'] ? 0 : 1;
                q('UPDATE devices SET active = ? WHERE id = ?', [$active, $id]);
                if (!$active) q('UPDATE workers SET device_id = NULL WHERE device_id = ?', [$id]);
                audit($active ? 'device_reactivated' : 'device_deactivated', $id);
                flash($active ? 'Hat reactivated.' : 'Hat deactivated and unlinked from its worker.');
                break;
        }
        redirect('device_form.php?id=' . urlencode($id));
    }
}

$worker = $device ? row('SELECT w.worker_code, u.name FROM workers w JOIN users u ON u.id = w.user_id WHERE w.device_id = ?', [$device['id']]) : null;
$title = $device ? "Hat {$device['id']}" : 'Add hat';
require __DIR__ . '/includes/header.php';
?>
<div class="row between">
  <h1><?= h($title) ?></h1>
  <a href="<?= url('devices.php') ?>">← Devices</a>
</div>
<?php if (!$device): ?>
<form class="panel" method="post" style="max-width:560px">
  <?= csrf_field() ?>
  <label for="id">Device ID (must match DEVICE_ID in the hat firmware)</label>
  <input type="text" id="id" name="id" value="<?= h(input('id')) ?>" placeholder="HAT-005" required>
  <label for="label">Label (optional)</label>
  <input type="text" id="label" name="label" value="<?= h(input('label')) ?>">
  <p class="muted small">A random authentication key is generated for the hat. You will see it on the next page.</p>
  <p class="row"><button class="btn primary">Add hat</button><a class="btn" href="<?= url('devices.php') ?>">Cancel</a></p>
</form>
<?php else: ?>
<div class="grid2">
  <form class="panel" method="post">
    <?= csrf_field() ?><input type="hidden" name="op" value="save">
    <h2>Details</h2>
    <dl class="kv">
      <dt>Status</dt><dd><?= $device['active'] ? '<span class="badge ok">Active</span>' : '<span class="badge grey">Deactivated</span>' ?></dd>
      <dt>Worker</dt><dd><?= $worker ? h($worker['name']) . ' (' . h($worker['worker_code']) . ')' : '<span class="muted">Unassigned - link it on the Workers page</span>' ?></dd>
      <dt>Firmware</dt><dd class="mono"><?= h($device['firmware'] ?: '-') ?></dd>
      <dt>Last packet</dt><dd><?= fmt_dt($device['last_seen']) ?></dd>
      <dt>Message counter</dt><dd class="mono"><?= (int)$device['last_ctr'] ?></dd>
    </dl>
    <label for="label">Label</label>
    <input type="text" id="label" name="label" value="<?= h($device['label']) ?>">
    <p><button class="btn primary">Save</button></p>
  </form>
  <div>
    <div class="panel">
      <h2>Authentication key</h2>
      <p class="muted small">The hat signs every LoRa message with this key (HMAC-SHA256). Keep it secret. Put it in the hat firmware as <span class="mono">DEVICE_KEY</span>.</p>
      <details><summary>Show key</summary><div class="keybox"><?= h($device['secret']) ?></div></details>
      <form method="post" onsubmit="return confirm('Generate a new key? The hat will be rejected until it is re-flashed with the new key.')" style="margin-top:10px">
        <?= csrf_field() ?><input type="hidden" name="op" value="rotate"><button class="btn sm warn">Generate new key</button>
      </form>
    </div>
    <div class="panel">
      <h2>Maintenance</h2>
      <form method="post" onsubmit="return confirm('Reset the replay-protection counter? Only do this after re-flashing or replacing the hat.')">
        <?= csrf_field() ?><input type="hidden" name="op" value="reset_counter">
        <p><button class="btn sm">Reset message counter</button> <span class="muted small">Needed if a hat lost its stored counter.</span></p>
      </form>
      <form method="post" onsubmit="return confirm('<?= $device['active'] ? 'Deactivate this hat? Its messages will be rejected and it is unlinked from its worker.' : 'Reactivate this hat?' ?>')">
        <?= csrf_field() ?><input type="hidden" name="op" value="toggle">
        <p><button class="btn sm <?= $device['active'] ? 'danger' : '' ?>"><?= $device['active'] ? 'Deactivate hat' : 'Reactivate hat' ?></button></p>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
