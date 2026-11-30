<?php
// inaalam yung status ng hats at nodes para sa monitor page

const COMM_LABELS = [
    'both_ok' => 'Both OK',
    'voice_down' => 'Voice down',
    'lora_down' => 'LoRa down',
    'both_down' => 'Both down',
    'lora_ok_voice_na' => 'LoRa OK (voice n/a)',
    'lora_down_voice_na' => 'LoRa down (voice n/a)',
    'no_device' => 'No device',
    // hats fed by the C3: each link is tracked separately
    'both_links' => 'Wi-Fi + LoRa',
    'wifi_only' => 'Wi-Fi only',
    'lora_only' => 'LoRa only (Wi-Fi down)',
    'no_link' => 'No link',
];
const WIFI_FRESH_SECONDS = 20;   // Wi-Fi counts as up if the hat was heard this recently (it sends every 5 s)
const COMM_BADGE = [
    'both_ok' => 'ok', 'voice_down' => 'warn', 'lora_down' => 'bad', 'both_down' => 'bad',
    'lora_ok_voice_na' => 'ok', 'lora_down_voice_na' => 'bad', 'no_device' => 'grey',
    'both_links' => 'ok', 'wifi_only' => 'ok', 'lora_only' => 'warn', 'no_link' => 'bad',
];

function device_state(?array $d): array
{
    $s = settings();
    if (!$d || empty($d['id'])) {
        return ['status' => 'no_device', 'online' => false, 'lora' => null, 'voice' => null,
                'comm' => 'no_device', 'low_battery' => false];
    }
    $wifiAt = ts($d['wifi_seen'] ?? null);
    $loraAt = ts($d['lora_seen'] ?? null);
    if ($wifiAt !== null || $loraAt !== null) {      // fed by the C3: Wi-Fi is the main link, LoRa the backup
        $w = $wifiAt !== null && time() - $wifiAt <= WIFI_FRESH_SECONDS;
        $l = $loraAt !== null && time() - $loraAt <= $s['offline_after_seconds'];
        $last = ts($d['last_seen']);
        return [
            'status' => $w || $l ? 'online' : ($last === null ? 'never' : 'offline'),
            'online' => $w || $l,
            'wifi' => $w ? 'ok' : 'down', 'lora' => $l ? 'ok' : 'down', 'voice' => $w ? 'ok' : 'down',
            'comm' => $w && $l ? 'both_links' : ($w ? 'wifi_only' : ($l ? 'lora_only' : 'no_link')),
            'low_battery' => $d['battery'] !== null && (int)$d['battery'] <= $s['low_battery_pct'],
        ];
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

/** the link badges for one hat: Wi-Fi and LoRa on their own lines when the C3 reports them, otherwise the old summary */
function link_html(array $d, array $st): string
{
    if (!isset($st['wifi'])) {
        return '<span class="badge ' . COMM_BADGE[$st['comm']] . '">' . h(COMM_LABELS[$st['comm']]) . '</span>';
    }
    $one = function (string $name, string $state, ?string $seen, string $note = ''): string {
        $cls = $state === 'ok' ? 'ok' : ($seen ? 'bad' : 'grey');
        $txt = $state === 'ok' ? 'OK' : ($seen ? 'down' : 'never heard');
        return '<div><span class="badge ' . $cls . '">' . $name . ' ' . $txt . '</span>'
             . ($seen ? ' <span class="muted small">' . ago($seen) . '</span>' : '') . $note . '</div>';
    };
    $note = ($st['wifi'] === 'down' && $st['lora'] === 'ok') ? '<div class="muted small">backup link in use</div>' : '';
    return $one('Wi-Fi', $st['wifi'], $d['wifi_seen'] ?? null) . $one('LoRa', $st['lora'], $d['lora_seen'] ?? null) . $note;
}

/** one row per hat: its status and the node it is connected to (the node that last heard it) */
function hat_rows(): array
{
    $nodes = [];
    foreach (node_rows() as $n) $nodes[$n['id']] = $n;
    $open = [];
    foreach (rows('SELECT id, device_id, type, status FROM alerts WHERE status IN (' . placeholders(ACTIVE_STATUSES)
                  . ') ORDER BY id', ACTIVE_STATUSES) as $a) {
        $open[$a['device_id']][] = $a;
    }
    $out = [];
    foreach (rows('SELECT * FROM devices WHERE active = 1 ORDER BY id') as $d) {
        $d['state'] = device_state($d);
        $d['alerts'] = $open[$d['id']] ?? [];
        $gw = $d['gateway_id'];
        $d['node'] = $gw ? ($nodes[$gw] ?? ['id' => $gw, 'label' => null, 'kind' => null, 'status' => 'unregistered']) : null;
        $out[] = $d;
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
