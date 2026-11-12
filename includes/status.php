<?php
// inaalam yung status ng workers at hats para sa monitor page

const COMM_LABELS = [
    'both_ok' => 'Both OK',
    'voice_down' => 'Voice down',
    'lora_down' => 'LoRa down',
    'both_down' => 'Both down',
    'lora_ok_voice_na' => 'LoRa OK (voice n/a)',
    'lora_down_voice_na' => 'LoRa down (voice n/a)',
    'no_device' => 'No device',
];
const COMM_BADGE = [
    'both_ok' => 'ok', 'voice_down' => 'warn', 'lora_down' => 'bad', 'both_down' => 'bad',
    'lora_ok_voice_na' => 'ok', 'lora_down_voice_na' => 'bad', 'no_device' => 'grey',
];

function device_state(?array $d): array
{
    $s = settings();
    if (!$d || empty($d['id'])) {
        return ['status' => 'no_device', 'online' => false, 'lora' => null, 'voice' => null,
                'comm' => 'no_device', 'low_battery' => false];
    }
    $last = ts($d['last_seen']);
    $online = $last !== null && time() - $last <= $s['offline_after_seconds'];
    $voice = $d['voice_status'];
    if ($voice === null) {
        $comm = $online ? 'lora_ok_voice_na' : 'lora_down_voice_na';
    } elseif ($online) {
        $comm = $voice === 'ok' ? 'both_ok' : 'voice_down';
    } else {
        $comm = $voice === 'ok' ? 'lora_down' : 'both_down';
    }
    return [
        'status' => $online ? 'online' : ($last === null ? 'never' : 'offline'),
        'online' => $online,
        'lora' => $online ? 'ok' : 'down',
        'voice' => $voice,
        'comm' => $comm,
        'low_battery' => $d['battery'] !== null && (int)$d['battery'] <= $s['low_battery_pct'],
    ];
}

function latest_location(string $deviceId): ?array
{
    $l = row('SELECT l.*, b.x AS beacon_x, b.y AS beacon_y FROM locations l
              LEFT JOIN beacons b ON b.id = l.beacon_id
              WHERE l.device_id = ? ORDER BY l.time DESC, l.id DESC LIMIT 1', [$deviceId]);
    if (!$l) {
        return null;
    }
    $l['label'] = location_label($l['source'], $l['room'], $l['lat'], $l['lon']);
    $l['stale'] = time() - strtotime($l['time']) > settings()['location_stale_seconds'];
    return $l;
}

/** isang row per worker: status ng hat, last location, at open alerts */
function worker_rows(?int $workerId = null, bool $includeInactive = false): array
{
    $sql = 'SELECT w.id AS worker_id, w.worker_code, w.worker_type, w.assigned_area, w.user_id, u.name,
                   d.id AS device_id, d.label, d.firmware, d.battery, d.last_seen, d.rssi, d.snr,
                   d.voice_status, d.gateway_id
            FROM workers w JOIN users u ON u.id = w.user_id
            LEFT JOIN devices d ON d.id = w.device_id WHERE 1 = 1';
    $params = [];
    if (!$includeInactive) $sql .= ' AND w.active = 1';
    if ($workerId !== null) {
        $sql .= ' AND w.id = ?';
        $params[] = $workerId;
    }
    $open = [];
    foreach (rows('SELECT id, worker_id, type, status FROM alerts WHERE status IN (' . placeholders(ACTIVE_STATUSES)
                  . ') ORDER BY id', ACTIVE_STATUSES) as $a) {
        $open[$a['worker_id']][] = $a;
    }
    $out = [];
    foreach (rows($sql . ' ORDER BY u.name', $params) as $r) {
        $dev = $r['device_id'] ? ['id' => $r['device_id'], 'battery' => $r['battery'] === null ? null : (int)$r['battery'],
                                  'last_seen' => $r['last_seen'], 'voice_status' => $r['voice_status']] : null;
        $r['state'] = device_state($dev);
        $r['location'] = $r['device_id'] ? latest_location($r['device_id']) : null;
        $r['alerts'] = $open[$r['worker_id']] ?? [];
        $out[] = $r;
    }
    return $out;
}

function gateway_rows(): array
{
    $out = [];
    foreach (rows('SELECT * FROM gateways ORDER BY id') as $g) {
        $g['online'] = $g['last_seen'] && time() - strtotime($g['last_seen']) <= settings()['offline_after_seconds'];
        $out[] = $g;
    }
    return $out;
}
