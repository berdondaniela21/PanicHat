// Plays the hat microphone while the worker holds PTT: ws://<hat-ip>:82 sends 16 kHz mono signed 16-bit PCM.
(() => {
  const btn = document.getElementById('listenBtn'), msg = document.getElementById('listenMsg');
  if (!btn) return;
  let ws = null, ctx = null, nextTime = 0;

  function stop(text) {
    if (ws) { const s = ws; ws = null; try { s.close(); } catch (_) {} }
    if (ctx) { ctx.close().catch(() => {}); ctx = null; }
    btn.classList.remove('on'); btn.textContent = 'Listen to hat (PTT)';
    if (text) msg.textContent = text;
  }

  function play(buf) {
    const pcm = new Int16Array(buf);
    if (!pcm.length || !ctx) return;
    const audio = ctx.createBuffer(1, pcm.length, 16000);
    const ch = audio.getChannelData(0);
    for (let i = 0; i < pcm.length; i++) ch[i] = pcm[i] / 32768;
    const src = ctx.createBufferSource();
    src.buffer = audio; src.connect(ctx.destination);
    const now = ctx.currentTime;
    if (nextTime < now + 0.05) nextTime = now + 0.12;          // small cushion against network jitter
    src.start(nextTime);
    nextTime += audio.duration;
  }

  btn.addEventListener('click', () => {
    if (ws) { stop('Stopped listening.'); return; }
    const ip = (document.getElementById('espIp') || {}).value || '';
    if (!ip) { msg.textContent = 'No hat IP yet. Wait until the hat is heard on the PanicHat Wi-Fi.'; return; }
    ctx = new (window.AudioContext || window.webkitAudioContext)();
    ctx.resume();
    nextTime = 0;
    msg.textContent = 'Connecting…';
    const s = new WebSocket('ws://' + ip + ':82');
    s.binaryType = 'arraybuffer';
    ws = s;
    s.onopen = () => { btn.classList.add('on'); btn.textContent = 'Stop listening'; msg.textContent = 'Listening. You will hear the worker while PTT is held.'; };
    s.onmessage = e => play(e.data);
    s.onerror = () => { if (ws === s) stop('Could not connect to the hat on port 82.'); };
    s.onclose = () => { if (ws === s) stop('Listening ended.'); };
  });
})();
