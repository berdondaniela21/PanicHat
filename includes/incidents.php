<?php
// search para sa incidents, gamit to ng incident page at ng export

function incident_search(array $f, int $limit): array
{
    $sql = ALERT_SELECT . ' WHERE 1 = 1';
    $p = [];
    if (!empty($f['from']) && strtotime($f['from'])) {
        $sql .= ' AND a.triggered_at >= ?';
        $p[] = date('Y-m-d 00:00:00', strtotime($f['from']));
    }
    if (!empty($f['to']) && strtotime($f['to'])) {
        $sql .= ' AND a.triggered_at < ?';
        $p[] = date('Y-m-d 00:00:00', strtotime($f['to'] . ' +1 day'));
    }
    if (!empty($f['worker']) && ctype_digit((string)$f['worker'])) {
        $sql .= ' AND a.worker_id = ?';
        $p[] = (int)$f['worker'];
    }
    if (!empty($f['type']) && isset(ALERT_TYPES[$f['type']])) {
        $sql .= ' AND a.type = ?';
        $p[] = $f['type'];
    }
    if (($f['status'] ?? '') === 'ACTIVE') {
        $sql .= ' AND a.status IN (' . placeholders(ACTIVE_STATUSES) . ')';
        array_push($p, ...ACTIVE_STATUSES);
    } elseif (in_array($f['status'] ?? '', ALL_STATUSES, true)) {
        $sql .= ' AND a.status = ?';
        $p[] = $f['status'];
    }
    if ($qtext = trim($f['q'] ?? '')) {
        $sql .= ' AND (u.name LIKE ? OR w.worker_code LIKE ? OR a.device_id LIKE ? OR a.room LIKE ?
                  OR a.id IN (SELECT alert_id FROM alert_notes WHERE text LIKE ?))';
        array_push($p, ...array_fill(0, 5, "%$qtext%"));
    }
    $sql .= ' ORDER BY a.triggered_at DESC LIMIT ' . (int)$limit;
    return array_map('alert_view', rows($sql, $p));
}

function incident_filters(): array
{
    return array_intersect_key($_GET, array_flip(['from', 'to', 'worker', 'type', 'status', 'q']));
}
