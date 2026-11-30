<?php
// hat simulator page, supervisor lang (i-on sa SIM_ENABLED sa config.php)
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('supervisor');
if (!SIM_ENABLED) {
    http_response_code(404);
    $code = 404;
    $message = 'The simulator is turned off in config.php.';
    require __DIR__ . '/includes/error_page.php';
    exit;
}

function render_sim(): void
{
    $hats = sim_hats();
    $btn = fn($id, $act, $label, $cls = '', $tip = '') =>
        '<button class="btn sm ' . $cls . '" data-sim="' . h($act) . '" data-device="' . h($id) . '" title="' . h($tip) . '">' . h($label) . '</button>';
    ?>
    <div class="panel tablewrap"><table>
      <thead><tr><th>Hat</th><th>State</th><th>Alerts</th><th>Comms</th><th>Battery</th><th>Security tests</th></tr></thead>
      <tbody>
      <?php foreach ($hats as $hat): $id = $hat['device_id']; ?>
        <tr>
          <td class="mono"><?= h($id) ?><div class="muted small"><?= $hat['gps'] ? 'outdoor (GPS)' : 'indoor (BLE)' ?></div></td>
          <td><?= $hat['silent'] ? '<span class="badge bad">LoRa silent</span>' : '<span class="badge ok">Transmitting</span>' ?>
              <?= $hat['voice'] ? '<span class="badge ok">Voice OK</span>' : '<span class="badge bad">Voice down</span>' ?>
              <div class="small">Battery <?= (int)$hat['battery'] ?>%</div></td>
          <td class="row"><?= $btn($id, 'sos', 'SOS', 'danger') . $btn($id, 'fall', 'Fall', 'warn')
                . $btn($id, 'fall_light', 'Light bump', '', '1.4 g - below the default threshold') . $btn($id, 'cancel', "Cancel / I'm OK", 'ok') ?></td>
          <td class="row"><?= $btn($id, 'voice', 'Toggle voice') . $btn($id, 'silent', 'Toggle LoRa') ?></td>
          <td class="row"><?= $btn($id, 'battery_low', 'Low') . $btn($id, 'battery_full', 'Full') ?></td>
          <td class="row"><?= $btn($id, 'replay', 'Replay attack', '', 'Re-send the last captured frame')
                . $btn($id, 'forge', 'Forged SOS', '', 'SOS with a wrong signature') ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$hats): ?><tr><td colspan="6" class="empty">No active hats. Add some on the Devices page.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
    <?php
}

if (isset($_GET['partial'])) {
    render_sim();
    exit;
}
$title = 'Simulator';
require __DIR__ . '/includes/header.php';
?>
<h1>Hat simulator</h1>
<p class="muted">Simulated hats send signed packets every 10 s through a virtual gateway (<span class="mono">SIM-GW</span>) while any staff page is open, using the same code path as real hardware. </p>
  <!-- Turn this off in <span class="mono">config.php</span> when real hats are in use.</p> -->
<div data-live="sim.php?partial=1"><?php render_sim(); ?></div>
<div class="panel"><h2>Last result</h2><div class="keybox" id="result">-</div></div>
<script>
document.addEventListener("click", async e => {
  const b = e.target.closest("[data-sim]");
  if (!b) return;
  const r = await PH.api("POST", "api/misc.php?do=sim", { device: b.dataset.device, action: b.dataset.sim });
  document.getElementById("result").textContent = b.dataset.device + " " + b.dataset.sim + ": " + r.result;
  PH.refreshLive();
});
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
