<?php
// Reads gateway lines from standard input. Use it to connect MQTT:
//   mosquitto_sub -t "panichat/+/rx" | C:\xampp\php\php.exe C:\xampp\htdocs\PanicHat\bridge\stdin_bridge.php
if (PHP_SAPI !== 'cli') exit('Run from the command line.');
require __DIR__ . '/../includes/bootstrap.php';

while (($line = fgets(STDIN)) !== false) {
    if (trim($line) === '') continue;
    try {
        echo date('H:i:s') . ' ' . process_line($line, 'mqtt') . "\n";
        maybe_tick();
    } catch (Throwable $e) {
        echo date('H:i:s') . ' ERROR ' . $e->getMessage() . "\n";
    }
}
