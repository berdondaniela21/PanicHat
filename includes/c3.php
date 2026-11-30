<?php
// C3 gateway link. The C3 hosts the "PanicHat" Wi-Fi, talks to the hat (Wi-Fi + LoRa) and keeps a short list of events.
// Every few seconds (from tick()) this pulls that list and feeds the normal alert system.
//   GET  <C3_URL>/api/events?after=N   -> {boot, stations, hat:{id,age_ms,batt,via,rssi,ip}, events:[{id,age_ms,type,hat,via,...}]}
//   GET  <C3_URL>/api/cmd?c=BUZZ|ACKED|PING
// Hats are registered automatically the first time they are heard (Devices page). No message signing on this path:
// the Wi-Fi password is the protection, which is fine for a closed proof of concept.

const C3_RETRY_SECONDS = 10;   // after a failed pull, wait this long before trying again (keeps pages fast)

function c3_enabled(): bool
{
    return C3_URL !== '';
}

function c3_get(string $path, float $timeout = 1.0): ?array
{
    $url = rtrim(C3_URL, '/') . $path;
    $body = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => (int)($timeout * 1000),
                                CURLOPT_CONNECTTIMEOUT_MS => (int)($timeout * 1000)]);
        $body = curl_exec($ch);
        curl_close($ch);
    } else {
        $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => $timeout]]));
    }
    $j = ($body === false || $body === '') ? null : json_decode($body, true);
    return is_array($j) ? $j : null;
}

/** Send a supported command to the hat. Returns false if the gateway is unreachable or has not heard the hat. */
function c3_command(string $cmd): bool
{
    if (!c3_enabled() || time() < (int)settings()['c3_retry']) {
        return false;
    }
    $r = c3_get('/api/cmd?c=' . urlencode($cmd), 1.5);
    return $r !== null && !empty($r['ok']);
}

function c3_sync(): void
{
    if (!c3_enabled() || time() < (int)settings()['c3_retry']) {
        return;
    }
    $s = settings();
    $after = (int)$s['c3_after'];
    $r = c3_get('/api/events?after=' . $after);
    if ($r !== null && (string)($r['boot'] ?? '') !== (string)$s['c3_boot']) {
        // first contact, or the C3 rebooted and numbered its events from 1 again
        set_setting('c3_boot', (string)($r['boot'] ?? ''));
        set_setting('c3_after', 0);
        if ($after > 0) $r = c3_get('/api/events?after=0');
    }
    if ($r === null) {
        set_setting('c3_retry', time() + C3_RETRY_SECONDS);
        return;
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $max = c3_ingest($r);
        if ($max > (int)settings()['c3_after']) set_setting('c3_after', $max);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Store what the C3 reported. Returns the highest event id handled. */
function c3_ingest(array $r): int
{
    $s = settings();
    $now = now_dt();
    $gw = 'C3';
    q('INSERT INTO gateways (id, source, last_seen, packets) VALUES (?, ?, ?, 0)
       ON DUPLICATE KEY UPDATE source = VALUES(source), last_seen = VALUES(last_seen)', [$gw, 'wifi:' . C3_URL, $now]);

    ensure_nodes_table();
    $host = (string)parse_url(C3_URL, PHP_URL_HOST);
    q('UPDATE nodes SET last_seen = ?, ip = COALESCE(NULLIF(ip, \'\'), ?) WHERE id = ? AND active = 1', [$now, $host ?: null, $gw]);

    $hatId = null;
    if (!empty($r['hat']['id']) && valid_id((string)$r['hat']['id'])) {
        $h = $r['hat'];
        $hatId = (string)$h['id'];
        $dev = row('SELECT * FROM devices WHERE id = ? FOR UPDATE', [$hatId]);
        if (!$dev) {
            q('INSERT INTO devices (id, label, secret, created_at) VALUES (?, ?, ?, ?)',
              [$hatId, 'Hat ' . $hatId, bin2hex(random_bytes(16)), $now]);
            $dev = row('SELECT * FROM devices WHERE id = ?', [$hatId]);
        }
        if ($dev['active']) {
            $name = $hatId;
            // each link has its own "last heard" (age_ms of -1 = never)
            $at = fn($ms) => is_numeric($ms) && $ms >= 0 ? now_dt(-(int)round($ms / 1000)) : null;
            $wifiSeen = $at($h['wifi_age_ms'] ?? -1);
            $loraSeen = $at($h['lora_age_ms'] ?? -1);
            $wifiOk = $wifiSeen !== null && time() - strtotime($wifiSeen) <= WIFI_FRESH_SECONDS;
            $loraOk = $loraSeen !== null && time() - strtotime($loraSeen) <= (int)$s['offline_after_seconds'];
            $set = [
                'last_seen' => $at($h['age_ms'] ?? -1) ?? $now,
                'gateway_id' => $gw,
                'rssi' => $loraSeen !== null && isset($h['rssi']) ? (float)$h['rssi'] : null,
                'voice_status' => $wifiOk ? 'ok' : 'down',     // the voice path is the Wi-Fi link
            ];
            if ($wifiSeen !== null) $set['wifi_seen'] = $wifiSeen;
            if ($loraSeen !== null) $set['lora_seen'] = $loraSeen;
            if ($wifiOk || $loraOk) {
                $set['lost_warned'] = 0;                      // only clear this while the hat is really reachable
                if ($dev['lost_warned'] && $s['warn_lost_contact']) {
                    notify(staff_ids(), "Contact restored: $name ($hatId).", 'info');
                }
            }
            if ($dev['voice_status'] === 'ok' && !$wifiOk && $loraOk && $s['warn_lost_contact']) {
                notify(staff_ids(), "Wi-Fi link to $name ($hatId) lost. Still reachable over LoRa.", 'warning');
            }
            if (isset($h['batt']) && (int)$h['batt'] >= 0) {
                $battery = max(0, min(100, (int)$h['batt']));
                $set['battery'] = $battery;
                $low = $battery <= $s['low_battery_pct'];
                if ($low && !$dev['low_batt_warned'] && $s['warn_low_battery']) {
                    notify(staff_ids(), "Low battery: $name ($hatId) at $battery%.", 'warning');
                }
                $set['low_batt_warned'] = $low ? 1 : 0;
            }
            $cols = implode(', ', array_map(fn($k) => "$k = ?", array_keys($set)));
            q("UPDATE devices SET $cols WHERE id = ?", [...array_values($set), $hatId]);
            // GPS: keep each new fix so alerts and the audit trail know where the hat was
            if (isset($h['lat'], $h['lon'], $h['fix_age_ms']) && $h['fix_age_ms'] >= 0) {
                $fixAt = time() - (int)round($h['fix_age_ms'] / 1000);
                $last = row('SELECT time FROM locations WHERE device_id = ? ORDER BY time DESC, id DESC LIMIT 1', [$hatId]);
                if (!$last || strtotime($last['time']) < $fixAt - 2) {
                    q("INSERT INTO locations (device_id, source, lat, lon, beacon_id, room, time) VALUES (?, 'gps', ?, ?, NULL, NULL, ?)",
                      [$hatId, (float)$h['lat'], (float)$h['lon'], date('Y-m-d H:i:s', $fixAt)]);
                }
            }
            // push-to-talk: tell the supervisors once when a hat starts talking
            $ptt = !empty($h['ptt']);
            if ($ptt && $s['ptt_hat'] !== $hatId) {
                set_setting('ptt_hat', $hatId);
                notify(staff_ids(), "$name is holding push-to-talk. Open More → Voice and press Listen.", 'info');
            } elseif (!$ptt && $s['ptt_hat'] === $hatId) {
                set_setting('ptt_hat', '');
            }
            if (!empty($h['ip']) && $wifiOk && $s['hat_ip'] !== $h['ip']) {
                set_setting('hat_ip', (string)$h['ip']);   // the voice page uses this
            }
        } else {
            $hatId = null;   // deactivated hats are ignored
        }
    }

    $max = 0;
    foreach ($r['events'] ?? [] as $e) {
        $max = max($max, (int)$e['id']);
        $devId = (string)($e['hat'] ?? '');
        if (!valid_id($devId)) continue;
        $dev = row('SELECT * FROM devices WHERE id = ? FOR UPDATE', [$devId]);
        if (!$dev || !$dev['active']) continue;
        $type = (string)($e['type'] ?? '');
        $triggered = now_dt(-(int)round(((int)($e['age_ms'] ?? 0)) / 1000));
        q('UPDATE gateways SET packets = packets + 1 WHERE id = ?', [$gw]);

        if ($type === 'CANCEL') {
            cancel_from_hat($devId);
            continue;
        }
        if ($type !== 'SOS' && $type !== 'FALL') continue;
        $kind = strtolower($type);
        $open = row('SELECT id FROM alerts WHERE device_id = ? AND type = ? AND status IN ('
                    . placeholders(ACTIVE_STATUSES) . ') ORDER BY id DESC LIMIT 1', [$devId, $kind, ...ACTIVE_STATUSES]);
        if ($open) continue;                         // already open; the hat is just retrying
        // the alert carries the position the hat had when it was triggered; otherwise use the latest known one
        $loc = isset($e['lat'], $e['lon'])
            ? ['source' => 'gps', 'lat' => (float)$e['lat'], 'lon' => (float)$e['lon'], 'room' => null, 'time' => $triggered]
            : row('SELECT * FROM locations WHERE device_id = ? ORDER BY time DESC, id DESC LIMIT 1', [$devId]);
        if ($kind === 'sos') {
            create_alert($devId, 'sos', $triggered, $now, $loc);   // immediate: no cancel window
        } else {   // falls keep the wearer's cancel window, like before
            create_alert($devId, 'fall', $triggered, now_dt((int)$s['fall_cancel_seconds']), $loc, isset($e['g']) ? (float)$e['g'] : null);
        }
    }
    return $max;
}
