<?php
// live monitor page (ito yung home page ng supervisors at workers): which hat is connected to which node
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('supervisor', 'worker');

/** badge for a node: its type + whether it is online */
function node_badges(array $n): string
{
    $kind = $n['kind'] ? '<span class="badge ' . ($n['kind'] === 'supervisor' ? '' : 'grey') . '">' . h(NODE_KINDS[$n['kind']]) . '</span> ' : '';
    $state = match ($n['status']) {
        'online' => '<span class="badge ok">Online</span>',
        'offline' => '<span class="badge bad">Offline</span>',
        'inactive' => '<span class="badge grey">Deactivated</span>',
        'never' => '<span class="badge grey">Not heard yet</span>',
        default => '<span class="badge grey">Not registered</span>',
    };
    return $kind . $state;
}

function render_monitor(): void
{
    $hats = hat_rows();
    $nodes = node_rows();
    $online = count(array_filter($hats, fn($h) => $h['state']['online']));
    $alertCount = array_sum(array_map(fn($h) => count($h['alerts']), $hats));
    $supervisors = array_values(array_filter($nodes, fn($n) => $n['kind'] === 'supervisor' && $n['active']));
    $supOnline = count(array_filter($supervisors, fn($n) => $n['status'] === 'online'));
    $perNode = [];
    foreach ($hats as $h) if ($h['node']) $perNode[$h['node']['id']][] = $h;
    ?>
    <div class="row between">
      <h1>Live monitoring</h1>
      <?php if (!$supervisors): ?><span class="badge warn">No supervisor node registered (Devices → Register node)</span><?php endif; ?>
    </div>
    <div class="stats">
      <div class="stat"><b><?= $online ?> / <?= count($hats) ?></b><span>Hats online</span></div>
      <div class="stat"><b><?= count($hats) - $online ?></b><span>Offline / no contact</span></div>
      <div class="stat <?= $alertCount ? 'alarm' : '' ?>"><b><?= $alertCount ?></b><span>Active alerts</span></div>
      <div class="stat"><b><?= $supOnline ?> / <?= count($supervisors) ?></b><span>Supervisor nodes online</span></div>
    </div>
    <div class="grid1">
      <div class="panel">
        <h2>Hat connections</h2>
        <div class="tablewrap"><table>
          <thead><tr><th>Hat</th><th>Status</th><th>Connected to</th><th>Links (Wi-Fi primary, LoRa backup)</th></tr></thead>
          <tbody>
          <?php foreach ($hats as $h): $st = $h['state']; $n = $h['node']; ?>
            <tr class="<?= $h['alerts'] ? 'hl' : '' ?>">
              <td><b class="mono"><?= h($h['id']) ?></b><?= $h['label'] ? ' <span class="muted small">' . h($h['label']) . '</span>' : '' ?>
                <?php foreach ($h['alerts'] as $a): ?>
                  <div><a class="badge bad" href="<?= url('alert.php?id=' . $a['id']) ?>"><?= $a['type'] === 'sos' ? 'SOS' : 'FALL' ?> · <?= h($a['status']) ?></a></div>
                <?php endforeach; ?></td>
              <td><?php if (settings()['ptt_hat'] === $h['id']): ?><a class="badge warn" href="<?= url('voice_test.php') ?>">Talking (PTT)</a><div></div><?php endif; ?>
                  <?php if ($st['status'] === 'online'): ?><span class="badge ok">Online</span><div class="muted small"><?= ago($h['last_seen']) ?></div>
                  <?php elseif ($st['status'] === 'never'): ?><span class="badge grey">Never seen</span>
                  <?php else: ?><span class="badge bad">Offline</span><div class="muted small">last seen <?= ago($h['last_seen']) ?></div><?php endif; ?></td>
              <td><?php if (!$n): ?><span class="muted">-</span>
                  <?php else: ?><b class="mono"><?= h($n['id']) ?></b><?= $n['label'] ? ' <span class="muted small">' . h($n['label']) . '</span>' : '' ?>
                    <div><?= node_badges($n) ?></div><?php endif; ?></td>
              <td><?= link_html($h, $st) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$hats): ?><tr><td colspan="4" class="empty">No hats registered yet. A hat appears here once it is heard by the gateway, or add it on the Devices page.</td></tr><?php endif; ?>
          </tbody>
        </table></div>
      </div>
      <div class="panel">
        <h2>Supervisor &amp; repeater nodes</h2>
        <div class="tablewrap"><table>
          <thead><tr><th>Node</th><th>Type</th><th>Status</th><th>Hats connected</th></tr></thead>
          <tbody>
          <?php foreach ($nodes as $n): $mine = $perNode[$n['id']] ?? []; ?>
            <tr class="<?= $n['active'] ? '' : 'inactive' ?>">
              <td><b class="mono"><?= h($n['id']) ?></b><?= $n['label'] ? ' <span class="muted small">' . h($n['label']) . '</span>' : '' ?></td>
              <td><?= h(NODE_KINDS[$n['kind']]) ?></td>
              <td><?= node_badges(['kind' => null] + $n) ?><?= $n['last_seen'] ? '<div class="muted small">' . ago($n['last_seen']) . '</div>' : '' ?></td>
              <td><?= $mine ? implode(', ', array_map(fn($h) => '<span class="mono">' . h($h['id']) . '</span>', $mine)) : '<span class="muted">none</span>' ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$nodes): ?><tr><td colspan="4" class="empty">No nodes registered. Use Devices → Register node.</td></tr><?php endif; ?>
          </tbody>
        </table></div>
      </div>
    </div>
    <?php
}

if (isset($_GET['partial'])) {
    render_monitor();
    exit;
}

audit('view_monitor', 'Live monitoring');
$title = 'Live monitoring';
require __DIR__ . '/includes/header.php';
echo '<div data-live="monitor.php?partial=1">';
render_monitor();
echo '</div>';
require __DIR__ . '/includes/footer.php';
