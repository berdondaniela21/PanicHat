<?php
// supervisor only: register a node and say whether it is the supervisor node or a regular repeater node
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('supervisor');
ensure_nodes_table();

$node = isset($_GET['id']) ? row('SELECT * FROM nodes WHERE id = ?', [$_GET['id']]) : null;
if (isset($_GET['id']) && !$node) redirect('devices.php');

$ipOk = fn(string $ip) => $ip === '' || filter_var($ip, FILTER_VALIDATE_IP) || preg_match('/^[A-Za-z0-9.-]{1,60}$/', $ip);

if (is_post()) {
    $kind = input('kind');
    $label = input('label');
    $ip = input('ip');
    if (!isset(NODE_KINDS[$kind])) {
        flash('Choose a node type.', 'error');
    } elseif (!$ipOk($ip)) {
        flash('Address must be an IP address or host name.', 'error');
    } elseif (!$node) {
        $id = input('id');
        if (!valid_id($id)) {
            flash('Node ID must be 1-32 letters, digits, dot, dash or underscore.', 'error');
        } elseif (val('SELECT COUNT(*) FROM nodes WHERE id = ?', [$id])) {
            flash('A node with that ID already exists.', 'error');
        } else {
            q('INSERT INTO nodes (id, label, kind, ip, created_at) VALUES (?, ?, ?, ?, ?)', [$id, $label, $kind, $ip ?: null, now_dt()]);
            audit('node_registered', "$id ($kind)");
            flash('Node registered.');
            redirect('devices.php');
        }
    } else {
        $id = $node['id'];
        switch (input('op')) {
            case 'save':
                q('UPDATE nodes SET label = ?, kind = ?, ip = ? WHERE id = ?', [$label, $kind, $ip ?: null, $id]);
                audit('node_updated', "$id ($kind)");
                flash('Node saved.');
                break;
            case 'toggle':
                $active = $node['active'] ? 0 : 1;
                q('UPDATE nodes SET active = ? WHERE id = ?', [$active, $id]);
                audit($active ? 'node_reactivated' : 'node_deactivated', $id);
                flash($active ? 'Node reactivated.' : 'Node deactivated.');
                break;
            case 'delete':
                q('DELETE FROM nodes WHERE id = ?', [$id]);
                audit('node_deleted', $id);
                flash('Node removed.');
                redirect('devices.php');
        }
        redirect('node_form.php?id=' . urlencode($id));
    }
    $node = $node ?: null;   // validation failed: stay on the form with what was typed
}

$title = $node ? "Node {$node['id']}" : 'Register node';
$kindNow = input('kind') ?: ($node['kind'] ?? 'repeater');
require __DIR__ . '/includes/header.php';
?>
<div class="row between">
  <h1><?= h($title) ?></h1>
  <a href="<?= url('devices.php') ?>">← Devices</a>
</div>
<form class="panel" method="post" style="max-width:560px">
  <?= csrf_field() ?><input type="hidden" name="op" value="save">
  <?php if (!$node): ?>
    <label for="id">Node ID</label>
    <input type="text" id="id" name="id" value="<?= h(input('id')) ?>" placeholder="C3" required>
    <p class="muted small">Register the C3 gateway as <span class="mono">C3</span> and its status follows the gateway automatically.</p>
  <?php else: ?>
    <p>Status: <?= $node['active'] ? '<span class="badge ok">Active</span>' : '<span class="badge grey">Deactivated</span>' ?>
       <span class="muted small">Last heard <?= fmt_dt($node['last_seen']) ?></span></p>
  <?php endif; ?>
  <label>Node type</label>
  <?php foreach (NODE_KINDS as $k => $label): ?>
    <label class="check"><input type="radio" name="kind" value="<?= $k ?>" <?= $kindNow === $k ? 'checked' : '' ?>>
      <span><b><?= h($label) ?></b> <span class="muted small"><?= $k === 'supervisor' ? '- connects the supervisor side to the hats and this site' : '- regular node that only repeats / extends range' ?></span></span></label>
  <?php endforeach; ?>
  <label for="label">Label (optional)</label>
  <input type="text" id="label" name="label" value="<?= h(input('label') !== '' ? input('label') : ($node['label'] ?? '')) ?>">
  <label for="ip">Address (optional)</label>
  <input type="text" id="ip" name="ip" value="<?= h(input('ip') !== '' ? input('ip') : ($node['ip'] ?? '')) ?>" placeholder="192.168.4.1">
  <p class="row"><button class="btn primary"><?= $node ? 'Save' : 'Register node' ?></button><a class="btn" href="<?= url('devices.php') ?>">Cancel</a></p>
</form>
<?php if ($node): ?>
<div class="panel" style="max-width:560px">
  <h2>Maintenance</h2>
  <div class="row">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="toggle">
      <button class="btn sm"><?= $node['active'] ? 'Deactivate node' : 'Reactivate node' ?></button></form>
    <form method="post" onsubmit="return confirm('Remove this node?')"><?= csrf_field() ?><input type="hidden" name="op" value="delete">
      <button class="btn sm danger">Remove node</button></form>
  </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
