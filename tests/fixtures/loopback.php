<?php
declare(strict_types=1);

// One connection, ephemeral port, no external service. Publish the port only after binding.
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), "\n";
$socket = stream_socket_accept($server, 5);
stream_set_timeout($socket, 5);
if ($argv[1] === 'http') {
    while (($line = fgets($socket)) !== false && $line !== "\r\n") {
    }
    usleep(15000);
    fwrite($socket, "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Length: 2\r\n\r\n");
    if (isset($argv[2])) {
        usleep(30000);
    }
    fwrite($socket, 'ok');
    exit;
}

// RESP arrays of bulk strings from real clients. Never run destructive commands on a developer's Redis.
while (($line = fgets($socket)) !== false) {
    $args = [];
    for ($n = (int) substr($line, 1); $n > 0; --$n) {
        $length = (int) substr(fgets($socket), 1);
        $args[] = substr(stream_get_contents($socket, $length + 2), 0, $length);
    }
    fwrite($socket, match (strtoupper($args[0])) {
        'KEYS', 'HELLO' => "*0\r\n",
        'GET' => "$-1\r\n",
        'CLIENT', 'SET', 'FLUSHALL', 'FLUSHDB' => "+OK\r\n",
        default => "-ERR unexpected command\r\n",
    });
}
