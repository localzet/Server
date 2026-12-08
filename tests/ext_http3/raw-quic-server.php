<?php

declare(strict_types=1);

use Localzet\Server\Native\QuicEndpoint;

[$script, $certificate, $key, $ready, $trace] = $argv;
$options = [
    'certificate' => $certificate,
    'private_key' => $key,
    'alpn' => 'localzet-raw-test/1',
    'max_body_bytes' => 1024 * 1024,
    'max_streams' => 32,
];
foreach (['', 'h3', 'h3-29', str_repeat('a', 256)] as $invalid) {
    try {
        new QuicEndpoint(array_replace($options, ['alpn' => $invalid]));
        throw new RuntimeException('Invalid raw ALPN was accepted.');
    } catch (ValueError) {
    }
}
$endpoint = new QuicEndpoint($options);
if (method_exists($endpoint, 'submitResponse')) {
    throw new RuntimeException('Raw endpoint exposes HTTP response API.');
}
$socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($socket)) {
    throw new RuntimeException($error);
}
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
        $packet = stream_socket_recvfrom($socket, 65535, 0, $remote);
        if (is_string($packet) && $packet !== '') {
            $endpoint->receive($packet, $remote, $local);
        }
    }
    if (($timeout = $endpoint->nextTimeout()) !== null && $timeout <= 0.0) {
        $endpoint->handleTimeout();
    }
    foreach ($endpoint->pollEvents() as $event) {
        if ($event['type'] !== 'stream') {
            continue;
        }
        file_put_contents($trace, json_encode([
            'id' => $event['stream_id'],
            'bidirectional' => $event['bidirectional'],
            'length' => strlen($event['data']),
            'sha256' => hash('sha256', $event['data']),
        ]) . "\n", FILE_APPEND);
        if ($event['bidirectional'] && ($event['stream_id'] & 1) === 0) {
            $endpoint->submitStream($event['connection_id'], $event['stream_id'], $event['data']);
        }
        if ($event['data'] === 'open-server-streams') {
            $bidi = $endpoint->openStream($event['connection_id']);
            $uni = $endpoint->openStream($event['connection_id'], false);
            if ($bidi === null || $uni === null || ($bidi & 3) !== 1 || ($uni & 3) !== 3) {
                throw new RuntimeException('Unexpected server stream IDs or flow control.');
            }
            $endpoint->submitStream($event['connection_id'], $bidi, "server-bidi\x00");
            $endpoint->submitStream($event['connection_id'], $uni, "server-uni\x00");
        }
    }
    foreach ($endpoint->drainOutput() as $packet) {
        if (stream_socket_sendto($socket, $packet['datagram'], 0, $packet['address']) !== strlen($packet['datagram'])) {
            throw new RuntimeException('UDP output failed.');
        }
    }
}
