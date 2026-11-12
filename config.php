<?php
// settings ng Panic Hat project. palitan mo lang para mag-match sa XAMPP mo

// MySQL login (sa XAMPP usually root tapos walang password)
define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'panic_hat');
define('DB_USER', 'root');
define('DB_PASS', '');

// timezone na gamit natin sa lahat ng date at time
define('APP_TIMEZONE', 'Asia/Singapore');

// pang-on ng fake hat simulator para ma-test kahit wala pang hardware (admin lang makakakita)
// gawin mong false pag gagamit na ng totoong hats
define('SIM_ENABLED', true);

// pangalan ng folder natin sa htdocs (kailangan to ng links, wag kalimutan)
define('BASE_URL', '/PanicHat2');
