<?php
// Technician: "I'm OK" on their own active alert.
require __DIR__ . '/../includes/bootstrap.php';
$me = require_login('technician');
if (!is_post()) json_out(['error' => 'POST required'], 405);

$data = json_decode(file_get_contents('php://input'), true) ?: [];
$a = get_alert((int)($data['id'] ?? 0));
if (!$a || (int)$a['worker_user_id'] !== (int)$me['id']) {
    json_out(['error' => 'Alert not found'], 404);  // never reveal other workers' alerts
}
if (!in_array($a['status'], ACTIVE_STATUSES, true)) {
    json_out(['error' => 'This alert is already closed.'], 409);
}
if (!$a['worker_ok_at']) {
    worker_ok($a, 'Web app', (int)$me['id']);
    audit('alert_worker_ok', "alert #{$a['id']}");
}
json_out(['ok' => true]);
