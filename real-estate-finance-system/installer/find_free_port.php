<?php

declare(strict_types=1);

/**
 * Prints the first free TCP port on 127.0.0.1 starting at $argv[1]
 * (default 8100), scanning up to 100 ports. Used by start.bat instead of
 * parsing `netstat` output in batch, which has no reliable built-in way
 * to test "is this port actually free" - actually trying to bind a
 * socket is the only real answer.
 */
$start = isset($argv[1]) ? (int) $argv[1] : 8100;
if ($start < 1024 || $start > 65000) {
    $start = 8100;
}

for ($port = $start; $port < $start + 100; $port++) {
    $socket = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
    if ($socket !== false) {
        fclose($socket);
        echo $port;
        exit(0);
    }
}

fwrite(STDERR, "No free port found in range {$start}-" . ($start + 99) . ".\n");
exit(1);
