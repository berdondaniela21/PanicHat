<?php
// Supervisor/worker: acknowledge, responding, resolve, false_alarm or note.
require __DIR__ . '/../includes/bootstrap.php';
$me = require_login('supervisor', 'worker');
if (!is_post()) json_out(['error' => 'POST required'], 405);

$data = json_decode(file_get_contents('php://input'), true) ?: [];
$id = (int)($data['id'] ?? 0);
$action = (string)($data['action'] ?? '');
$note = trim((string)($data['note'] ?? '')) ?: null;

db()->beginTransaction();
$error = apply_action($id, $action, $me, $note);
if ($error) {
    db()->rollBack();
    json_out(['error' => $error], 409);
}
audit("alert_$action", "alert #$id" . ($note ? ': ' . mb_substr($note, 0, 200) : ''));
db()->commit();
json_out(['ok' => true]);
