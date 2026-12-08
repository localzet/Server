<?php

declare(strict_types=1);

use Localzet\Server\Native\QuicEndpoint;

[$script, $certificate, $key, $ready] = $argv;
$endpoint = new QuicEndpoint([
    'certificate' => $certificate,
    'private_key' => $key,
    'alpn' => 'localzet-native-client/1',
    'allow_rebinding' => 1,
    'allow_ip_migration' => 1,
    'streaming_receive' => 1,
    'max_body_bytes' => 65536,
    'idle_timeout_ms' => 15000,
]);
$socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($socket)) {
    throw new RuntimeException($error);
}
try {
    stream_set_blocking($socket, false);
    $local = stream_socket_get_name($socket, false);
    file_put_contents($ready, $local);
    $deadline = hrtime(true) + 60_000_000_000;
    while (hrtime(true) < $deadline) {
        $read = [$socket];
        $write = $except = [];
        if (stream_select($read, $write, $except, 0, 1000) === false) {
            throw new RuntimeException('UDP select failed.');
        }
        if ($read !== []) {
            $data = stream_socket_recvfrom($socket, 65535, 0, $remote);
            if (is_string($data) && $data !== '') {
                $endpoint->receive($data, $remote, $local);
            }
        }
        if (($timeout = $endpoint->nextTimeout()) !== null && $timeout <= 0.0) {
            $endpoint->handleTimeout();
        }
        foreach ($endpoint->pollEvents() as $event) {
            if ($event['type'] !== 'stream_data') {
                continue;
            }
            $id = $event['connection_id'];
            $stream = $event['stream_id'];
            // Тест передаёт маленькие сообщения последовательно, дожидаясь echo.
            if ($event['data'] !== '' && $endpoint->writeStream($id, $stream, $event['data']) !== strlen($event['data'])) {
                throw new RuntimeException('Migration peer echo was blocked.');
            }
            if ($event['fin']) {
                $endpoint->finishStream($id, $stream);
            }
        }
        foreach ($endpoint->drainOutput() as $packet) {
            if (stream_socket_sendto($socket, $packet['datagram'], 0, $packet['address']) !== strlen($packet['datagram'])) {
                throw new RuntimeException('Migration peer UDP output failed.');
            }
        }
    }
} finally {
    fclose($socket);
}
