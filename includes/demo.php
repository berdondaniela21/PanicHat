<?php
// sample accounts, hats at beacons para ma-try yung system (gamit to ng setup.php)

const DEMO_USERS = [
    // username, pangalan, role, password
    ['admin', 'Ana Reyes', 'admin', 'admin1234'],
    ['supervisor', 'Ben Cruz', 'supervisor', 'super1234'],
    ['safety', 'Carla Santos (Safety Officer)', 'supervisor', 'safety1234'],
];
const DEMO_WORKERS = [
    // username, pangalan, worker id, type, hat, area   (password: tech1234)
    ['tech1', 'Dan Mendoza', 'W-001', 'electrician', 'HAT-001', 'Building A - Electrical room'],
    ['tech2', 'Ella Garcia', 'W-002', 'hvac', 'HAT-002', 'Building A - Roof HVAC'],
    ['tech3', 'Fil Ramos', 'W-003', 'maintenance', 'HAT-003', 'Building B - Basement'],
    ['tech4', 'Gia Torres', 'W-004', 'electrician', 'HAT-004', 'Yard - Substation'],
];
const DEMO_BEACONS = [
    ['BCN-01', 'Electrical Room', 18, 25], ['BCN-02', 'Boiler Room', 50, 22], ['BCN-03', 'Server Room', 82, 25],
    ['BCN-04', 'Corridor', 50, 55], ['BCN-05', 'Storage', 18, 78], ['BCN-06', 'Loading Bay', 80, 78],
];

function run_schema(): void
{
    $sql = file_get_contents(__DIR__ . '/../database.sql');
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (explode(';', $sql) as $stmt) {
        if (trim($stmt) !== '') {
            db()->exec($stmt);
        }
    }
}

function seed_demo(): void
{
    $now = now_dt();
    $ids = [];
    foreach (DEMO_USERS as [$username, $name, $role, $pw]) {
        q('INSERT INTO users (username, name, role, password_hash, created_at) VALUES (?, ?, ?, ?, ?)',
          [$username, $name, $role, password_hash($pw, PASSWORD_DEFAULT), $now]);
        $ids[$username] = (int)db()->lastInsertId();
    }
    foreach (DEMO_WORKERS as [$username, $name, $code, $type, $hat, $area]) {
        q('INSERT INTO devices (id, label, secret, created_at) VALUES (?, ?, ?, ?)',
          [$hat, 'Panic hat ' . substr($hat, -3), bin2hex(random_bytes(16)), $now]);
        q("INSERT INTO users (username, name, role, password_hash, created_at) VALUES (?, ?, 'technician', ?, ?)",
          [$username, $name, password_hash('tech1234', PASSWORD_DEFAULT), $now]);
        q('INSERT INTO workers (worker_code, user_id, worker_type, device_id, assigned_area, created_at) VALUES (?, ?, ?, ?, ?, ?)',
          [$code, (int)db()->lastInsertId(), $type, $hat, $area, $now]);
    }
    foreach (DEMO_BEACONS as $b) {
        q('INSERT INTO beacons (id, room_name, x, y) VALUES (?, ?, ?, ?)', $b);
    }
    set_setting('escalation_recipients', [$ids['safety']]);
    set_setting('gps_bounds', ['lat_min' => 14.5985, 'lat_max' => 14.6005, 'lon_min' => 120.9830, 'lon_max' => 120.9855]);
}
