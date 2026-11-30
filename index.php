<?php
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();
redirect(in_array($me['role'], STAFF, true) ? 'monitor.php' : 'me.php');
