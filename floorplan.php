<?php
// pinapakita yung floor plan pero pag naka-login ka lang (bawal buksan directly yung uploads folder)
require __DIR__ . '/includes/bootstrap.php';
require_login('supervisor', 'worker');
$name = settings()['floorplan'];
$path = $name ? __DIR__ . '/uploads/' . basename($name) : null;
if (!$path || !is_file($path)) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . (getimagesize($path)['mime'] ?? 'application/octet-stream'));
header('Cache-Control: private, no-cache');
readfile($path);
