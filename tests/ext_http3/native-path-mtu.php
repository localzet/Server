<?php

declare(strict_types=1);

use Localzet\Server\Native\QuicEndpoint;

[$script, $remote, $certificate] = $argv;

function verifyPath(string $remote, string $certificate, bool $discover): void
{
    $cap = $discover ? 1452 : 1200;
    $endpoint = new QuicEndpoint([
        'client' => 1,
        'ca_file' => $certificate,
        'alpn' => 'localzet-native-client/1',
        'max_tx_udp_payload_size' => $cap,
        'pmtud' => $discover ? 1 : 0,
        'max_datagram_frame_size' => 1452,
        'max_datagram_payload_size' => 1388,
        'idle_timeout_ms' => 5000,
    ]);
    $socket = stream_socket_client('udp://' . $remote, $errno, $error, 2);
    if (!is_resource($socket)) {
        throw new RuntimeException($error);
    }
    try {
        stream_set_blocking($socket, false);
        QuicEndpoint::configurePmtuSocket($socket);
        $local = stream_socket_get_name($socket, false);
        $id = $endpoint->connect($remote, $local, 'localhost');
        if ($endpoint->getPathMaxUdpPayloadSize($id) !== 0) {
            throw new RuntimeException('Pending connection exposed path size.');
        }
        $connected = false;
        $sent = false;
        $payload = '';
        $deadline = hrtime(true) + 10_000_000_000;
        while (hrtime(true) < $deadline) {
            if ($connected && !$sent) {
                $path = $endpoint->getPathMaxUdpPayloadSize($id);
                $limit = $endpoint->getMaxDatagramSize($id);
                if ($path < 1200 || $path > $cap || $limit !== min(1388, $path - 64)) {
                    throw new RuntimeException("Invalid path/datagram limit: {$path}/{$limit}.");
                }
                // В adaptive режиме ждём ACK увеличенной PMTUD пробы.
                if (!$discover || $limit > 1200) {
                    $payload = str_repeat("\x00", $limit);
                    $sent = $endpoint->sendDatagram($id, $payload);
                }
            }
            foreach ($endpoint->drainOutput() as $packet) {
                if (strlen($packet['datagram']) > $cap) {
                    throw new RuntimeException('Outgoing UDP packet exceeds configured ceiling.');
                }
                if (QuicEndpoint::sendUdpPacket($socket, $packet['address'], $packet['datagram']) !== strlen($packet['datagram'])) {
                    throw new RuntimeException('UDP write failed.');
                }
            }
            $read = [$socket];
            $write = $except = [];
            if (stream_select($read, $write, $except, 0, 10000) === false) {
                throw new RuntimeException('UDP select failed.');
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
                if ($event['type'] === 'connected') {
                    $connected = true;
                } elseif ($event['type'] === 'closed') {
                    throw new RuntimeException('Path test closed: ' . json_encode($event));
                } elseif ($event['type'] === 'datagram') {
                    if (!$sent || $event['data'] !== $payload) {
                        throw new RuntimeException('Unexpected path DATAGRAM echo.');
                    }
                    $endpoint->abortConnection($id);
                    if ($endpoint->getPathMaxUdpPayloadSize($id) !== 0) {
                        throw new RuntimeException('Closed connection exposed path size.');
                    }
                    foreach ($endpoint->drainOutput() as $output) {
                        QuicEndpoint::sendUdpPacket($socket, $output['address'], $output['datagram']);
                    }
                    echo ($discover ? 'QUIC_PMTUD_GROWTH' : 'QUIC_FIXED_UDP_PAYLOAD') . '=ok payload=' . strlen($payload) . "\n";
                    return;
                }
            }
        }
        throw new RuntimeException('Path test exceeded deadline; path=' . $endpoint->getPathMaxUdpPayloadSize($id));
    } finally {
        fclose($socket);
    }
}

verifyPath($remote, $certificate, false);
verifyPath($remote, $certificate, true);
