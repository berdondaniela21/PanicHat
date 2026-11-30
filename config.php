<?php
// Settings for Panic Hat. On XAMPP just edit the defaults below.
// In Docker / Codespaces the values come from environment variables (see docker-compose.yml).
function env_or(string $name, $default) { $v = getenv($name); return $v === false ? $default : $v; }

// MySQL login (XAMPP: usually root with no password)
define('DB_HOST', env_or('DB_HOST', '127.0.0.1'));
define('DB_NAME', env_or('DB_NAME', 'panic_hat'));
define('DB_USER', env_or('DB_USER', 'root'));
define('DB_PASS', env_or('DB_PASS', ''));

// timezone used for every date and time
define('APP_TIMEZONE', env_or('APP_TIMEZONE', 'Asia/Singapore'));

// fake-hat simulator (admins only). Set to false when using real hats
define('SIM_ENABLED', filter_var(env_or('SIM_ENABLED', 'true'), FILTER_VALIDATE_BOOLEAN));

// folder name under htdocs on XAMPP (links need it). Docker serves from the root, so it sets BASE_URL to ''
define('BASE_URL', env_or('BASE_URL', '/PanicHat2'));

// C3 gateway: it hosts the "PanicHat" Wi-Fi at 192.168.4.1 and the site pulls hat data from it.
// The PC running the site must be joined to that Wi-Fi. Leave empty ('') to run without a gateway (simulator only).
define('C3_URL', env_or('C3_URL', 'http://192.168.4.1'));

// Load demo accounts and 4 demo workers automatically the first time the site starts (Docker sets this to 1)
define('AUTO_DEMO', filter_var(env_or('AUTO_DEMO', 'false'), FILTER_VALIDATE_BOOLEAN));
