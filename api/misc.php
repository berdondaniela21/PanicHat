<?php
// Small JSON actions used by the pages: ?do=read_notifications | beacon_position | buzz | sim
require __DIR__ . '/../includes/bootstrap.php';
if (!is_post()) json_out(['error' => 'POST required'], 405);
$data = json_decode(file_get_contents('php://input'), true) ?: [];

switch ($_GET['do'] ?? '') {
    case 'read_notifications':
        $me = require_login();
        q('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$me['id']]);
        json_out(['ok' => true]);

    case 'beacon_position':
        require_login('admin');
        $x = filter_var($data['x'] ?? null, FILTER_VALIDATE_FLOAT);
        $y = filter_var($data['y'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($x === false || $y === false) json_out(['error' => 'x and y required'], 400);
        $id = (string)($data['id'] ?? '');
        q('UPDATE beacons SET x = ?, y = ? WHERE id = ?', [min(100, max(0, $x)), min(100, max(0, $y)), $id]);
        audit('beacon_placed', sprintf('%s at %.1f%%, %.1f%%', $id, $x, $y));
        json_out(['ok' => true]);

    case 'buzz':
        require_login('admin', 'supervisor');
        json_out(['ok' => c3_command('BUZZ')]);

    case 'sim':
        require_login('admin');
        if (!SIM_ENABLED) json_out(['error' => 'Simulator is disabled in config.php'], 404);
        sim_hats();
        json_out(['result' => sim_action((string)($data['device'] ?? ''), (string)($data['action'] ?? ''))]);
}
json_out(['error' => 'Unknown action'], 404);
