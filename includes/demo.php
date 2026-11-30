<?php
// sample accounts at hats para ma-try yung system (gamit to ng setup.php)

const DEMO_USERS = [
    // username, pangalan, role, password
    ['supervisor', 'Ana Reyes', 'supervisor', 'super1234'],
    ['worker', 'Ben Cruz', 'worker', 'worker1234'],
    ['safety', 'Carla Santos (Safety Officer)', 'worker', 'safety1234'],
];
const DEMO_HATS = ['HAT-001', 'HAT-002', 'HAT-003', 'HAT-004'];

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
    foreach (DEMO_HATS as $hat) {
        q('INSERT INTO devices (id, label, secret, created_at) VALUES (?, ?, ?, ?)',
          [$hat, 'Panic hat ' . substr($hat, -3), bin2hex(random_bytes(16)), $now]);
    }
    q("INSERT INTO nodes (id, label, kind, created_at) VALUES ('C3', 'C3 gateway', 'supervisor', ?)", [$now]);
    set_setting('escalation_recipients', [$ids['safety']]);
}
