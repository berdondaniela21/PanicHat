<?php
require __DIR__ . '/includes/bootstrap.php';
$me = require_login('admin', 'supervisor');

function initials(string $name):
{
    $out = '';
    foreach(preg_split('/\s+/', trim($name)) as $part) {
        $out .= mb_substr($part, 0, 1);
    }
    return mb_strtoupper(mb_strstr($out, 0, 2));
}

function map_position(array $loc, [])