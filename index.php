<?php
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();
redirect('monitor.php');
