<?php

declare(strict_types=1);

use Localzet\Server\Native\QuicEndpoint;

function testErrorQueue(string $host, bool $required): void
{
    $sink = @stream_socket_server("udp://{$host}:0", $errno, $error, STREAM_SERVER_BIND);
    if (!is_resource($sink)) {
        if ($required) {
            throw new RuntimeException($error);
        }
        echo "QUIC_UDP_ERRQUEUE_IPV6=skipped\n";
        return;
    }
    $sender = stream_socket_server("udp://{$host}:0", $errno, $error, STREAM_SERVER_BIND);
    if (!is_resource($sender)) {
        fclose($sink);
        throw new RuntimeException($error);
    }
    try {
        $address = stream_socket_get_name($sink, false);
        $senderAddress = stream_socket_get_name($sender, false);
        if (!is_string($address) || !is_string($senderAddress)) {
            throw new RuntimeException('UDP address unavailable.');
        }
        stream_set_blocking($sender, false);
        QuicEndpoint::configurePmtuSocket($sender);
        QuicEndpoint::configureUdpErrorQueue($sender, true);
        if (QuicEndpoint::pollUdpErrors($sender) !== []) {
            throw new RuntimeException('New UDP error queue must be empty.');
        }
        foreach ([0, 65] as $limit) {
            try {
                QuicEndpoint::pollUdpErrors($sender, $limit);
                throw new RuntimeException('Invalid error batch accepted.');
            } catch (ValueError) {
            }
        }
        // Обычная UDP датаграмма не должна исчезнуть при чтении MSG_ERRQUEUE.
        QuicEndpoint::sendUdpPacket($sink, $senderAddress, "normal\x00packet");
        if (QuicEndpoint::pollUdpErrors($sender) !== []
            || QuicEndpoint::receiveUdpPacket($sender) !== ['address' => $address, 'datagram' => "normal\x00packet"]) {
            throw new RuntimeException('Error queue consumed ordinary UDP data.');
        }
        fclose($sink);
        $sink = null;
        // Свободный локальный порт вызывает настоящее ICMP Port Unreachable.
        QuicEndpoint::sendUdpPacket($sender, $address, 'unreachable');
        // Pending ICMP не превращается в fatal exception обычного receive.
        if (QuicEndpoint::receiveUdpPacket($sender) !== null) {
            throw new RuntimeException('ICMP error appeared as UDP payload.');
        }
        $deadline = hrtime(true) + 2_000_000_000;
        $event = null;
        while (hrtime(true) < $deadline) {
            foreach (QuicEndpoint::pollUdpErrors($sender, 1) as $record) {
                if ($record['address'] === $address && !$record['packet_too_big']
                    && $record['mtu'] === null && $record['errno'] > 0) {
                    $event = $record;
                    break 2;
                }
            }
            usleep(1000);
        }
        if ($event === null) {
            throw new RuntimeException('Local ICMP error did not arrive.');
        }
        // Linux IPv4 ICMP type 3/code 3, IPv6 type 1/code 4.
        if ($event['origin'] !== ($required ? 2 : 3)
            || $event['type'] !== ($required ? 3 : 1)
            || $event['code'] !== ($required ? 3 : 4)) {
            throw new RuntimeException('Unexpected ICMP error: ' . json_encode($event));
        }
        if (QuicEndpoint::pollUdpErrors($sender) !== []) {
            throw new RuntimeException('Error queue did not drain.');
        }
        QuicEndpoint::configureUdpErrorQueue($sender, false);
        if (!is_resource($sender)) {
            throw new RuntimeException('Error queue closed the borrowed socket.');
        }
        echo ($required ? 'QUIC_UDP_ERRQUEUE_IPV4' : 'QUIC_UDP_ERRQUEUE_IPV6') . "=ok\n";
    } finally {
        if (is_resource($sink)) {
            fclose($sink);
        }
        fclose($sender);
    }
}

testErrorQueue('127.0.0.1', true);
testErrorQueue('[::1]', false);
