<?php
// pang-download ng incidents as CSV or PDF (same filters lang ng incidents.php)
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/incidents.php';
require __DIR__ . '/includes/pdf.php';
$me = require_login('admin', 'supervisor');

$format = $_GET['format'] ?? 'csv';
$f = incident_filters();
$list = incident_search($f, 100000);
$notes = [];
foreach (rows('SELECT n.alert_id, n.time, n.text, u.name FROM alert_notes n LEFT JOIN users u ON u.id = n.user_id ORDER BY n.time') as $n) {
    $notes[$n['alert_id']][] = '[' . fmt_dt($n['time']) . " {$n['name']}] {$n['text']}";
}
audit('export_incidents', strtoupper($format) . ', ' . count($list) . ' rows, filters=' . json_encode($f));
$stamp = date('Ymd-Hi');
$d = fn($v) => $v ? fmt_dt($v) : '';

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=incidents-$stamp.csv");
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");  // need to kasi kung wala, magulo yung characters sa Excel, like bakit
    fputcsv($out, ['ID', 'Type', 'Status', 'Worker ID', 'Worker', 'Device', 'Triggered', 'Received', 'Acknowledged',
                   'Acknowledged by', 'Responding', 'Handler', 'Escalated', 'Resolved', 'Closed by', 'Location',
                   'Worker OK', 'Notes']);
    foreach ($list as $a) {
        fputcsv($out, [$a['id'], $a['type_label'], $a['status'], $a['worker_code'], $a['worker_name'], $a['device_id'],
                       $d($a['triggered_at']), $d($a['received_at']), $d($a['acknowledged_at']), $a['ack_name'],
                       $d($a['responding_at']), $a['handler_name'], $d($a['escalated_at']), $d($a['resolved_at']),
                       $a['resolved_name'], $a['location'], $d($a['worker_ok_at']), implode(' | ', $notes[$a['id']] ?? [])]);
    }
    exit;
}

$filters = [];
foreach ($f as $k => $v) {
    if ($v !== '') $filters[] = "$k=$v";
}
$lines = ['Generated ' . fmt_dt(now_dt()) . " by {$me['name']}    Records: " . count($list),
          'Filters: ' . ($filters ? implode(', ', $filters) : 'none'), ''];
$header = sprintf('%5s  %-14s %-12s %-24s %-19s  %-19s  %-19s  %-18s %s',
                  'ID', 'Type', 'Status', 'Worker', 'Triggered', 'Acknowledged', 'Resolved', 'Handler', 'Location');
$lines[] = $header;
$lines[] = str_repeat('-', strlen($header));
foreach ($list as $a) {
    $lines[] = sprintf('%5d  %-14s %-12s %-24.24s %-19s  %-19s  %-19s  %-18.18s %s',
                       $a['id'], $a['type_label'], $a['status'], trim($a['worker_code'] . ' ' . $a['worker_name']),
                       $d($a['triggered_at']), $d($a['acknowledged_at']), $d($a['resolved_at']),
                       $a['handler_name'] ?? '', $a['location']);
    foreach ($notes[$a['id']] ?? [] as $note) {
        $lines[] = '       note: ' . $note;
    }
}
header('Content-Type: application/pdf');
header("Content-Disposition: attachment; filename=incidents-$stamp.pdf");
echo text_pdf('Panic Hat - Incident Report', $lines);
