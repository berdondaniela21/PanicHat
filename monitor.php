<?php
// Live monitoring (home screen for admins and supervisors).
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('admin', 'supervisor');

function initials(string $name): string
{
    $out = '';
    foreach (preg_split('/\s+/', trim($name)) as $part) {
        $out .= mb_substr($part, 0, 1);
    }
    return mb_strtoupper(mb_substr($out, 0, 2));
}

/** Position (in % of the map) for a worker's location, or null if it can't be drawn. */
function map_position(array $loc, array &$stack): ?array
{
    if ($loc['source'] === 'ble' && $loc['beacon_x'] !== null) {
        $n = $stack[$loc['beacon_id']] = ($stack[$loc['beacon_id']] ?? -1) + 1;
        return [$loc['beacon_x'] + ($n % 3 - 1) * 3.2, $loc['beacon_y'] + 5 + intdiv($n, 3) * 6];
    }
    $b = settings()['gps_bounds'];
    if ($loc['source'] === 'gps' && $b) {
        $x = ($loc['lon'] - $b['lon_min']) / ($b['lon_max'] - $b['lon_min']) * 100;
        $y = ($b['lat_max'] - $loc['lat']) / ($b['lat_max'] - $b['lat_min']) * 100;
        if ($x >= 0 && $x <= 100 && $y >= 0 && $y <= 100) {
            return [$x, $y];
        }
    }
    return null;
}

function render_monitor(): void
{
    $workers = worker_rows();
    $gateways = gateway_rows();
    $online = count(array_filter($workers, fn($w) => $w['state']['online']));
    $alertCount = array_sum(array_map(fn($w) => count($w['alerts']), $workers));
    $lowBatt = count(array_filter($workers, fn($w) => $w['state']['low_battery']));
    ?>
    <div class="row between">
      <h1>Live monitoring</h1>
      <span class="muted small">
        <?php if (!$gateways): ?><span class="badge bad">No gateway has connected yet</span>
        <?php else: ?>Gateways:
          <?php foreach ($gateways as $g): ?><span class="badge <?= $g['online'] ? 'ok' : 'bad' ?>"><?= h($g['id']) ?> <?= $g['online'] ? 'online' : 'offline' ?></span> <?php endforeach; ?>
        <?php endif; ?>
      </span>
    </div>
    <div class="stats">
      <div class="stat"><b><?= $online ?> / <?= count($workers) ?></b><span>Workers online</span></div>
      <div class="stat"><b><?= count($workers) - $online ?></b><span>Offline / no contact</span></div>
      <div class="stat <?= $alertCount ? 'alarm' : '' ?>"><b><?= $alertCount ?></b><span>Active alerts</span></div>
      <div class="stat"><b><?= $lowBatt ?></b><span>Low battery</span></div>
    </div>
    <div class="grid2">
      <div class="panel">
        <h2>Workers</h2>
        <div class="tablewrap"><table>
          <thead><tr><th>Worker</th><th>Status</th><th>Battery</th><th>LoRa</th><th>Voice radio</th><th>Location</th></tr></thead>
          <tbody>
          <?php foreach ($workers as $w): $st = $w['state']; $loc = $w['location']; ?>
            <tr class="<?= $w['alerts'] ? 'hl' : '' ?>">
              <td><b><?= h($w['name']) ?></b> <span class="muted small"><?= h($w['worker_code']) ?></span>
                <div class="muted small"><?= h(WORKER_TYPES[$w['worker_type']] ?? $w['worker_type']) ?><?= $w['device_id'] ? ' · ' . h($w['device_id']) : '' ?></div>
                <?php foreach ($w['alerts'] as $a): ?>
                  <a class="badge bad" href="<?= url('alert.php?id=' . $a['id']) ?>"><?= $a['type'] === 'sos' ? 'SOS' : 'FALL' ?> · <?= h($a['status']) ?></a>
                <?php endforeach; ?></td>
              <td><?php if ($st['status'] === 'no_device'): ?><span class="badge grey">No hat assigned</span>
                  <?php elseif ($st['status'] === 'online'): ?><span class="badge ok">Online</span><div class="muted small"><?= ago($w['last_seen']) ?></div>
                  <?php elseif ($st['status'] === 'never'): ?><span class="badge grey">Never seen</span>
                  <?php else: ?><span class="badge bad">Offline</span><div class="muted small">last seen <?= ago($w['last_seen']) ?></div><?php endif; ?></td>
              <td><?= $w['device_id'] ? battery_html($w['battery'] === null ? null : (int)$w['battery'], $st['low_battery']) : '-' ?></td>
              <td><?= $w['device_id'] ? '<span class="badge ' . ($st['lora'] === 'ok' ? 'ok">OK' : 'bad">Down') . '</span>' : '-' ?></td>
              <td><?php if ($w['device_id']): ?>
                    <?= $st['voice'] ? '<span class="badge ' . ($st['voice'] === 'ok' ? 'ok">OK' : 'bad">Down') . '</span>' : '<span class="muted small">n/a</span>' ?>
                    <div class="small"><span class="badge <?= COMM_BADGE[$st['comm']] ?>"><?= h(COMM_LABELS[$st['comm']]) ?></span></div>
                  <?php else: ?>-<?php endif; ?></td>
              <td><?php if (!$loc): ?><span class="muted">No location yet</span>
                  <?php else: ?><?= $loc['stale'] ? '<span class="badge warn">Last known</span> ' : '' ?><?= h($loc['label']) ?>
                    <div class="muted small"><?= strtoupper($loc['source']) ?> · <?= fmt_time($loc['time']) ?> (<?= ago($loc['time']) ?>)</div><?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$workers): ?><tr><td colspan="6" class="empty">No active workers. Register workers on the Workers page.</td></tr><?php endif; ?>
          </tbody>
        </table></div>
      </div>
      <div class="panel">
        <div class="row between"><h2>Floor plan</h2><span class="muted small">Location access is logged.</span></div>
        <div class="map">
          <?php if (settings()['floorplan']): ?><img class="plan" src="<?= url('floorplan.php') ?>" alt="Floor plan"><?php endif; ?>
          <?php foreach (rows('SELECT * FROM beacons WHERE x IS NOT NULL') as $b): ?>
            <div class="room" style="left:<?= (float)$b['x'] ?>%;top:<?= (float)$b['y'] ?>%"><?= h($b['room_name']) ?></div>
          <?php endforeach; ?>
          <?php $stack = []; $unplotted = [];
          foreach ($workers as $w):
              if (!$w['location']) continue;
              $loc = $w['location'];
              $pos = map_position($loc, $stack);
              if (!$pos) { $unplotted[] = $w['name']; continue; }
              $cls = 'pin' . ($loc['source'] === 'gps' ? ' gps' : '') . ($loc['stale'] ? ' stale' : '') . ($w['alerts'] ? ' alarm' : '');
              $tip = "{$w['name']} ({$w['worker_code']})\n{$loc['label']}\n" . ($loc['stale'] ? 'Last known: ' : '') . fmt_time($loc['time']); ?>
            <div class="<?= $cls ?>" style="left:<?= round($pos[0], 2) ?>%;top:<?= round($pos[1], 2) ?>%" data-tip="<?= h($tip) ?>"><?= h(initials($w['name'])) ?></div>
          <?php endforeach; ?>
        </div>
        <div class="legend"><span>● BLE room</span><span>■ GPS</span><span style="opacity:.5">● last known (stale)</span><span style="color:#e53935">● active alert</span></div>
        <p class="muted small">
          <?= settings()['floorplan'] ? '' : 'No floor-plan image uploaded (Settings → Beacons &amp; map). ' ?>
          <?= $unplotted ? 'Not on map (unplaced beacon or GPS outside the map area): ' . h(implode(', ', $unplotted)) . '.' : '' ?>
        </p>
      </div>
    </div>
    <?php
}

if (isset($_GET['partial'])) {
    render_monitor();
    exit;
}

audit('view_locations', 'Live monitoring / map');
$title = 'Live monitoring';
require __DIR__ . '/includes/header.php';
echo '<div data-live="monitor.php?partial=1">';
render_monitor();
echo '</div>';
require __DIR__ . '/includes/footer.php';
