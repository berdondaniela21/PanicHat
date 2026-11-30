<?php
// status ng hats at network. kita ng supervisor at worker pero supervisor lang pwede mag-edit ng hats
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('supervisor', 'worker');

function render_devices(bool $isSup): void
{
    $gateways = gateway_rows();
    $nodes = node_rows();
    $devices = rows('SELECT d.* FROM devices d ORDER BY d.id');
    $rejected = rows('SELECT * FROM packet_log ORDER BY id DESC LIMIT 25');
    ?>
    <div class="panel">
      <h2>Gateways</h2>
      <div class="tablewrap"><table>
        <thead><tr><th>Gateway</th><th>Status</th><th>Link</th><th>Last heard</th><th>Packets accepted</th><th>Packets rejected</th></tr></thead>
        <tbody>
        <?php foreach ($gateways as $g): ?>
          <tr><td class="mono"><?= h($g['id']) ?></td>
            <td><span class="badge <?= $g['online'] ? 'ok">Online' : 'bad">Offline' ?></span></td>
            <td class="small"><?= h($g['source']) ?></td>
            <td><?= fmt_time($g['last_seen']) ?> <span class="muted small"><?= ago($g['last_seen']) ?></span></td>
            <td><?= (int)$g['packets'] ?></td>
            <td><?= $g['rejected'] ? '<span class="badge warn">' . (int)$g['rejected'] . '</span>' : 0 ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$gateways): ?><tr><td colspan="6" class="empty">No gateway has connected yet. See README for connecting the gateway (USB, MQTT or Wi-Fi).</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div>
    <div class="panel">
      <h2>Nodes</h2>
      <p class="muted small">Supervisor node: the one the supervisor side talks to (the C3 gateway, register it as <span class="mono">C3</span> and its status follows the gateway). Repeater node: a regular node that only extends range.</p>
      <div class="tablewrap"><table>
        <thead><tr><th>Node</th><th>Type</th><th>Address</th><th>Status</th><th>Last heard</th><?= $isSup ? '<th></th>' : '' ?></tr></thead>
        <tbody>
        <?php foreach ($nodes as $n): ?>
          <tr class="<?= $n['active'] ? '' : 'inactive' ?>">
            <td class="mono"><?= h($n['id']) ?><div class="muted small"><?= h($n['label']) ?></div></td>
            <td><span class="badge <?= $n['kind'] === 'supervisor' ? '' : 'grey' ?>"><?= h(NODE_KINDS[$n['kind']]) ?></span></td>
            <td class="mono small"><?= h($n['ip'] ?: '-') ?></td>
            <td><?php if ($n['status'] === 'online'): ?><span class="badge ok">Online</span>
                <?php elseif ($n['status'] === 'offline'): ?><span class="badge bad">Offline</span>
                <?php elseif ($n['status'] === 'inactive'): ?><span class="badge grey">Deactivated</span>
                <?php else: ?><span class="badge grey">Not heard yet</span><?php endif; ?></td>
            <td><?= $n['last_seen'] ? fmt_time($n['last_seen']) . ' <span class="muted small">' . ago($n['last_seen']) . '</span>' : '<span class="muted">-</span>' ?></td>
            <?php if ($isSup): ?><td><a class="btn sm" href="<?= url('node_form.php?id=' . urlencode($n['id'])) ?>">Manage</a></td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        <?php if (!$nodes): ?><tr><td colspan="6" class="empty">No nodes registered<?= $isSup ? '. Use Register node.' : '.' ?></td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div>
    <div class="panel">
      <h2>Hats</h2>
      <div class="tablewrap"><table>
        <thead><tr><th>Hat</th><th>Battery</th><th>Last packet</th><th>Signal (RSSI / SNR)</th><th>Firmware</th><th>Communication</th><th>Warnings</th><?= $isSup ? '<th></th>' : '' ?></tr></thead>
        <tbody>
        <?php foreach ($devices as $d): $st = device_state($d); $warn = [];
            if (!$d['active']) $warn[] = '<span class="badge grey">Deactivated</span>';
            if ($st['low_battery']) $warn[] = '<span class="badge bad">Low battery</span>';
            if ($d['active'] && $st['status'] === 'offline') $warn[] = '<span class="badge bad">Lost contact</span>';
            if ($d['active'] && $st['status'] === 'never') $warn[] = '<span class="badge grey">Never reported</span>';
            $rssiClass = $d['rssi'] === null ? '' : ($d['rssi'] > -90 ? 'ok' : ($d['rssi'] > -110 ? 'warn' : 'bad')); ?>
          <tr class="<?= $d['active'] ? '' : 'inactive' ?>">
            <td class="mono"><?= h($d['id']) ?><div class="muted small"><?= h($d['label']) ?></div></td>
            <td><?= battery_html($d['battery'] === null ? null : (int)$d['battery'], $st['low_battery']) ?></td>
            <td><?= fmt_time($d['last_seen']) ?><div class="muted small"><?= ago($d['last_seen']) ?><?= $d['gateway_id'] ? ' via ' . h($d['gateway_id']) : '' ?></div></td>
            <td><?= $d['rssi'] === null ? '<span class="muted">-</span>'
                    : '<span class="badge ' . $rssiClass . '">' . round($d['rssi']) . ' dBm</span> <span class="muted small">' . ($d['snr'] !== null ? round($d['snr'], 1) . ' dB' : '') . '</span>' ?></td>
            <td class="mono"><?= h($d['firmware'] ?: '-') ?></td>
            <td><?= link_html($d, $st) ?></td>
            <td><?= $warn ? implode(' ', $warn) : '<span class="muted">-</span>' ?></td>
            <?php if ($isSup): ?><td><a class="btn sm" href="<?= url('device_form.php?id=' . urlencode($d['id'])) ?>">Manage</a></td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        <?php if (!$devices): ?><tr><td colspan="8" class="empty">No hats registered.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div>
    <div class="panel">
      <h2>Rejected packets</h2>
      <p class="muted small">Packets that failed device authentication, replay protection or validation, plus falls below the reporting threshold.</p>
      <div class="tablewrap"><table>
        <thead><tr><th>Time</th><th>Gateway</th><th>Device</th><th>Reason</th></tr></thead>
        <tbody>
        <?php foreach ($rejected as $r): ?>
          <tr><td><?= fmt_time($r['time']) ?></td><td class="mono"><?= h($r['gateway_id']) ?></td><td class="mono"><?= h($r['device_id'] ?: '?') ?></td><td><?= h($r['reason']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$rejected): ?><tr><td colspan="4" class="empty">None.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div>
    <?php
}

if (isset($_GET['partial'])) {
    render_devices($me['role'] === 'supervisor');
    exit;
}
$title = 'Devices & network';
require __DIR__ . '/includes/header.php';
?>
<div class="row between">
  <h1>Device &amp; network status</h1>
  <?php if ($me['role'] === 'supervisor'): ?><span class="row"><a class="btn" href="<?= url('node_form.php') ?>">Register node</a><a class="btn primary" href="<?= url('device_form.php') ?>">Add hat</a></span><?php endif; ?>
</div>
<div data-live="devices.php?partial=1"><?php render_devices($me['role'] === 'supervisor'); ?></div>
<?php require __DIR__ . '/includes/footer.php'; ?>
