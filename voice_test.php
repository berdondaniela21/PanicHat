<?php
// Supervisor/worker browser microphone -> ESP32-S3 speaker test.
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('supervisor', 'worker');
$title = 'Supervisor voice test';
require __DIR__ . '/includes/header.php';
?>
<section class="panel">
  <div class="row between">
    <div>
      <h1>Supervisor → Hardhat speaker test</h1>
      <p class="muted">Stream the phone or PC microphone to the ESP32-S3 and play it through the MAX98357A speaker.</p>
    </div>
    <span class="badge warn">PanicHat Wi-Fi required</span>
  </div>

  <div class="formgrid">
    <div>
      <label for="espIp">ESP32-S3 IP address</label>
      <input id="espIp" type="text" inputmode="decimal" placeholder="e.g. 192.168.4.2" autocomplete="off" value="<?= h(settings()['hat_ip']) ?>">
      <p class="muted small">Filled in automatically once the hat is heard on the C3 Wi-Fi (or read it from the S3 serial monitor).</p>
    </div>
    <div>
      <label for="micSelect">Microphone</label>
      <select id="micSelect"><option value="">Default microphone</option></select>
      <p class="muted small">Choose the phone/PC microphone to transmit.</p>
    </div>
  </div>

  <div class="row" style="margin:14px 0">
    <button class="btn primary" id="connectBtn">Connect to ESP32</button>
    <button class="btn" id="disconnectBtn" disabled>Disconnect</button>
    <span class="badge grey" id="connectionState">Disconnected</span>
  </div>

  <div class="panel" style="box-shadow:none">
    <div class="row between">
      <div>
        <h2>Microphone stream</h2>
        <p class="muted small">Hold-to-talk style: start streaming when ready, then stop when finished.</p>
      </div>
      <span class="badge grey" id="micState">Microphone off</span>
    </div>
    <label for="volume">Transmit level <strong id="volumeValue">35%</strong></label>
    <input id="volume" type="range" min="0" max="100" value="35" style="width:100%">
    <div class="row" style="margin-top:12px">
      <button class="btn ok" id="startBtn" disabled>Start microphone</button>
      <button class="btn danger" id="stopBtn" disabled>Stop microphone</button>
    </div>
    <p class="muted small" style="margin-top:12px">Audio format: 16 kHz, mono, signed 16-bit PCM. Keep the phone/PC and ESP32 on the same Wi-Fi network. Start with a low transmit level to avoid feedback.</p>
  </div>

  <div class="stats" style="margin-top:16px">
    <div class="stat"><b id="sentBytes">0 B</b><span>Audio sent</span></div>
    <div class="stat"><b id="sentPackets">0</b><span>Audio packets</span></div>
    <div class="stat"><b id="micRate">—</b><span>Microphone rate</span></div>
    <div class="stat"><b id="latency">—</b><span>Stream status</span></div>
  </div>
  <div id="voiceMessage" class="flash" role="status" aria-live="polite">Connect to the ESP32 first.</div>
</section>

<section class="panel">
  <h2>Connection checklist</h2>
  <ol>
    <li>Flash <span class="mono">firmware/c3_gateway</span> to the C3 and <span class="mono">firmware/s3_hat</span> to the S3.</li>
    <li>Join this PC to the <b>PanicHat</b> Wi-Fi and open the site as <span class="mono">http://localhost/…</span>.</li>
    <li>Wait for the hat's IP to appear above, press <b>Connect to ESP32</b>, then <b>Start microphone</b>.</li>
  </ol>
  <div class="row"><button class="btn" id="buzzBtn">Buzz hat</button><span class="muted small" id="buzzMsg"></span></div>
  <div class="row" style="margin-top:10px"><button class="btn" id="listenBtn">Listen to hat (PTT)</button><span class="muted small" id="listenMsg">Plays what the worker says while holding the PTT button.</span></div>
  <p class="muted small">Microphone access normally requires HTTPS, or localhost. If you open this site from a phone using an ordinary http:// LAN address, the browser may block microphone access. The ESP32 WebSocket receiver uses port 81 and the <span class="mono">/audio</span> path.</p>
</section>

<script src="<?= url('assets/voice-test.js') ?>"></script>
<script src="<?= url('assets/voice-listen.js') ?>"></script>
<script>
document.getElementById('buzzBtn').addEventListener('click', async () => {
  const m = document.getElementById('buzzMsg'); m.textContent = 'Sending…';
  try {
    const r = await fetch(APP.base + '/api/misc.php?do=buzz', { method: 'POST', headers: { 'X-CSRF-Token': APP.csrf }, credentials: 'same-origin', body: '{}' });
    const j = await r.json(); m.textContent = j.ok ? 'Hat should vibrate.' : 'Could not reach the hat.';
  } catch (e) { m.textContent = 'Request failed.'; }
});
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
