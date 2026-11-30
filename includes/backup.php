<?php
// backup at restore ng database as normal na SQL file (isang line per statement) para kaya rin ng phpMyAdmin
// yung restore gumagana lang sa files na galing mismo sa app na to

const BACKUP_HEADER = '-- PanicHat backup';
const BACKUP_TABLES = ['users', 'devices', 'nodes', 'locations', 'alerts', 'alert_events', 'alert_notes',
                       'escalations', 'notifications', 'gateways', 'packet_log', 'audit_log', 'settings'];

function make_backup(): string
{
    ensure_nodes_table();
    $out = BACKUP_HEADER . ' ' . date('Y-m-d H:i:s') . "\nSET FOREIGN_KEY_CHECKS = 0;\n";
    foreach (BACKUP_TABLES as $t) {
        $out .= "DELETE FROM `$t`;\n";
        foreach (q("SELECT * FROM `$t`") as $r) {
            $vals = array_map(fn($v) => $v === null ? 'NULL' : db()->quote((string)$v), array_values($r));
            $out .= "INSERT INTO `$t` (`" . implode('`, `', array_keys($r)) . '`) VALUES (' . implode(', ', $vals) . ");\n";
        }
    }
    return $out . "SET FOREIGN_KEY_CHECKS = 1;\n";
}

/** error message ang balik, or null pag goods lahat */
function restore_backup(string $sql, string $backupDir): ?string
{
    if (!str_starts_with($sql, BACKUP_HEADER)) {
        return 'This is not a Panic Hat backup file.';
    }
    $lines = array_filter(explode("\n", $sql), fn($l) => trim($l) !== '' && !str_starts_with($l, '--'));
    $allowed = '/^(SET FOREIGN_KEY_CHECKS = [01];|DELETE FROM `(' . implode('|', BACKUP_TABLES) . ')`;|INSERT INTO `('
             . implode('|', BACKUP_TABLES) . ')` .*\);)$/s';
    foreach ($lines as $l) {
        if (!preg_match($allowed, $l)) {
            return 'The backup file contains unexpected statements; nothing was changed.';
        }
    }
    if (!preg_match("/^INSERT INTO `users` .*'supervisor'/m", $sql)) {
        return 'The backup has no supervisor account; nothing was changed.';
    }
    // save muna ng copy ng current data, just in case lang
    file_put_contents($backupDir . '/pre-restore-' . date('Ymd-His') . '.sql', make_backup());
    $pdo = db();
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->beginTransaction();
    try {
        foreach ($lines as $l) {
            if (!str_starts_with($l, 'SET ')) {
                $pdo->exec($l);
            }
        }
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        return 'Restore failed: ' . $e->getMessage();
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
    return null;
}
