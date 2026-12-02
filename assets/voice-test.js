(() => {
  const $ = id => document.getElementById(id);
  const ip = $('espIp'), micSelect = $('micSelect');
  const connectBtn = $('connectBtn'), disconnectBtn = $('disconnectBtn');
  const startBtn = $('startBtn'), stopBtn = $('stopBtn');
  const state = $('connectionState'), micState = $('micState');
  const message = $('voiceMessage'), volume = $('volume');
  let socket = null, stream = null, audioContext = null, source = null, processor = null;
  let sentBytes = 0, sentPackets = 0, gain = 0.35, selectedDevice = '';

  function setMessage(text, kind = '') {
    message.textContent = text;
    message.className = 'flash' + (kind ? ' ' + kind : '');
  }
  function setConnected(yes) {
    state.textContent = yes ? 'Connected' : 'Disconnected';
    state.className = 'badge ' + (yes ? 'ok' : 'grey');
    connectBtn.disabled = yes;
    disconnectBtn.disabled = !yes;
    startBtn.disabled = !yes || !!stream;
  }
  function setMic(on) {
    micState.textContent = on ? 'Microphone streaming' : 'Microphone off';
    micState.className = 'badge ' + (on ? 'ok' : 'grey');
    startBtn.disabled = !socket || socket.readyState !== WebSocket.OPEN || on;
    stopBtn.disabled = !on;
  }
  function updateStats() {
    $('sentBytes').textContent = sentBytes < 1024 ? sentBytes + ' B' : (sentBytes / 1024).toFixed(1) + ' KB';
    $('sentPackets').textContent = sentPackets.toLocaleString();
  }
  function closeSocket() {
    stopMicrophone();
    if (socket) { try { socket.close(); } catch (_) {} socket = null; }
    setConnected(false); setMic(false);
  }

  async function loadMics() {
    if (!navigator.mediaDevices?.enumerateDevices) return;
    try {
      const devices = await navigator.mediaDevices.enumerateDevices();
      const old = micSelect.value;
      micSelect.innerHTML = '<option value="">Default microphone</option>';
      devices.filter(d => d.kind === 'audioinput').forEach((d, i) => {
        const o = document.createElement('option');
        o.value = d.deviceId; o.textContent = d.label || ('Microphone ' + (i + 1));
        micSelect.appendChild(o);
      });
      if ([...micSelect.options].some(o => o.value === old)) micSelect.value = old;
    } catch (_) {}
  }

  connectBtn.addEventListener('click', () => {
    const host = ip.value.trim();
    if (!host) { setMessage('Enter the ESP32-S3 IP address first.', 'error'); return; }
    if (!/^[a-zA-Z0-9.-]+$/.test(host)) { setMessage('Enter a valid IP address or hostname.', 'error'); return; }
    closeSocket();
    const url = `ws://${host}:81/audio`;
    setMessage('Connecting to ' + url + ' …');
    try { socket = new WebSocket(url); socket.binaryType = 'arraybuffer'; }
    catch (e) { setMessage('Could not create WebSocket: ' + e.message, 'error'); return; }
    socket.onopen = () => {
      setConnected(true);
      $('latency').textContent = 'Ready';
      setMessage('Connected. Allow microphone access and start the stream.', 'ok');
    };
    socket.onerror = () => setMessage('WebSocket connection failed. Check the ESP32 IP, Wi-Fi, port 81, and receiver firmware.', 'error');
    socket.onclose = () => {
      stopMicrophone(); socket = null; setConnected(false); setMic(false);
      $('latency').textContent = 'Offline';
      setMessage('Disconnected from ESP32.', 'error');
    };
  });
  disconnectBtn.addEventListener('click', closeSocket);

  volume.addEventListener('input', () => {
    gain = Number(volume.value) / 100;
    $('volumeValue').textContent = volume.value + '%';
  });

  function downsampleTo16k(input, inputRate) {
    if (inputRate === 16000) return input;
    const ratio = inputRate / 16000;
    const length = Math.max(1, Math.floor(input.length / ratio));
    const output = new Float32Array(length);
    for (let i = 0; i < length; i++) {
      const start = Math.floor(i * ratio);
      const end = Math.min(Math.floor((i + 1) * ratio), input.length);
      let sum = 0, count = 0;
      for (let j = start; j < end; j++) { sum += input[j]; count++; }
      output[i] = count ? sum / count : input[start] || 0;
    }
    return output;
  }

  async function startMicrophone() {
    if (!socket || socket.readyState !== WebSocket.OPEN) return;
    if (!navigator.mediaDevices?.getUserMedia) {
      setMessage('This browser cannot access the microphone. Use HTTPS or localhost and a supported browser.', 'error'); return;
    }
    try {
      const constraints = { audio: {
        deviceId: micSelect.value ? { exact: micSelect.value } : undefined,
        channelCount: 1, echoCancellation: false, noiseSuppression: false, autoGainControl: false
      }};
      stream = await navigator.mediaDevices.getUserMedia(constraints);
      await loadMics();
      audioContext = new (window.AudioContext || window.webkitAudioContext)();
      if (audioContext.state === 'suspended') await audioContext.resume();
      source = audioContext.createMediaStreamSource(stream);
      processor = audioContext.createScriptProcessor(2048, 1, 1);
      processor.onaudioprocess = event => {
        if (!socket || socket.readyState !== WebSocket.OPEN) return;
        if (socket.bufferedAmount > 256000) return; // drop audio rather than build a huge delay
        const mono = downsampleTo16k(event.inputBuffer.getChannelData(0), audioContext.sampleRate);
        const pcm = new Int16Array(mono.length);
        for (let i = 0; i < mono.length; i++) {
          const v = Math.max(-1, Math.min(1, mono[i] * gain));
          pcm[i] = v < 0 ? Math.round(v * 32768) : Math.round(v * 32767);
        }
        socket.send(pcm.buffer);
        sentBytes += pcm.byteLength; sentPackets++; updateStats();
      };
      source.connect(processor);
      // ScriptProcessor needs an output connection in some browsers. Keep it silent locally.
      const mute = audioContext.createGain(); mute.gain.value = 0;
      processor.connect(mute); mute.connect(audioContext.destination);
      $('micRate').textContent = audioContext.sampleRate + ' Hz → 16 kHz';
      setMic(true);
      setMessage('Microphone is streaming to the ESP32 speaker. Speak near the phone/PC mic.', 'ok');
    } catch (e) {
      stopMicrophone();
      setMessage('Microphone could not start: ' + e.message + '. Check browser permission and HTTPS.', 'error');
    }
  }

  function stopMicrophone() {
    if (processor) { processor.onaudioprocess = null; try { processor.disconnect(); } catch (_) {} processor = null; }
    if (source) { try { source.disconnect(); } catch (_) {} source = null; }
    if (stream) { stream.getTracks().forEach(t => t.stop()); stream = null; }
    if (audioContext) { audioContext.close().catch(() => {}); audioContext = null; }
    setMic(false);
  }
  startBtn.addEventListener('click', startMicrophone);
  stopBtn.addEventListener('click', () => {
    stopMicrophone(); setMessage('Microphone stream stopped.');
  });
  navigator.mediaDevices?.addEventListener?.('devicechange', loadMics);
  loadMics();
  setConnected(false); setMic(false); updateStats();
})();