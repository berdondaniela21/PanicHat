<?php
// USB serial bridge: reads gateway lines from a COM port and stores them.
// Run in a Command Prompt and leave it open:
//   C:\xampp\php\php.exe C:\xampp\htdocs\PanicHat\bridge\serial_bridge.php COM5 [baud]
// It also runs the periodic checks (escalation, lost contact) every few seconds,
// so alerts escalate even when no browser is open.
if (PHP_SAPI !== 'cli') exit('Run from the command line.');
require __DIR__ . '/../includes/bootstrap.php';

$port = $argv[1] ?? null;
$baud = (int)($argv[2] ?? 115200);
if (!$port) exit("Usage: php serial_bridge.php COM5 [baud]\n");

while (true) {
    if (stripos(PHP_OS, 'WIN') === 0) {
        exec("mode $port BAUD=$baud PARITY=N DATA=8 STOP=1 to=on dtr=off rts=off", $o, $rc);
        $device = '\\\\.\\' . $port;
    } else {
        exec('stty -F ' . escapeshellarg($port) . " $baud raw -echo", $o, $rc);
        $device = $port;
    }
    $fh = @fopen($device, 'r+b');
    if (!$fh) {
        echo date('H:i:s') . " Cannot open $port; is the gateway plugged in? Retrying in 5 s\n";
        sleep(5);
        continue;
    }
    echo date('H:i:s') . " Connected to gateway on $port @ $baud\n";
    stream_set_blocking($fh, false);
    $buffer = '';
    $lastTick = 0;
    while (!feof($fh)) {
        $chunk = fread($fh, 1024);
        if ($chunk === false) break;
        $buffer .= $chunk;
        while (($nl = strpos($buffer, "\n")) !== false) {
            $line = trim(substr($buffer, 0, $nl));
            $buffer = substr($buffer, $nl + 1);
            if ($line !== '') {
                try {
                    echo date('H:i:s') . ' ' . process_line($line, "serial:$port") . "\n";
                } catch (Throwable $e) {
                    echo date('H:i:s') . ' ERROR ' . $e->getMessage() . "\n";
                }
            }
        }
        if (time() - $lastTick >= 3) {
            maybe_tick();
            $lastTick = time();
        }
        if ($chunk === '') usleep(50000);
    }
    fclose($fh);
    echo date('H:i:s') . " Lost $port; reconnecting\n";
    sleep(2);
}
