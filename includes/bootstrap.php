<?php
// ito yung unang nilo-load ng lahat ng pages

require_once __DIR__ . '/../config.php';
date_default_timezone_set(APP_TIMEZONE);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/alerts.php';
require_once __DIR__ . '/status.php';
require_once __DIR__ . '/ingest.php';
require_once __DIR__ . '/nodes.php';
require_once __DIR__ . '/c3.php';
require_once __DIR__ . '/tick.php';

if (PHP_SAPI !== 'cli') {
    session_set_cookie_params(['lifetime' => 0, 'path' => BASE_URL . '/', 'httponly' => true, 'samesite' => 'Lax']);
    session_name('PANICHAT');
    session_start();
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');

    try {
        db();
    } catch (PDOException $e) {
        http_response_code(500);
        exit('<h1>Cannot connect to MySQL</h1><p>Start MySQL in the XAMPP Control Panel and check config.php. ('
             . htmlspecialchars($e->getMessage()) . ')</p>');
    }
    if (!val("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'users'", [DB_NAME])
        && basename($_SERVER['SCRIPT_NAME']) !== 'setup.php') {
        redirect('setup.php');
    }
    if (AUTO_DEMO && basename($_SERVER['SCRIPT_NAME']) !== 'setup.php' && !val('SELECT COUNT(*) FROM users')) {
        require_once __DIR__ . '/demo.php';
        seed_demo();
        set_setting('gateway_key', bin2hex(random_bytes(16)));
    }
    check_csrf();
}
