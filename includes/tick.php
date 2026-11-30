<?php
// mga bagay na kailangan paulit-ulit gawin. hindi kaya ng PHP mag-run sa background kaya pinapatakbo natin
// to tuwing nagche-check ng updates yung page (every few seconds lang max) at sa gateway bridge loop:
//   - ginagawang totoong alert yung fall pag tapos na yung cancel time (pop-up + sound)
//   - ine-escalate yung alerts na walang nag-acknowledge on time
//   - nagwa-warn pag tumigil mag-send yung hat
//   - binubura yung lumang location history
//   - pinapa-send ng heartbeat yung fake hats (pag naka-on yung simulator)

const TICK_MIN_SECONDS = 2;

function maybe_tick(): void
{
    // GET_LOCK para hindi siya tumakbo ng dalawang beses nang sabay
    if (!val("SELECT GET_LOCK('panichat_tick', 0)")) {
        return;
    }
    try {
        if (time() - (int)settings(true)['tick_last'] >= TICK_MIN_SECONDS) {
            set_setting('tick_last', time());
            tick();
        }
    } finally {
        q("SELECT RELEASE_LOCK('panichat_tick')");
    }
}

function tick(): void
{
    c3_sync();
    $s = settings();
    $now = now_dt();

    // pag walang nag-cancel ng fall on time, real alert na siya
    foreach (rows("SELECT id FROM alerts WHERE status = 'NEW' AND announced = 0 AND visible_after <= ?", [$now]) as $r) {
        q('UPDATE alerts SET announced = 1 WHERE id = ?', [$r['id']]);
        add_event((int)$r['id'], 'Cancellation window expired - alert raised');
    }

    // escalation: NEW pa rin yung alert after ng time na sinet natin
    $cutoff = now_dt(-(int)round($s['escalation_minutes'] * 60));
    foreach (rows("SELECT id FROM alerts WHERE status = 'NEW' AND announced = 1 AND visible_after <= ?", [$cutoff]) as $r) {
        escalate((int)$r['id']);
    }

    // lost contact warning (isang beses lang, nawawala pag nag-send ulit yung hat)
    $lost = rows('SELECT d.id, u.name FROM devices d
                  LEFT JOIN workers w ON w.device_id = d.id AND w.active = 1
                  LEFT JOIN users u ON u.id = w.user_id
                  WHERE d.active = 1 AND d.lost_warned = 0 AND d.last_seen IS NOT NULL AND d.last_seen < ?',
                 [now_dt(-(int)$s['offline_after_seconds'])]);
    foreach ($lost as $d) {
        q('UPDATE devices SET lost_warned = 1 WHERE id = ?', [$d['id']]);
        if ($s['warn_lost_contact']) {
            $who = $d['name'] ? "{$d['name']} ({$d['id']})" : $d['id'];
            notify(staff_ids(), "Lost contact with $who: no LoRa packet for {$s['offline_after_seconds']} s.", 'warning');
        }
    }

    // burahin yung lumang history mga once every hour
    if (random_int(1, 1800) === 1) {
        q('DELETE FROM locations WHERE time < ?', [now_dt(-(int)$s['location_retention_days'] * 86400)]);
        q('DELETE FROM packet_log WHERE time < ?', [now_dt(-30 * 86400)]);
    }

    if (SIM_ENABLED) {
        sim_heartbeats();
    }
}

function escalate(int $id): void
{
    $s = settings();
    $wanted = array_map('intval', $s['escalation_recipients'] ?: []);
    $recipients = array_column(rows("SELECT id FROM users WHERE active = 1 AND role IN ('admin', 'supervisor')
                                     AND id IN (" . placeholders($wanted) . ')', $wanted), 'id');
    $fallback = !$recipients;
    if ($fallback) {  // pag walang naka-pick, i-send pa rin sa iba para hindi ma-ghost yung escalation
        $recipients = array_column(rows("SELECT id FROM users WHERE active = 1 AND role = 'admin'"), 'id');
    }
    q("UPDATE alerts SET status = 'ESCALATED', escalated_at = ? WHERE id = ?", [now_dt(), $id]);
    foreach ($recipients as $uid) {
        q('INSERT INTO escalations (alert_id, recipient_id, time_sent) VALUES (?, ?, ?)', [$id, $uid, now_dt()]);
    }
    $names = array_column(rows('SELECT name FROM users WHERE id IN (' . placeholders($recipients) . ')', $recipients), 'name');
    add_event($id, 'Escalated - not acknowledged in time', null,
              'Notified: ' . ($names ? implode(', ', $names) : 'nobody') . ($fallback ? ' (no safety officer set; admins used)' : ''));
    $a = get_alert($id);
    notify($recipients, 'ESCALATED: ' . ALERT_TYPES[$a['type']] . ' from ' . ($a['worker_name'] ?: $a['device_id'])
           . " not acknowledged after {$s['escalation_minutes']} min.", 'escalation', $id);
}
