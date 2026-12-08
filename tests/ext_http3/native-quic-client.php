<?php

declare(strict_types=1);

use Localzet\Server\Native\QuicEndpoint;

[$script, $remote, $certificate, $untrusted] = $argv;

function verifyClient(string $remote, string $caFile, string $name, string $alpn, bool $success): void
{
    $endpoint = new QuicEndpoint([
        'client' => 1,
        'ca_file' => $caFile,
        'alpn' => $alpn,
        'idle_timeout_ms' => 3000,
        'max_body_bytes' => 65536,
    ]);
    $socket = stream_socket_client('udp://' . $remote, $errno, $error, 2);
    if (!is_resource($socket)) {
        throw new RuntimeException($error);
    }
    try {
        stream_set_blocking($socket, false);
        $local = stream_socket_get_name($socket, false);
        $id = $endpoint->connect($remote, $local, $name);
        $connected = false;
        $firstOutput = true;
        $payload = str_repeat("quic-client\x00", 256);
        $deadline = hrtime(true) + 8_000_000_000;
        while (hrtime(true) < $deadline) {
            $packets = $endpoint->drainOutput();
            if ($firstOutput) {
                if ($packets === [] || strlen($packets[0]['datagram']) < 1200) {
                    throw new RuntimeException('Client did not emit a padded Initial.');
                }
                $firstOutput = false;
            }
            foreach ($packets as $packet) {
                if ($packet['address'] !== $remote || fwrite($socket, $packet['datagram']) !== strlen($packet['datagram'])) {
                    throw new RuntimeException('Client UDP output failed.');
                }
            }
            $read = [$socket];
            $write = $except = [];
            if (stream_select($read, $write, $except, 0, 10000) === false) {
                throw new RuntimeException('Client UDP select failed.');
            }
            if ($read !== []) {
                $packet = stream_socket_recvfrom($socket, 65535);
                if (is_string($packet) && $packet !== '') {
                    $endpoint->receive($packet, $remote, $local);
                }
            }
            if (($timeout = $endpoint->nextTimeout()) !== null && $timeout <= 0.0) {
                $endpoint->handleTimeout();
            }
            foreach ($endpoint->pollEvents() as $event) {
                if ($event['connection_id'] !== $id) {
                    throw new RuntimeException('Unexpected client connection ID.');
                }
                if ($event['type'] === 'connected') {
                    if (!$success || $connected) {
                        throw new RuntimeException('Unexpected verified handshake.');
                    }
                    $connected = true;
                    $stream = $endpoint->openStream($id);
                    if ($stream !== 0) {
                        throw new RuntimeException('Unexpected client stream ID.');
                    }
                    $endpoint->submitStream($id, $stream, $payload);
                } elseif ($event['type'] === 'closed') {
                    if ($success || $connected) {
                        throw new RuntimeException('Verified client closed before echo: ' . json_encode($event));
                    }
                    return;
                } elseif ($event['type'] === 'stream') {
                    if (!$success || !$connected || $event['stream_id'] !== 0 || $event['data'] !== $payload) {
                        throw new RuntimeException('Invalid native client echo.');
                    }
                    $endpoint->abortConnection($id);
                    foreach ($endpoint->drainOutput() as $output) {
                        fwrite($socket, $output['datagram']);
                    }
                    return;
                }
            }
        }
        throw new RuntimeException('Client test exceeded deadline.');
    } finally {
        fclose($socket);
    }
}

verifyClient($remote, $certificate, 'localhost', 'localzet-native-client/1', true);
echo "NATIVE_QUIC_CLIENT_RETRY_ECHO=ok\n";
verifyClient($remote, $certificate, 'wrong.example', 'localzet-native-client/1', false);
echo "NATIVE_QUIC_CLIENT_HOSTNAME_REJECTED=ok\n";
verifyClient($remote, $untrusted, 'localhost', 'localzet-native-client/1', false);
echo "NATIVE_QUIC_CLIENT_UNTRUSTED_REJECTED=ok\n";
verifyClient($remote, $certificate, 'localhost', 'wrong-alpn', false);
echo "NATIVE_QUIC_CLIENT_ALPN_REJECTED=ok\n";
