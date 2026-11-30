<?php
// lahat ng about sa alerts: paggawa, pagpalit ng status, timeline at notifications
// normal na flow: NEW -> ACKNOWLEDGED -> RESPONDING -> RESOLVED
// pwede rin: ESCALATED (walang sumagot on time, yikes) at FALSE_ALARM

const ACTIVE_STATUSES = ['NEW', 'ESCALATED', 'ACKNOWLEDGED', 'RESPONDING'];
const ALL_STATUSES = ['NEW', 'ESCALATED', 'ACKNOWLEDGED', 'RESPONDING', 'RESOLVED', 'FALSE_ALARM'];
const ALERT_TYPES = ['sos' => 'SOS', 'fall' => 'Suspected fall'];

// anong button => saang status lang siya pwede pindutin
const TRANSITIONS = [
    'acknowledge' => ['NEW', 'ESCALATED'],
    'responding' => ['NEW', 'ESCALATED', 'ACKNOWLEDGED'],
    'resolve' => ACTIVE_STATUSES,
    'false_alarm' => ACTIVE_STATUSES,
];

const ALERT_SELECT = "
    SELECT a.*, w.worker_code, w.worker_type, w.user_id AS worker_user_id,
           u.name AS worker_name, ack.name AS ack_name, hd.name AS handler_name, r.name AS resolved_name
    FROM alerts a
    LEFT JOIN workers w ON w.id = a.worker_id
    LEFT JOIN users u ON u.id = w.user_id
    LEFT JOIN users ack ON ack.id = a.ack_by
    LEFT JOIN users hd ON hd.id = a.handler_id
    LEFT JOIN users r ON r.id = a.resolved_by";

function location_label(?string $source, ?string $room, $lat, $lon): string
{
    if ($source === 'ble') {
        return ($room ?: 'Unknown room') . ' (BLE room)';
    }
    if ($source === 'gps' && $lat !== null && $lon !== null) {
        return sprintf('%.5f, %.5f (GPS)', $lat, $lon);
    }
    return 'Unknown';
}

/** dinadagdag yung extra info na kailangan para maipakita yung alert sa page */
function alert_view(array $a): array
{
    $visible = strtotime($a['visible_after']);
    $a['type_label'] = ALERT_TYPES[$a['type']] ?? $a['type'];
    $a['active'] = in_array($a['status'], ACTIVE_STATUSES, true);
    $a['pending'] = $a['status'] === 'NEW' && time() < $visible;
    $a['pending_seconds'] = $a['pending'] ? $visible - time() : 0;
    $a['needs_ack'] = in_array($a['status'], ['NEW', 'ESCALATED'], true) && !$a['pending'];
    $a['location'] = location_label($a['loc_source'], $a['room'], $a['lat'], $a['lon']);
    $a['worker_name'] = $a['worker_name'] ?: 'Unassigned device ' . $a['device_id'];
    return $a;
}

function get_alert(int $id): ?array
{
    return row(ALERT_SELECT . ' WHERE a.id = ?', [$id]);
}

function add_event(int $alertId, string $event, ?int $userId = null, ?string $detail = null, ?string $time = null): void
{
    q('INSERT INTO alert_events (alert_id, time, event, user_id, detail) VALUES (?, ?, ?, ?, ?)',
      [$alertId, $time ?? now_dt(), $event, $userId, $detail]);
}

function staff_ids(): array
{
    return array_column(rows("SELECT id FROM users WHERE active = 1 AND role IN ('admin', 'supervisor')"), 'id');
}

function notify(array $userIds, string $text, string $kind = 'info', ?int $alertId = null): void
{
    foreach (array_unique(array_filter($userIds)) as $uid) {
        q('INSERT INTO notifications (user_id, time, kind, text, alert_id) VALUES (?, ?, ?, ?, ?)',
          [$uid, now_dt(), $kind, $text, $alertId]);
    }
}

function create_alert(string $deviceId, ?int $workerId, string $type, string $triggeredAt,
                      string $visibleAfter, ?array $loc, ?float $impactG = null): int
{
    $now = now_dt();
    q('INSERT INTO alerts (worker_id, device_id, type, status, triggered_at, received_at, visible_after, announced,
                           loc_source, lat, lon, room, loc_time, impact_g)
       VALUES (?, ?, ?, \'NEW\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [$workerId, $deviceId, $type, $triggeredAt, $now, $visibleAfter, $visibleAfter <= $now ? 1 : 0,
       $loc['source'] ?? null, $loc['lat'] ?? null, $loc['lon'] ?? null, $loc['room'] ?? null,
       $loc['time'] ?? null, $impactG]);
    $id = (int)db()->lastInsertId();
    add_event($id, 'Triggered on hat', null, null, $triggeredAt);
    add_event($id, 'Received by server', null, $impactG !== null ? sprintf('Peak impact %.1f g', $impactG) : null);
    if ($visibleAfter > $now) {
        add_event($id, 'Cancellation window started', null,
                  (strtotime($visibleAfter) - time()) . ' s for the worker to cancel');
    }
    return $id;
}

/** pag may pinindot si supervisor or admin sa alert. error message ang balik, or null pag okay */
function apply_action(int $id, string $action, array $user, ?string $note = null): ?string
{
    $a = get_alert($id);
    if (!$a) {
        return 'Alert not found.';
    }
    $now = now_dt();
    $uid = (int)$user['id'];
    if ($action === 'note') {
        if (!$note) return 'Note is empty.';
        add_note($id, $uid, $note);
        return null;
    }
    if (!isset(TRANSITIONS[$action])) {
        return 'Unknown action.';
    }
    if (!in_array($a['status'], TRANSITIONS[$action], true)) {
        return 'Cannot ' . str_replace('_', ' ', $action) . " an alert that is {$a['status']}.";
    }

    if ($action === 'acknowledge') {
        q("UPDATE alerts SET status = 'ACKNOWLEDGED', acknowledged_at = ?, ack_by = ?,
           handler_id = COALESCE(handler_id, ?), announced = 1 WHERE id = ?", [$now, $uid, $uid, $id]);
        add_event($id, 'Acknowledged', $uid);
    } elseif ($action === 'responding') {
        q("UPDATE alerts SET status = 'RESPONDING', responding_at = ?, handler_id = ?,
           acknowledged_at = COALESCE(acknowledged_at, ?), ack_by = COALESCE(ack_by, ?), announced = 1
           WHERE id = ?", [$now, $uid, $now, $uid, $id]);
        if (!$a['acknowledged_at']) add_event($id, 'Acknowledged', $uid);
        add_event($id, 'Responding', $uid);
    } else {
        $status = $action === 'resolve' ? 'RESOLVED' : 'FALSE_ALARM';
        q('UPDATE alerts SET status = ?, resolved_at = ?, resolved_by = ?, handler_id = COALESCE(handler_id, ?),
           announced = 1 WHERE id = ?', [$status, $now, $uid, $uid, $id]);
        add_event($id, $status === 'RESOLVED' ? 'Resolved' : 'Marked false alarm', $uid);
    }
    if ($note) {
        add_note($id, $uid, $note);
    }
    if (in_array($action, ['acknowledge', 'responding'], true) && !$a['acknowledged_at']) {
        c3_command('ACKED');   // hat vibrates twice: "a supervisor has seen your alert"
    }
    if (in_array($action, ['acknowledge', 'responding'], true) && !$a['acknowledged_at']
        && settings()['notify_worker_on_ack'] && $a['worker_user_id']) {
        notify([$a['worker_user_id']],
               'Your ' . ALERT_TYPES[$a['type']] . " alert was acknowledged by {$user['name']}. Help is on the way.",
               'ack', $id);
    }
    return null;
}

function add_note(int $alertId, int $userId, string $text): void
{
    q('INSERT INTO alert_notes (alert_id, user_id, time, text) VALUES (?, ?, ?, ?)',
      [$alertId, $userId, now_dt(), mb_substr(trim($text), 0, 2000)]);
}

/** pag sinabi ng worker na okay sila (sa website or pag late na nila na-press yung cancel sa hat) */
function worker_ok(array $a, string $source, ?int $userId = null): void
{
    q('UPDATE alerts SET worker_ok_at = ? WHERE id = ?', [now_dt(), $a['id']]);
    add_event((int)$a['id'], "Worker confirmed \"I'm OK\"", $userId, $source);
    $name = $a['worker_name'] ?: $a['device_id'];
    notify(staff_ids(), "$name reports \"I'm OK\" on alert #{$a['id']}. A supervisor still needs to close it.",
           'ok', (int)$a['id']);
}

function alert_timeline(int $id): array
{
    $events = rows('SELECT e.time, e.event, e.detail, u.name AS user_name FROM alert_events e
                    LEFT JOIN users u ON u.id = e.user_id WHERE e.alert_id = ? ORDER BY e.time, e.id', [$id]);
    $notes = rows('SELECT n.time, n.text, u.name AS user_name FROM alert_notes n
                   LEFT JOIN users u ON u.id = n.user_id WHERE n.alert_id = ? ORDER BY n.time, n.id', [$id]);
    $escalations = rows('SELECT x.time_sent, u.name AS recipient FROM escalations x
                         LEFT JOIN users u ON u.id = x.recipient_id WHERE x.alert_id = ? ORDER BY x.time_sent', [$id]);
    return [$events, $notes, $escalations];
}
