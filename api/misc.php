<?php
// Small JSON actions used by the pages: ?do=read_notifications | buzz
require __DIR__ . '/../includes/bootstrap.php';
if (!is_post()) json_out(['error' => 'POST required'], 405);
$data = json_decode(file_get_contents('php://input'), true) ?: [];

switch ($_GET['do'] ?? '') {
    case 'read_notifications':
        $me = require_login();
        q('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$me['id']]);
        json_out(['ok' => true]);

    case 'buzz':
        require_login('supervisor', 'worker');
        json_out(['ok' => c3_command('BUZZ')]);

}
json_out(['error' => 'Unknown action'], 404);
