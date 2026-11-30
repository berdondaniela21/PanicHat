<?php
// maliliit na functions na gamit ng lahat ng pages

const WORKER_TYPES = [
    'electrician' => 'Electrician',
    'hvac' => 'HVAC technician',
    'maintenance' => 'Maintenance',
    'other' => 'Other',
];
const STAFF = ['admin', 'supervisor'];

function h($s): string
{
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
}

function url(string $path = ''): string
{
    return BASE_URL . '/' . ltrim($path, '/');
}

function redirect(string $path): void
{
    header('Location: ' . url($path));
    exit;
}

function flash(string $msg, string $kind = 'ok'): void
{
    $_SESSION['flash'][] = [$kind, $msg];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function input(string $name): string
{
    return trim((string)($_POST[$name] ?? ''));
}

function is_post(): bool
{
    return $_SERVER['REQUEST_METHOD'] === 'POST';
}

function valid_id(string $s): bool
{
    return (bool)preg_match('/^[A-Za-z0-9_.-]{1,32}$/', $s);
}

/** buong date at time, example 2026-10-29 14:05:09 */
function fmt_dt(?string $dt): string
{
    return $dt ? date('Y-m-d H:i:s', strtotime($dt)) : '-';
}

/** pag today, oras lang. pag hindi, buong date */
function fmt_time(?string $dt): string
{
    if (!$dt) {
        return '-';
    }
    $t = strtotime($dt);
    return date('Y-m-d', $t) === date('Y-m-d') ? date('H:i:s', $t) : date('Y-m-d H:i', $t);
}

function ago(?string $dt): string
{
    if (!$dt) {
        return 'never';
    }
    $s = max(0, time() - strtotime($dt));
    if ($s < 60) return "$s s ago";
    if ($s < 3600) return intdiv($s, 60) . ' min ago';
    if ($s < 86400) return intdiv($s, 3600) . ' h ago';
    return intdiv($s, 86400) . ' d ago';
}

function status_badge(string $status): string
{
    $labels = ['NEW' => 'New', 'ESCALATED' => 'Escalated', 'ACKNOWLEDGED' => 'Acknowledged',
               'RESPONDING' => 'Responding', 'RESOLVED' => 'Resolved', 'FALSE_ALARM' => 'False alarm'];
    return '<span class="badge st-' . h($status) . '">' . h($labels[$status] ?? $status) . '</span>';
}

function battery_html(?int $pct, bool $low): string
{
    if ($pct === null) {
        return '<span class="muted">n/a</span>';
    }
    $w = max(0, min(100, $pct));
    return '<span class="battery' . ($low ? ' low' : '') . '"><span class="bar"><i style="width:' . $w . '%"></i></span>' . $w . '%</span>';
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';
}

function nav_link(string $file, string $label, array $also = [], string $extra = ''): string
{
    $on = in_array(basename($_SERVER['SCRIPT_NAME']), array_merge([$file], $also), true) ? ' on' : '';
    return '<a class="link' . $on . '" href="' . url($file) . '">' . h($label) . $extra . '</a>';
}

function client_ip(): ?string
{
    return $_SERVER['REMOTE_ADDR'] ?? null;
}
