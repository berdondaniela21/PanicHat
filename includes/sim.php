<?php
// fake hats at gateway para ma-test kahit walang hardware (i-on sa SIM_ENABLED sa config.php)
// dumadaan din sila sa same process_line() ng totoong gateway kaya legit yung test

const SIM_GATEWAY = 'SIM-GW';
const SIM_HEARTBEAT_SECONDS = 10;

function sim_hats(): array
{
    // gawan ng fake hat yung bawat active na hat
    $i = 0;
    foreach (rows('SELECT d.id FROM devices d LEFT JOIN sim_hats s ON s.device_id = d.id
                   WHERE d.active = 1 AND s.device_id IS NULL ORDER BY d.id') as $d) {
        $n = (int)val('SELECT COUNT(*) FROM sim_hats') + $i++;
        q('INSERT INTO sim_hats (device_id, battery, gps, lat, lon, beacon_idx) VALUES (?, ?, ?, ?, ?, ?)',
          [$d['id'], random_int(55, 100), $n % 3 === 2 ? 1 : 0,
           14.5995 + random_int(-800, 800) / 1e6, 120.9842 + random_int(-800, 800) / 1e6, $n]);
    }
    return rows('SELECT s.* FROM sim_hats s JOIN devices d ON d.id = s.device_id WHERE d.active = 1 ORDER BY s.device_id');
}

function sim_send(string $deviceId, string $type = 'hb', array $extra = [], ?string $frame = null): string
{
    $hat = row('SELECT * FROM sim_hats WHERE device_id = ?', [$deviceId]);
    $dev = row('SELECT secret, last_ctr FROM devices WHERE id = ?', [$deviceId]);
    if (!$hat || !$dev) {
        return 'unknown device';
    }
    if ($frame === null) {
        $p = ['d' => $deviceId, 'c' => (int)$dev['last_ctr'] + 1, 't' => $type, 'b' => (int)$hat['battery'],
              'v' => (int)$hat['voice'], 'fw' => 'sim-1.2.0'];
        if ($hat['gps']) {
            $lat = $hat['lat'] + random_int(-50, 50) / 1e6;
            $lon = $hat['lon'] + random_int(-50, 50) / 1e6;
            q('UPDATE sim_hats SET lat = ?, lon = ? WHERE device_id = ?', [$lat, $lon, $deviceId]);
            $p['lat'] = round($lat, 6);
            $p['lon'] = round($lon, 6);
        } else {
            $beacons = array_column(rows('SELECT id FROM beacons ORDER BY id'), 'id');
            if ($beacons) {
                $idx = (int)$hat['beacon_idx'] + (random_int(1, 100) <= 15 ? 1 : 0);
                q('UPDATE sim_hats SET beacon_idx = ? WHERE device_id = ?', [$idx, $deviceId]);
                $p['ble'] = $beacons[$idx % count($beacons)];
            }
        }
        $frame = make_frame($dev['secret'], $p + $extra);
    }
    q('UPDATE sim_hats SET last_frame = ?, last_sent = ? WHERE device_id = ?', [$frame, now_dt(), $deviceId]);
    $line = json_encode(['gw' => SIM_GATEWAY, 'rssi' => random_int(-110, -70),
                         'snr' => random_int(-50, 100) / 10, 'p' => $frame], JSON_UNESCAPED_SLASHES);
    return process_line($line, 'simulator');
}

function sim_heartbeats(): void
{
    $due = now_dt(-SIM_HEARTBEAT_SECONDS);
    foreach (sim_hats() as $hat) {
        if ($hat['silent'] || ($hat['last_sent'] && $hat['last_sent'] > $due)) {
            continue;
        }
        if (random_int(1, 20) === 1) {
            q('UPDATE sim_hats SET battery = GREATEST(0, battery - 1) WHERE device_id = ?', [$hat['device_id']]);
        }
        sim_send($hat['device_id']);
    }
    process_line(json_encode(['gw' => SIM_GATEWAY, 'hb' => 1]), 'simulator');
}

function sim_action(string $deviceId, string $action): string
{
    $hat = row('SELECT * FROM sim_hats WHERE device_id = ?', [$deviceId]);
    if (!$hat) {
        return 'unknown device';
    }
    switch ($action) {
        case 'sos':        return sim_send($deviceId, 'sos');
        case 'fall':       return sim_send($deviceId, 'fall', ['g' => random_int(30, 60) / 10]);
        case 'fall_light': return sim_send($deviceId, 'fall', ['g' => 1.4]);
        case 'cancel':     return sim_send($deviceId, 'cancel');
        case 'voice':
            q('UPDATE sim_hats SET voice = 1 - voice WHERE device_id = ?', [$deviceId]);
            return sim_send($deviceId);
        case 'silent':
            q('UPDATE sim_hats SET silent = 1 - silent WHERE device_id = ?', [$deviceId]);
            return $hat['silent'] ? sim_send($deviceId) : 'LoRa silenced';
        case 'battery_low':
            q('UPDATE sim_hats SET battery = 12 WHERE device_id = ?', [$deviceId]);
            return sim_send($deviceId);
        case 'battery_full':
            q('UPDATE sim_hats SET battery = 100 WHERE device_id = ?', [$deviceId]);
            return sim_send($deviceId);
        case 'replay':
            return $hat['last_frame'] ? sim_send($deviceId, 'hb', [], $hat['last_frame']) : 'nothing to replay yet';
        case 'forge':
            $ctr = (int)val('SELECT last_ctr FROM devices WHERE id = ?', [$deviceId]) + 1;
            $body = json_encode(['d' => $deviceId, 'c' => $ctr, 't' => 'sos']);
            return sim_send($deviceId, 'sos', [], $body . '|' . str_repeat('0', 16));
    }
    return 'unknown action';
}
