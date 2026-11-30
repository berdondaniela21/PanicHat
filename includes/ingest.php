<?php
// kinukuha nito yung messages galing gateway tapos sine-save sa database
//
// ito yung sinesend ng gateway (isang JSON per line, galing USB serial, MQTT or HTTP):
//   {"gw":"GW-1","rssi":-92,"snr":7.5,"p":"<hat body>|<mac>"}
//   {"gw":"GW-1","hb":1}                       ibig sabihin lang buhay pa yung gateway
// yung part ng hat ay maliit na JSON na naka-sign gamit yung sariling key ng hat:
//   mac = unang 16 hex characters ng HMAC-SHA256(device_secret, body)
// check mo PROTOCOL.md para sa meaning ng bawat field

class PacketRejected extends Exception
{
    public ?string $deviceId;

    public function __construct(string $reason, ?string $deviceId = null)
    {
        parent::__construct($reason);
        $this->deviceId = $deviceId;
    }
}

function sign_frame(string $secret, string $body): string
{
    return substr(hash_hmac('sha256', $body, $secret), 0, 16);
}

function make_frame(string $secret, array $payload): string
{
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
    return $body . '|' . sign_frame($secret, $body);
}

/** hina-handle yung isang line galing gateway tapos maikling result yung balik */
function process_line(string $line, string $source = 'serial'): string
{
    $line = trim($line);
    if ($line === '' || $line[0] !== '{') {
        return 'ignored';  // debug text lang to ng gateway, skip
    }
    $msg = json_decode($line, true);
    if (!is_array($msg)) {
        return 'bad_json';
    }
    $gw = substr((string)($msg['gw'] ?? 'GW-?'), 0, 32);
    $now = now_dt();
    q('INSERT INTO gateways (id, source, last_seen) VALUES (?, ?, ?)
       ON DUPLICATE KEY UPDATE source = VALUES(source), last_seen = VALUES(last_seen)', [$gw, $source, $now]);
    if (!isset($msg['p'])) {
        return 'gateway_heartbeat';
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $result = process_frame($msg, $gw);
        q('UPDATE gateways SET packets = packets + 1 WHERE id = ?', [$gw]);
        $pdo->commit();
        return $result;
    } catch (PacketRejected $e) {
        $pdo->rollBack();
        q('UPDATE gateways SET rejected = rejected + 1 WHERE id = ?', [$gw]);
        q('INSERT INTO packet_log (time, gateway_id, device_id, reason, raw) VALUES (?, ?, ?, ?, ?)',
          [$now, $gw, $e->deviceId, $e->getMessage(), substr((string)$msg['p'], 0, 300)]);
        return 'rejected: ' . $e->getMessage();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function process_frame(array $msg, string $gw): string
{
    $raw = (string)$msg['p'];
    $cut = strrpos($raw, '|');
    if ($cut === false) throw new PacketRejected('malformed frame');
    $body = substr($raw, 0, $cut);
    $mac = strtolower(trim(substr($raw, $cut + 1)));
    $p = json_decode($body, true);
    if (!is_array($p)) throw new PacketRejected('malformed frame');

    $devId = substr((string)($p['d'] ?? ''), 0, 32);
    // may FOR UPDATE para pag 2 gateways naka-receive ng same message, hindi siya madodoble
    $dev = row('SELECT * FROM devices WHERE id = ? FOR UPDATE', [$devId]);
    if (!$dev) throw new PacketRejected('unknown device', $devId ?: null);
    if (!$dev['active']) throw new PacketRejected('device deactivated', $devId);
    if (!hash_equals(sign_frame($dev['secret'], $body), $mac)) {
        throw new PacketRejected('bad signature (device authentication failed)', $devId);
    }
    $ctr = $p['c'] ?? null;
    if (!is_int($ctr)) throw new PacketRejected('missing message counter', $devId);
    if ($ctr <= (int)$dev['last_ctr']) {
        throw new PacketRejected("replayed or old counter $ctr (last {$dev['last_ctr']})", $devId);
    }
    $type = $p['t'] ?? 'hb';
    if (!in_array($type, ['hb', 'sos', 'fall', 'cancel'], true)) {
        throw new PacketRejected('unknown packet type', $devId);
    }

    $s = settings();
    $now = now_dt();
    $worker = row('SELECT w.id, w.user_id, u.name FROM workers w JOIN users u ON u.id = w.user_id
                   WHERE w.device_id = ? AND w.active = 1', [$devId]);
    $name = $worker['name'] ?? $devId;

    // --- info ng hat (battery, signal, etc) ---
    $set = ['last_seen' => $now, 'last_ctr' => $ctr, 'gateway_id' => $gw, 'lost_warned' => 0,
            'rssi' => num($msg['rssi'] ?? null), 'snr' => num($msg['snr'] ?? null)];
    if (num($p['b'] ?? null) !== null) {
        $battery = max(0, min(100, (int)$p['b']));
        $set['battery'] = $battery;
        $low = $battery <= $s['low_battery_pct'];
        if ($low && !$dev['low_batt_warned'] && $s['warn_low_battery']) {
            notify(staff_ids(), "Low battery: $name ($devId) at $battery%.", 'warning');
        }
        $set['low_batt_warned'] = $low ? 1 : 0;
    }
    if (array_key_exists('v', $p)) {
        $set['voice_status'] = $p['v'] ? 'ok' : 'down';
    }
    if (!empty($p['fw'])) {
        $set['firmware'] = substr((string)$p['fw'], 0, 32);
    }
    if ($dev['lost_warned'] && $s['warn_lost_contact']) {
        notify(staff_ids(), "Contact restored: $name ($devId).", 'info');
    }
    $cols = implode(', ', array_map(fn($k) => "$k = ?", array_keys($set)));
    q("UPDATE devices SET $cols WHERE id = ?", [...array_values($set), $devId]);

    // --- nasaan yung worker ---
    $loc = store_location($devId, $p);
    if (!$loc) {
        $loc = row('SELECT * FROM locations WHERE device_id = ? ORDER BY time DESC, id DESC LIMIT 1', [$devId]);
    }

    // --- events (SOS, falls) ---
    $age = num($p['a'] ?? null) ?? 0;
    $triggeredAt = now_dt(-(int)max(0, min($age, 3600)));
    $workerId = $worker ? (int)$worker['id'] : null;

    if ($type === 'sos' || $type === 'fall') {
        $open = row('SELECT id FROM alerts WHERE device_id = ? AND type = ? AND status IN ('
                    . placeholders(ACTIVE_STATUSES) . ') ORDER BY id DESC LIMIT 1',
                    [$devId, $type, ...ACTIVE_STATUSES]);
        if ($open) {
            // nag-send ulit yung hat pero open pa yung alert, so location lang ia-update
            if ($loc) {
                q('UPDATE alerts SET loc_source = ?, lat = ?, lon = ?, room = ?, loc_time = ? WHERE id = ?',
                  [$loc['source'], $loc['lat'], $loc['lon'], $loc['room'], $loc['time'], $open['id']]);
            }
            return "alert_update:{$open['id']}";
        }
        if ($type === 'sos') {
            return 'alert:' . create_alert($devId, $workerId, 'sos', $triggeredAt, $now, $loc);
        }
        $g = num($p['g'] ?? null);
        if ($g !== null && $g < $s['fall_threshold_g']) {
            q('INSERT INTO packet_log (time, gateway_id, device_id, reason, raw) VALUES (?, ?, ?, ?, ?)',
              [$now, $gw, $devId, sprintf('fall ignored: %.1f g below threshold %s g', $g, $s['fall_threshold_g']),
               substr($body, 0, 300)]);
            return 'fall_below_threshold';
        }
        $visible = now_dt((int)$s['fall_cancel_seconds']);
        return 'alert:' . create_alert($devId, $workerId, 'fall', $triggeredAt, $visible, $loc, $g);
    }
    if ($type === 'cancel') {
        return cancel_from_hat($devId);
    }
    return 'telemetry';
}

function cancel_from_hat(string $devId): string
{
    $r = row('SELECT id FROM alerts WHERE device_id = ? AND status IN (' . placeholders(ACTIVE_STATUSES)
             . ') ORDER BY id DESC LIMIT 1', [$devId, ...ACTIVE_STATUSES]);
    if (!$r) {
        return 'cancel_no_alert';
    }
    $a = get_alert((int)$r['id']);
    if ($a['type'] === 'fall' && $a['status'] === 'NEW' && time() < strtotime($a['visible_after'])) {
        q("UPDATE alerts SET status = 'FALSE_ALARM', resolved_at = ?, worker_ok_at = ?, announced = 1 WHERE id = ?",
          [now_dt(), now_dt(), $a['id']]);
        add_event((int)$a['id'], 'Cancelled by worker within cancellation window', null, 'Cancel button on hat');
        return "cancelled:{$a['id']}";
    }
    worker_ok($a, 'Cancel button on hat');
    return "worker_ok:{$a['id']}";
}

function store_location(string $devId, array $p): ?array
{
    $lat = num($p['lat'] ?? null);
    $lon = num($p['lon'] ?? null);
    $now = now_dt();
    if ($lat !== null && $lon !== null && abs($lat) <= 90 && abs($lon) <= 180) {
        $loc = ['source' => 'gps', 'lat' => $lat, 'lon' => $lon, 'beacon_id' => null, 'room' => null, 'time' => $now];
    } elseif (!empty($p['ble'])) {
        $bid = substr((string)$p['ble'], 0, 64);
        $room = val('SELECT room_name FROM beacons WHERE id = ?', [$bid]) ?: "Unmapped beacon $bid";
        $loc = ['source' => 'ble', 'lat' => null, 'lon' => null, 'beacon_id' => $bid, 'room' => $room, 'time' => $now];
    } else {
        return null;
    }
    q('INSERT INTO locations (device_id, source, lat, lon, beacon_id, room, time) VALUES (?, ?, ?, ?, ?, ?, ?)',
      [$devId, $loc['source'], $loc['lat'], $loc['lon'], $loc['beacon_id'], $loc['room'], $now]);
    return $loc;
}

function num($v): ?float
{
    return (is_int($v) || is_float($v)) ? (float)$v : null;
}
