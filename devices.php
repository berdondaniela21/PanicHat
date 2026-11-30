<?php
// status ng hats at network. kita ng admin at supervisor pero admin lang pwede mag-edit ng hats
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('admin', 'supervisor');

function render_devices(bool $isAdmin): void
{
    $gateways = gateway_rows();
    $devices = rows('SELECT d.*, w.worker_code, u.name AS worker_name FROM devices d
                     LEFT JOIN workers w ON w.device_id = d.id AND w.active = 1
                     LEFT JOIN users u ON u.id = w.user_id ORDER BY d.id');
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
      <h2>Hats</h2>
      <div class="tablewrap"><table>
        <thead><tr><th>Device</th><th>Worker</th><th>Battery</th><th>Last packet</th><th>Signal (RSSI / SNR)</th><th>Firmware</th><th>Communication</th><th>Warnings</th><?= $isAdmin ? '<th></th>' : '' ?></tr></thead>
        <tbody>
        <?php foreach ($devices as $d): $st = device_state($d); $warn = [];
            if (!$d['active']) $warn[] = '<span class="badge grey">Deactivated</span>';
            if ($st['low_battery']) $warn[] = '<span class="badge bad">Low battery</span>';
            if ($d['active'] && $st['status'] === 'offline') $warn[] = '<span class="badge bad">Lost contact</span>';
            if ($d['active'] && $st['status'] === 'never') $warn[] = '<span class="badge grey">Never reported</span>';
            $rssiClass = $d['rssi'] === null ? '' : ($d['rssi'] > -90 ? 'ok' : ($d['rssi'] > -110 ? 'warn' : 'bad')); ?>
          <tr class="<?= $d['active'] ? '' : 'inactive' ?>">
            <td class="mono"><?= h($d['id']) ?><div class="muted small"><?= h($d['label']) ?></div></td>
            <td><?= $d['worker_name'] ? h($d['worker_name']) . ' <span class="muted small">' . h($d['worker_code']) . '</span>' : '<span class="muted">Unassigned</span>' ?></td>
            <td><?= battery_html($d['battery'] === null ? null : (int)$d['battery'], $st['low_battery']) ?></td>
            <td><?= fmt_time($d['last_seen']) ?><div class="muted small"><?= ago($d['last_seen']) ?><?= $d['gateway_id'] ? ' via ' . h($d['gateway_id']) : '' ?></div></td>
            <td><?= $d['rssi'] === null ? '<span class="muted">-</span>'
                    : '<span class="badge ' . $rssiClass . '">' . round($d['rssi']) . ' dBm</span> <span class="muted small">' . ($d['snr'] !== null ? round($d['snr'], 1) . ' dB' : '') . '</span>' ?></td>
            <td class="mono"><?= h($d['firmware'] ?: '-') ?></td>
            <td><span class="badge <?= COMM_BADGE[$st['comm']] ?>"><?= h(COMM_LABELS[$st['comm']]) ?></span></td>
            <td><?= $warn ? implode(' ', $warn) : '<span class="muted">-</span>' ?></td>
            <?php if ($isAdmin): ?><td><a class="btn sm" href="<?= url('device_form.php?id=' . urlencode($d['id'])) ?>">Manage</a></td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        <?php if (!$devices): ?><tr><td colspan="9" class="empty">No hats registered.</td></tr><?php endif; ?>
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
    render_devices($me['role'] === 'admin');
    exit;
}
$title = 'Devices & network';
require __DIR__ . '/includes/header.php';
?>
<div class="row between">
  <h1>Device &amp; network status</h1>
  <?php if ($me['role'] === 'admin'): ?><a class="btn primary" href="<?= url('device_form.php') ?>">Add hat</a><?php endif; ?>
</div>
<div data-live="devices.php?partial=1"><?php render_devices($me['role'] === 'admin'); ?></div>
<?php require __DIR__ . '/includes/footer.php'; ?>
