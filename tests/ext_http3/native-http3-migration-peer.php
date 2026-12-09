<?php

declare(strict_types=1);

use Localzet\Server\Native\Http3Endpoint;

[$script, $certificate, $key, $ready] = $argv;
$endpoint = new Http3Endpoint([
    'certificate' => $certificate,
    'private_key' => $key,
    'allow_rebinding' => 1,
    'allow_ip_migration' => 1,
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
    $validated = [];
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
            $id = $event['connection_id'];
            if ($event['type'] === 'path_validated') {
                $validated[$id] = $event['remote_address'];
            } elseif ($event['type'] === 'closed') {
                unset($validated[$id]);
            } elseif ($event['type'] === 'request') {
                $endpoint->submitResponse($id, $event['stream_id'], 200, [
                    'x-peer-address' => $event['remote_address'],
                    'x-validated-address' => $validated[$id] ?? 'none',
                ], hash('sha256', $event['body']));
            }
        }
        foreach ($endpoint->drainOutput() as $packet) {
            if (stream_socket_sendto($socket, $packet['datagram'], 0, $packet['address']) !== strlen($packet['datagram'])) {
                throw new RuntimeException('HTTP/3 migration peer UDP output failed.');
            }
        }
    }
} finally {
    fclose($socket);
}
