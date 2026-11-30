<?php
// connection sa database + helper functions pang-query + settings

const DEFAULT_SETTINGS = [
    // escalation
    'escalation_minutes' => 2,
    'escalation_recipients' => [],      // ids ng safety officers na makakatanggap ng escalation
    // fall detection
    'fall_threshold_g' => 2.5,          // pag mas mahina yung fall dito (in g), ignore lang
    'fall_cancel_seconds' => 30,        // gaano katagal pwede i-cancel ng worker yung fall
    // kailan lalabas yung status warnings
    'offline_after_seconds' => 120,
    'location_stale_seconds' => 120,
    'low_battery_pct' => 20,
    'location_retention_days' => 30,
    // alert sounds at notification rules
    'sound' => 'siren',                 // pwede siren, beep, or none
    'sound_repeat' => true,
    'popup_sos' => true,
    'popup_fall' => true,
    'warn_low_battery' => true,
    'warn_lost_contact' => true,
    'notify_worker_on_ack' => true,
    // map
    'gps_bounds' => null,               // ganito itsura: ['lat_min','lat_max','lon_min','lon_max']
    'floorplan' => null,                // file name nung picture sa uploads/
    // kailangan i-send ng gateway tong key pag Wi-Fi (HTTP) gamit
    'gateway_key' => '',
    // C3 gateway link (filled in automatically)
    'hat_ip' => '',                     // IP of the hat on the C3 Wi-Fi, used by the voice page
    'c3_after' => 0, 'c3_boot' => '', 'c3_retry' => 0,
    // internal stuff (wag galawin pls)
    'tick_last' => 0,
];

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        ]);
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute(array_values($params));
    return $st;
}

function row(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function rows(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function val(string $sql, array $params = [])
{
    return q($sql, $params)->fetchColumn();
}

/** gumagawa ng "?, ?, ?" para sa IN (...) list sa SQL */
function placeholders(array $items): string
{
    return $items ? implode(', ', array_fill(0, count($items), '?')) : 'NULL';
}

/** kinukuha yung oras ngayon (pwede magdagdag ng seconds) sa format na gusto ng MySQL */
function now_dt(int $offset = 0): string
{
    return date('Y-m-d H:i:s', time() + $offset);
}

function ts(?string $dt): ?int
{
    return $dt ? strtotime($dt) : null;
}

function settings(bool $reload = false): array
{
    static $cache = null;
    if ($cache === null || $reload) {
        $cache = DEFAULT_SETTINGS;
        try {
            $saved = rows('SELECT `key`, value FROM settings');
        } catch (PDOException $e) {
            $saved = [];  // wala pang tables (i-run muna yung setup.php)
        }
        foreach ($saved as $r) {
            if (array_key_exists($r['key'], $cache)) {
                $cache[$r['key']] = json_decode($r['value'], true);
            }
        }
    }
    return $cache;
}

function set_setting(string $key, $value): void
{
    if (!array_key_exists($key, DEFAULT_SETTINGS)) {
        throw new InvalidArgumentException("Unknown setting $key");
    }
    q('INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
      [$key, json_encode($value)]);
    settings(true);
}
