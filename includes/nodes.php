<?php
// Nodes = the network boxes around the hats. Two kinds:
//   supervisor  the node the supervisor side talks to (the C3 that hosts the Wi-Fi and forwards alerts to this site)
//   repeater    a regular node that only extends range / relays traffic
// Hats are not nodes; they live in the "devices" table.

const NODE_KINDS = ['supervisor' => 'Supervisor node', 'repeater' => 'Repeater node'];

/** Older databases were created before nodes existed, so make the table on demand. */
function ensure_nodes_table(): void
{
    ensure_link_columns();
    db()->exec("CREATE TABLE IF NOT EXISTS `nodes` (
        `id` varchar(32) NOT NULL,
        `label` varchar(100) DEFAULT NULL,
        `kind` enum('supervisor','repeater') NOT NULL DEFAULT 'repeater',
        `ip` varchar(45) DEFAULT NULL,
        `last_seen` datetime DEFAULT NULL,
        `active` tinyint(1) NOT NULL DEFAULT 1,
        `created_at` datetime NOT NULL,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

/** Older databases do not have the per-link columns yet (Wi-Fi seen / LoRa seen). Add them once. */
function ensure_link_columns(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    foreach (['wifi_seen', 'lora_seen'] as $col) {
        if (!db()->query("SHOW COLUMNS FROM `devices` LIKE '$col'")->fetch()) {
            db()->exec("ALTER TABLE `devices` ADD COLUMN `$col` datetime DEFAULT NULL AFTER `last_seen`");
        }
    }
}

function node_rows(): array
{
    ensure_nodes_table();
    $limit = (int)settings()['offline_after_seconds'];
    $out = [];
    foreach (rows("SELECT * FROM nodes ORDER BY FIELD(kind, 'supervisor', 'repeater'), id") as $n) {
        $age = $n['last_seen'] ? time() - strtotime($n['last_seen']) : null;
        $n['status'] = !$n['active'] ? 'inactive' : ($age === null ? 'never' : ($age <= $limit ? 'online' : 'offline'));
        $out[] = $n;
    }
    return $out;
}
