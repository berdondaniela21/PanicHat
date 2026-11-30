<?php
// Polled by every logged-in page every few seconds.
require __DIR__ . '/../includes/bootstrap.php';
$me = require_login();
session_write_close();  // don't block other requests from this browser

maybe_tick();

$since = (int)($_GET['since'] ?? -1);
$out = [
    'unread' => (int)val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$me['id']]),
    'last_notification_id' => (int)val('SELECT COALESCE(MAX(id), 0) FROM notifications WHERE user_id = ?', [$me['id']]),
    'new_notifications' => $since >= 0
        ? rows('SELECT id, kind, text, alert_id FROM notifications WHERE user_id = ? AND id > ? ORDER BY id LIMIT 10',
               [$me['id'], $since])
        : [],
    // Changes whenever anything shown on the live pages changes.
    'stamp' => md5(implode('|', rows("SELECT
        (SELECT COALESCE(MAX(id), 0) FROM alert_events),
        (SELECT COALESCE(MAX(id), 0) FROM alert_notes),
        (SELECT COALESCE(MAX(id), 0) FROM locations),
        (SELECT COALESCE(MAX(id), 0) FROM packet_log),
        (SELECT COALESCE(MAX(last_seen), '') FROM devices),
        (SELECT COALESCE(SUM(battery), 0) FROM devices),
        (SELECT COUNT(*) FROM alerts WHERE status IN ('NEW', 'ESCALATED', 'ACKNOWLEDGED', 'RESPONDING'))")[0])),
];

if (in_array($me['role'], STAFF, true)) {
    $s = settings();
    $active = rows(ALERT_SELECT . ' WHERE a.status IN (' . placeholders(ACTIVE_STATUSES) . ') ORDER BY a.triggered_at',
                   ACTIVE_STATUSES);
    $out['active_count'] = count($active);
    $out['needs_ack'] = [];
    foreach ($active as $a) {
        $a = alert_view($a);
        if (!$a['needs_ack'] || !$s['popup_' . $a['type']]) {
            continue;
        }
        $out['needs_ack'][] = [
            'id' => (int)$a['id'], 'type_label' => $a['type_label'], 'status' => $a['status'],
            'worker_name' => $a['worker_name'], 'worker_code' => $a['worker_code'], 'device_id' => $a['device_id'],
            'location' => $a['location'], 'loc_time' => $a['loc_time'] ? fmt_time($a['loc_time']) : null,
            'triggered_at' => fmt_time($a['triggered_at']), 'ago' => ago($a['triggered_at']),
            'worker_ok_at' => $a['worker_ok_at'],
        ];
    }
}
json_out($out);
