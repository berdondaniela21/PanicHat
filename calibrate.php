<?php
// supervisor lang: i-calibrate yung motion sensor ng hat na naka-connect sa C3 gateway
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('supervisor');
$hats = rows('SELECT id, label FROM devices WHERE active = 1 ORDER BY id');
$title = 'Hat calibration';
require __DIR__ . '/includes/header.php';
?>
<h1>Calibrate a hat</h1>
<div class="panel" style="max-width:760px">
  <?php if (!$hats): ?>
    <p class="badge warn">No hats registered</p>
    <p>Register a hat on the <a href="<?= url('devices.php') ?>">Devices</a> page first.</p>
  <?php else: ?>
    <label for="calHat">Hat to calibrate</label>
    <select id="calHat">
      <?php foreach ($hats as $d): ?><option value="<?= h($d['id']) ?>"><?= h($d['id']) ?><?= $d['label'] ? ' - ' . h($d['label']) : '' ?></option><?php endforeach; ?>
    </select>
    <p>Calibrate with the hat worn in its normal position. The sensor measures gravity and movement, so the hat does not need to be placed on a table. The hat must be the one currently connected to the C3 gateway.</p>
    <ol class="steps">
      <li><b>Put the hat on the wearer correctly.</b><br>Adjust the fit and strap the way it is normally used.</li>
      <li><b>Wearer sits or stands in a safe, comfortable position.</b><br>Head facing naturally forward. Do not deliberately tilt or rotate it.</li>
      <li><b>Start calibration.</b><br>Press the button below, then the wearer stays completely still for about 2 seconds. No talking, walking, or touching the hat.</li>
      <li><b>Wait for the vibration result.</b><br>Two short vibrations mean calibration succeeded. Five quick vibrations mean it failed; get still and try again. One long vibration means the hat received the command.</li>
    </ol>
    <div class="row" style="align-items:center;gap:12px;flex-wrap:wrap">
      <button class="btn primary" id="calibrateHat" type="button">Start calibration</button>
      <span id="calibrateStatus" class="muted" aria-live="polite">Ready when you are.</span>
    </div>
    <p class="muted small">Calibration updates the motion sensor's baseline stored on the hat. It does not change SOS sensitivity or the fall-detection thresholds.</p>
    <p class="muted small">Safety: calibration is not a diagnostic or proof that fall detection will work. Test the system safely before relying on it.</p>
  <?php endif; ?>
</div>
<style>
.steps{padding-left:1.4rem}.steps li{padding:.45rem 0 .65rem .25rem}.steps li::marker{font-weight:700;color:var(--accent)}
</style>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const btn = document.getElementById('calibrateHat');
  if (!btn) return;
  const status = document.getElementById('calibrateStatus');
  btn.addEventListener('click', async () => {
    const hat = document.getElementById('calHat').value;
    if (!confirm('Hat ' + hat + ' is worn and the wearer can stay completely still for 2 seconds. Start calibration?')) return;
    btn.disabled = true;
    status.textContent = 'Sending calibration command…';
    try {
      const result = await PH.api('POST', 'api/calibrate.php', { device_id: hat });
      status.textContent = result.message + ' Watch for two short vibrations (success) or five quick vibrations (failure).';
      PH.toast('Calibration command sent.', 'success');
    } catch (err) {
      status.textContent = err.message;
      PH.toast(err.message, 'warning');
    } finally {
      btn.disabled = false;
    }
  });
});
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
