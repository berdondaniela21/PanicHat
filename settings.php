<?php
// settings page, admin lang makakabukas
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('admin');

const TABS = ['escalation' => 'Escalation', 'fall' => 'Fall detection', 'beacons' => 'Beacons & map',
              'notifications' => 'Alerts & notifications'];
$tab = isset(TABS[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'escalation';
$uploadDir = __DIR__ . '/uploads';

function number_in(string $name, float $lo, float $hi): float
{
    $v = filter_var($_POST[$name] ?? '', FILTER_VALIDATE_FLOAT);
    if ($v === false || $v < $lo || $v > $hi) {
        throw new InvalidArgumentException(str_replace('_', ' ', $name) . " must be between $lo and $hi");
    }
    return $v;
}

if (is_post()) {
    $section = $_GET['save'] ?? '';
    $changes = [];
    try {
        switch ($section) {
            case 'escalation':
                $changes['escalation_minutes'] = number_in('escalation_minutes', 0.25, 120);
                $staff = array_map('intval', staff_ids());
                $changes['escalation_recipients'] = array_values(array_intersect(array_map('intval', $_POST['recipients'] ?? []), $staff));
                break;
            case 'fall':
                $changes['fall_threshold_g'] = number_in('fall_threshold_g', 1, 16);
                $changes['fall_cancel_seconds'] = (int)number_in('fall_cancel_seconds', 0, 300);
                break;
            case 'notifications':
                if (!in_array($_POST['sound'] ?? '', ['siren', 'beep', 'none'], true)) throw new InvalidArgumentException('choose a sound');
                $changes['sound'] = $_POST['sound'];
                foreach (['sound_repeat', 'popup_sos', 'popup_fall', 'warn_low_battery', 'warn_lost_contact', 'notify_worker_on_ack'] as $k) {
                    $changes[$k] = isset($_POST[$k]);
                }
                $changes['low_battery_pct'] = (int)number_in('low_battery_pct', 1, 90);
                $changes['offline_after_seconds'] = (int)number_in('offline_after_seconds', 15, 3600);
                $changes['location_stale_seconds'] = (int)number_in('location_stale_seconds', 15, 3600);
                $changes['location_retention_days'] = (int)number_in('location_retention_days', 1, 3650);
                break;
            case 'gps':
                if (isset($_POST['clear'])) {
                    $changes['gps_bounds'] = null;
                } else {
                    $b = [];
                    foreach (['lat_min', 'lat_max', 'lon_min', 'lon_max'] as $k) $b[$k] = number_in($k, -180, 180);
                    if ($b['lat_min'] >= $b['lat_max'] || $b['lon_min'] >= $b['lon_max']) throw new InvalidArgumentException('min values must be smaller than max values');
                    $changes['gps_bounds'] = $b;
                }
                break;
            case 'beacon':
                $id = input('id');
                $room = input('room_name');
                if (!$id || !$room || strlen($id) > 64) throw new InvalidArgumentException('beacon ID and room name are required');
                q('INSERT INTO beacons (id, room_name) VALUES (?, ?) ON DUPLICATE KEY UPDATE room_name = VALUES(room_name)', [$id, $room]);
                audit('beacon_saved', "$id -> $room");
                flash("Beacon $id mapped to $room.");
                redirect("settings.php?tab=beacons");
            case 'beacon_delete':
                q('DELETE FROM beacons WHERE id = ?', [input('id')]);
                audit('beacon_deleted', input('id'));
                flash('Beacon removed.');
                redirect("settings.php?tab=beacons");
            case 'floorplan':
                $old = settings()['floorplan'];
                $name = null;
                if (!isset($_POST['remove'])) {
                    $file = $_FILES['floorplan'] ?? null;
                    $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
                    $isImage = $file && $file['error'] === UPLOAD_ERR_OK && @getimagesize($file['tmp_name']);
                    if (!$isImage || !in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) throw new InvalidArgumentException('upload a PNG, JPG or WebP image');
                    $name = 'floorplan-' . time() . ".$ext";
                    move_uploaded_file($file['tmp_name'], "$uploadDir/$name");
                }
                if ($old && is_file("$uploadDir/$old")) unlink("$uploadDir/$old");
                $changes['floorplan'] = $name;
                break;
            default:
                redirect('settings.php');
        }
    } catch (InvalidArgumentException $e) {
        flash('Not saved: ' . $e->getMessage() . '.', 'error');
        redirect("settings.php?tab=$tab");
    }
    foreach ($changes as $k => $v) set_setting($k, $v);
    audit('settings_changed', "$section: " . json_encode($changes));
    flash('Settings saved.');
    redirect("settings.php?tab=$tab");
}

$s = settings();
$staff = rows("SELECT id, name, role FROM users WHERE active = 1 AND role IN ('admin', 'supervisor') ORDER BY name");
$beacons = rows('SELECT * FROM beacons ORDER BY room_name');
$chk = fn($k) => $s[$k] ? 'checked' : '';
$title = 'Settings';
require __DIR__ . '/includes/header.php';
?>
<h1>Settings</h1>
<nav class="tabs">
  <?php foreach (TABS as $k => $label): ?><a class="<?= $tab === $k ? 'on' : '' ?>" href="<?= url("settings.php?tab=$k") ?>"><?= h($label) ?></a><?php endforeach; ?>
</nav>

<?php if ($tab === 'escalation'): ?>
<form class="panel" method="post" action="?tab=escalation&save=escalation" style="max-width:640px">
  <?= csrf_field() ?>
  <h2>Escalation</h2>
  <label for="em">Escalate if an alert is not acknowledged within (minutes)</label>
  <input type="number" id="em" name="escalation_minutes" step="0.25" min="0.25" max="120" value="<?= h($s['escalation_minutes']) ?>">
  <label>Designated safety officers (notified on escalation)</label>
  <?php foreach ($staff as $u): ?>
    <label class="check"><input type="checkbox" name="recipients[]" value="<?= $u['id'] ?>" <?= in_array((int)$u['id'], array_map('intval', $s['escalation_recipients']), true) ? 'checked' : '' ?>> <?= h($u['name']) ?> <span class="muted small">(<?= h($u['role']) ?>)</span></label>
  <?php endforeach; ?>
  <p class="muted small">If nobody is selected, escalations go to every admin.</p>
  <p><button class="btn primary">Save</button></p>
</form>

<?php elseif ($tab === 'fall'): ?>
<form class="panel" method="post" action="?tab=fall&save=fall" style="max-width:640px">
  <?= csrf_field() ?>
  <h2>Fall detection</h2>
  <label for="ft">Reporting threshold: ignore falls with peak impact below (g)</label>
  <input type="number" id="ft" name="fall_threshold_g" step="0.1" min="1" max="16" value="<?= h($s['fall_threshold_g']) ?>">
  <label for="fc">Cancellation window (seconds)</label>
  <input type="number" id="fc" name="fall_cancel_seconds" min="0" max="300" value="<?= h($s['fall_cancel_seconds']) ?>">
  <p class="muted small">A suspected fall is listed straight away but only pops up and sounds after this window, so the worker can press cancel on the hat if they are fine. Ignored falls appear under Devices → Rejected packets. SOS alerts are never delayed.</p>
  <p><button class="btn primary">Save</button></p>
</form>

<?php elseif ($tab === 'beacons'): ?>
<div class="grid2">
  <div class="panel">
    <h2>BLE beacon → room mapping</h2>
    <table>
      <thead><tr><th>Beacon ID</th><th>Room</th><th>On map</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($beacons as $b): ?>
        <tr>
          <td class="mono"><?= h($b['id']) ?></td><td><?= h($b['room_name']) ?></td>
          <td><?= $b['x'] !== null ? '<span class="badge ok">' . round($b['x']) . '%, ' . round($b['y']) . '%</span>' : '<span class="badge grey">not placed</span>' ?></td>
          <td class="row">
            <form method="post" action="?tab=beacons&save=beacon_delete" onsubmit="return confirm('Remove this beacon?')">
              <?= csrf_field() ?><input type="hidden" name="id" value="<?= h($b['id']) ?>"><button class="btn sm">Remove</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$beacons): ?><tr><td colspan="4" class="empty">No beacons mapped yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
    <form method="post" action="?tab=beacons&save=beacon" class="formgrid">
      <?= csrf_field() ?>
      <div><label for="bid">Beacon ID (as reported by the hat)</label><input type="text" id="bid" name="id" required></div>
      <div><label for="room">Room name</label><input type="text" id="room" name="room_name" required></div>
      <p><button class="btn primary">Add / rename beacon</button></p>
    </form>
  </div>
  <div class="panel">
    <h2>Floor plan</h2>
    <div class="map" id="map">
      <?php if ($s['floorplan']): ?><img class="plan" src="<?= url('floorplan.php') ?>" alt="Floor plan"><?php endif; ?>
      <?php foreach ($beacons as $b): if ($b['x'] === null) continue; ?>
        <div class="room" style="left:<?= (float)$b['x'] ?>%;top:<?= (float)$b['y'] ?>%"><?= h($b['room_name']) ?></div>
      <?php endforeach; ?>
    </div>
    <form method="post" action="?tab=beacons&save=floorplan" enctype="multipart/form-data" class="row" style="margin-top:12px">
      <?= csrf_field() ?>
      <input type="file" name="floorplan" accept=".png,.jpg,.jpeg,.webp">
      <button class="btn sm primary">Upload plan</button>
      <?php if ($s['floorplan']): ?><button class="btn sm" name="remove" value="1">Remove plan</button><?php endif; ?>
    </form>
    <form method="post" action="?tab=beacons&save=gps">
      <?= csrf_field() ?>
      <h2 style="margin-top:16px">GPS area shown by the map</h2>
      <p class="muted small">Outdoor (GPS) workers are drawn on the plan when it covers this area: top edge = max latitude, left edge = min longitude.</p>
      <?php $b = $s['gps_bounds'] ?: []; ?>
      <div class="formgrid">
        <div><label for="lat_min">Min latitude (bottom)</label><input type="number" step="any" id="lat_min" name="lat_min" value="<?= h($b['lat_min'] ?? '') ?>"></div>
        <div><label for="lat_max">Max latitude (top)</label><input type="number" step="any" id="lat_max" name="lat_max" value="<?= h($b['lat_max'] ?? '') ?>"></div>
        <div><label for="lon_min">Min longitude (left)</label><input type="number" step="any" id="lon_min" name="lon_min" value="<?= h($b['lon_min'] ?? '') ?>"></div>
        <div><label for="lon_max">Max longitude (right)</label><input type="number" step="any" id="lon_max" name="lon_max" value="<?= h($b['lon_max'] ?? '') ?>"></div>
      </div>
      <p class="row"><button class="btn primary">Save GPS area</button><?php if ($b): ?><button class="btn" name="clear" value="1">Clear</button><?php endif; ?></p>
    </form>
  </div>
</div>

<?php elseif ($tab === 'notifications'): ?>
<form class="panel" method="post" action="?tab=notifications&save=notifications" style="max-width:720px">
  <?= csrf_field() ?>
  <h2>Alert sounds</h2>
  <label for="sound">Sound for new alerts</label>
  <select id="sound" name="sound">
    <?php foreach (['siren' => 'Siren', 'beep' => 'Beeps', 'none' => 'Silent'] as $k => $v): ?><option value="<?= $k ?>" <?= $s['sound'] === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
  </select>
  <label class="check"><input type="checkbox" name="sound_repeat" <?= $chk('sound_repeat') ?>> Keep sounding every 5 s until acknowledged</label>
  <p><button class="btn sm" type="button" onclick="PH.playAlarm(false, document.getElementById('sound').value)">Test sound</button></p>
  <h2>Notification rules</h2>
  <label class="check"><input type="checkbox" name="popup_sos" <?= $chk('popup_sos') ?>> Pop-up for SOS alerts</label>
  <label class="check"><input type="checkbox" name="popup_fall" <?= $chk('popup_fall') ?>> Pop-up for suspected falls</label>
  <label class="check"><input type="checkbox" name="warn_low_battery" <?= $chk('warn_low_battery') ?>> Warn supervisors about low battery</label>
  <label class="check"><input type="checkbox" name="warn_lost_contact" <?= $chk('warn_lost_contact') ?>> Warn supervisors about lost contact</label>
  <label class="check"><input type="checkbox" name="notify_worker_on_ack" <?= $chk('notify_worker_on_ack') ?>> Notify the technician when their alert is acknowledged</label>
  <div class="formgrid">
    <div><label for="lb">Low battery below (%)</label><input type="number" id="lb" name="low_battery_pct" min="1" max="90" value="<?= h($s['low_battery_pct']) ?>"></div>
    <div><label for="oa">Offline / lost contact after (s without packets)</label><input type="number" id="oa" name="offline_after_seconds" min="15" max="3600" value="<?= h($s['offline_after_seconds']) ?>"></div>
    <div><label for="ls">Location is "last known" after (s)</label><input type="number" id="ls" name="location_stale_seconds" min="15" max="3600" value="<?= h($s['location_stale_seconds']) ?>"></div>
    <div><label for="lr">Keep location history for (days)</label><input type="number" id="lr" name="location_retention_days" min="1" max="3650" value="<?= h($s['location_retention_days']) ?>"></div>
  </div>
  <p><button class="btn primary">Save</button></p>
</form>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
