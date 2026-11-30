<?php
// Gateway over Wi-Fi: the ESP32 gateway POSTs each received line here.
//   POST /PanicHat/api/ingest.php
//   Header: X-Gateway-Key: <key from Settings -> Gateway>
//   Body:   one or more gateway lines (see PROTOCOL.md), newline separated
// Every hat message is still checked for its own signature and replay counter.
require_once __DIR__ . '/../config.php';
date_default_timezone_set(APP_TIMEZONE);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/alerts.php';
require_once __DIR__ . '/../includes/ingest.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST required'], 405);
$key = settings()['gateway_key'];
if (!$key || !hash_equals($key, $_SERVER['HTTP_X_GATEWAY_KEY'] ?? '')) {
    json_out(['error' => 'Bad gateway key'], 403);
}
$results = [];
foreach (preg_split('/\r?\n/', file_get_contents('php://input')) as $line) {
    if (trim($line) !== '') {
        $results[] = process_line($line, 'http:' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
    }
}
json_out(['ok' => true, 'results' => $results]);
