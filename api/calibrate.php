<?php
require __DIR__ . '/../includes/bootstrap.php';
$me = require_login('supervisor');
if (!is_post()) json_out(['error' => 'POST required'], 405);
$body = json_decode(file_get_contents('php://input'), true);
$deviceId = trim((string)(is_array($body) ? ($body['device_id'] ?? '') : ''));
if ($deviceId === '' || !val('SELECT COUNT(*) FROM devices WHERE id = ? AND active = 1', [$deviceId])) {
    json_out(['error' => 'Choose a registered, active hat.'], 400);
}
if (!c3_enabled()) json_out(['error' => 'The gateway is not configured.'], 503);
$gateway = c3_get('/api/events?after=0', 1.5);
if (!$gateway || empty($gateway['hat']['id'])) json_out(['error' => 'The gateway cannot currently see a hat. Check the hat connection and try again.'], 503);
if (!hash_equals($deviceId, (string)$gateway['hat']['id'])) {
    json_out(['error' => 'The hat connected to the gateway is ' . $gateway['hat']['id'] . ', not ' . $deviceId . '.'], 409);
}
if (!c3_command('CAL')) json_out(['error' => 'Could not send the calibration command. Check that the hat is connected over Wi-Fi or LoRa.'], 503);
audit('hat_calibration_requested', 'Hat ' . $deviceId . ' calibration requested');
json_out(['ok' => true, 'message' => 'Calibration command sent. Keep the head still and wait for the hat vibration pattern.']);
