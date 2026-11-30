/* ito yung javascript na gamit ng lahat ng pages. lagi niyang chinecheck yung server kung may bago,
   siya rin nagpapakita ng alarm pop-up, nagpapatunog, at nagpapakita ng toast messages.
   PHP gumagawa ng pages pero kung may data-live="page.php?partial=1", kusa siyang nagre-reload
   pag sinabi ng server na may nagbago. low-key automatic na siya */
(function () {
  "use strict";
  const APP = window.APP || {};
  const STAFF = APP.role === "supervisor" || APP.role === "worker";
  const POLL_MS = 1000;

  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  }
  async function api(method, path, body) {
    const opts = { method, headers: { "X-CSRF-Token": APP.csrf, Accept: "application/json" }, credentials: "same-origin" };
    if (body !== undefined) { opts.headers["Content-Type"] = "application/json"; opts.body = JSON.stringify(body); }
    const res = await fetch(APP.base + "/" + path, opts);
    if (res.status === 401) { location.href = APP.base + "/login.php"; throw new Error("Login required"); }
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || ("Request failed (" + res.status + ")"));
    return data;
  }

  // ------------------------------------------------------------ toasts (yung maliit na message sa gilid)
  function toast(text, kind) {
    const box = document.getElementById("toasts");
    if (!box) return;
    const el = document.createElement("div");
    el.className = "toast " + (kind || "");
    el.textContent = text;
    box.appendChild(el);
    setTimeout(() => el.remove(), kind === "escalation" ? 20000 : 8000);
  }

  // ------------------------------------------------------------ sounds (Web Audio lang, no need na ng mp3 files, sana all)
  let audioCtx = null;
  function ctx() {
    if (!audioCtx) { try { audioCtx = new (window.AudioContext || window.webkitAudioContext)(); } catch (e) { return null; } }
    return audioCtx;
  }
  function unlockAudio() {
    const c = ctx();
    if (c && c.state === "suspended") c.resume();
    const bar = document.getElementById("soundbar");
    if (bar) bar.classList.remove("show");
  }
  document.addEventListener("click", unlockAudio);
  document.addEventListener("keydown", unlockAudio);

  function tone(freq, start, dur, type) {
    const c = ctx(); if (!c) return;
    const o = c.createOscillator(), g = c.createGain();
    o.type = type || "square"; o.frequency.setValueAtTime(freq, c.currentTime + start);
    g.gain.setValueAtTime(0.0001, c.currentTime + start);
    g.gain.exponentialRampToValueAtTime(0.25, c.currentTime + start + 0.02);
    g.gain.exponentialRampToValueAtTime(0.0001, c.currentTime + start + dur);
    o.connect(g).connect(c.destination); o.start(c.currentTime + start); o.stop(c.currentTime + start + dur + 0.05);
  }
  function playAlarm(soft, kindOverride) {
    const kind = kindOverride || (APP.settings || {}).sound;
    if (kind === "none") return;
    const c = ctx(); if (!c) return;
    if (c.state === "suspended") { c.resume(); const bar = document.getElementById("soundbar"); if (bar) bar.classList.add("show"); }
    if (soft) { tone(880, 0, 0.15, "sine"); tone(1320, 0.18, 0.2, "sine"); return; }
    if (kind === "beep") { for (let i = 0; i < 3; i++) tone(1000, i * 0.3, 0.18); return; }
    for (let i = 0; i < 4; i++) { tone(700, i * 0.5, 0.25, "sawtooth"); tone(1100, i * 0.5 + 0.25, 0.25, "sawtooth"); }
  }

  // ------------------------------------------------------------ yung malaking alarm pop-up (staff lang)
  const seen = new Set();
  let lastRepeat = 0;
  function renderAlarm(list) {
    const overlay = document.getElementById("alarm");
    if (!overlay) return;
    if (!list.length) { overlay.classList.remove("show"); return; }
    overlay.querySelector(".items").innerHTML = list.map(a => `
      <div class="item">
        <h3>${esc(a.type_label)} ${a.status === "ESCALATED" ? '<span class="badge bad">ESCALATED</span>' : ""}</h3>
        <dl>
          <dt>Hat</dt><dd><b>${esc(a.device_id)}</b></dd>
          <dt>Location</dt><dd>${esc(a.location)}${a.loc_time ? ` <span class="muted small">at ${esc(a.loc_time)}</span>` : ""}</dd>
          <dt>Time</dt><dd>${esc(a.triggered_at)} <span class="muted small">(${esc(a.ago)})</span></dd>
          ${a.worker_ok_at ? '<dt>Wearer</dt><dd><span class="badge ok">Says "I\'m OK"</span></dd>' : ""}
        </dl>
        <div class="row">
          <button class="btn danger" data-act="acknowledge" data-id="${a.id}">Acknowledge</button>
          <button class="btn warn" data-act="responding" data-id="${a.id}">Responding</button>
          <a class="btn" href="${APP.base}/alert.php?id=${a.id}">Details</a>
        </div>
      </div>`).join("");
    overlay.classList.add("show");
  }
  function handleAlarms(list) {
    renderAlarm(list);
    if (!list.length) return;
    const fresh = list.some(a => !seen.has(a.id + a.status));
    list.forEach(a => seen.add(a.id + a.status));
    const now = Date.now();
    if (fresh || ((APP.settings || {}).sound_repeat && now - lastRepeat >= 5000)) {
      playAlarm();
      lastRepeat = now;
    }
  }

  // para gumana yung alert buttons kahit saan sa page, example <button data-act="acknowledge" data-id="5">
  document.addEventListener("click", async e => {
    const btn = e.target.closest("[data-act]");
    if (!btn) return;
    const action = btn.dataset.act;
    let note = null;
    const noteBox = document.getElementById("note");
    if (noteBox) note = noteBox.value.trim();
    if (action === "note" && !note) {
      note = prompt("Add a note to alert #" + btn.dataset.id);
      if (!note) return;
    } else if (!noteBox && (action === "resolve" || action === "false_alarm")) {
      note = prompt((action === "resolve" ? "Resolve" : "Mark as false alarm") + " alert #" + btn.dataset.id + ". Optional note:", "");
      if (note === null) return;
    }
    btn.disabled = true;
    try {
      await api("POST", "api/alert_action.php", { id: Number(btn.dataset.id), action, note });
      if (btn.dataset.reload !== undefined) { location.reload(); return; }
    } catch (err) { toast(err.message, "warning"); }
    btn.disabled = false;
    poll(true);
  });

  // ------------------------------------------------------------ mga part ng page na kusang nag-a-update
  async function refreshLive() {
    for (const el of document.querySelectorAll("[data-live]")) {
      try {
        const res = await fetch(APP.base + "/" + el.dataset.live, { credentials: "same-origin" });
        if (res.ok) el.innerHTML = await res.text();
      } catch (e) { /* pag nag-fail, keep lang yung dati, chill */ }
    }
  }

  // ------------------------------------------------------------ every few seconds tinatanong yung server kung may bago
  let stamp = null, lastNotif = null, lastLive = 0, failures = 0;
  function setLive(ok) {
    const el = document.getElementById("live");
    if (!el) return;
    el.className = "live " + (ok ? "ok" : "bad");
    el.textContent = ok ? "Live" : "Reconnecting...";
    el.title = ok ? "Receiving live updates" : "Lost connection to the server - data may be out of date";
  }
  async function poll(force) {
    let d;
    try {
      d = await api("GET", "api/poll.php?since=" + (lastNotif == null ? -1 : lastNotif));
      failures = 0; setLive(true);
    } catch (e) {
      if (++failures >= 2) setLive(false);
      return;
    }
    // bagong notifications
    const n = document.getElementById("notifCount");
    if (n) { n.textContent = d.unread || ""; n.dataset.n = d.unread; }
    if (lastNotif != null) {
      d.new_notifications.forEach(x => {
        toast(x.text, x.kind);
        if (x.kind === "ack") playAlarm(true);
        if (x.kind === "escalation") playAlarm();
      });
    }
    lastNotif = d.last_notification_id;
    // alarms (pang-staff lang)
    if (STAFF) {
      const c = document.getElementById("alertCount");
      if (c) { c.textContent = d.active_count || ""; c.dataset.n = d.active_count; }
      handleAlarms(d.needs_ack || []);
    }
    // i-reload yung mga live na part ng page
    const now = Date.now();
    if (force || d.stamp !== stamp || now - lastLive > 10000) {
      if (stamp !== null || force) await refreshLive();
      stamp = d.stamp; lastLive = now;
    }
  }

  window.PH = { api, toast, playAlarm, refreshLive, esc };

  document.addEventListener("DOMContentLoaded", () => {
    if (!APP.role) return;
    poll();
    setInterval(poll, POLL_MS);
    window.addEventListener("focus", () => poll(true));
    document.addEventListener("visibilitychange", () => {
      if (!document.hidden) poll(true);
    });
  });
})();
