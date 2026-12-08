<?php

declare(strict_types=1);

use Localzet\Server\Native\QuicEndpoint;

function testUdpPolicy(string $host, bool $required): void
{
    $receiver = @stream_socket_server("udp://{$host}:0", $errno, $error, STREAM_SERVER_BIND);
    if (!is_resource($receiver)) {
        if ($required) {
            throw new RuntimeException($error);
        }
        echo "QUIC_UDP_PMTU_IPV6=skipped\n";
        return;
    }
    $sender = stream_socket_server("udp://{$host}:0", $errno, $error, STREAM_SERVER_BIND);
    if (!is_resource($sender)) {
        fclose($receiver);
        throw new RuntimeException($error);
    }
    try {
        $address = stream_socket_get_name($receiver, false);
        if (!is_string($address)) {
            throw new RuntimeException('UDP address unavailable.');
        }
        stream_set_blocking($sender, false);
        stream_set_timeout($receiver, 2);
        QuicEndpoint::configurePmtuSocket($sender);
        QuicEndpoint::configurePmtuSocket($sender);
        // 65535 байт превышают допустимый UDP payload и дают EMSGSIZE.
        if (QuicEndpoint::sendUdpPacket($sender, $address, str_repeat('x', 65535)) !== false) {
            throw new RuntimeException('Oversized UDP packet must be discarded.');
        }
        foreach (["binary\x00data", '', 'after-emsgsize'] as $payload) {
            if (QuicEndpoint::sendUdpPacket($sender, $address, $payload) !== strlen($payload)
                || stream_socket_recvfrom($receiver, 65535) !== $payload) {
                throw new RuntimeException('UDP socket did not preserve packet boundaries.');
            }
        }
        echo ($required ? 'QUIC_UDP_PMTU_IPV4' : 'QUIC_UDP_PMTU_IPV6') . "=ok\n";
    } finally {
        fclose($sender);
        fclose($receiver);
    }
}

testUdpPolicy('127.0.0.1', true);
testUdpPolicy('[::1]', false);
$tcp = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!is_resource($tcp)) {
    throw new RuntimeException($error);
}
try {
    try {
        QuicEndpoint::configurePmtuSocket($tcp);
        throw new RuntimeException('TCP stream accepted by UDP policy.');
    } catch (LogicException) {
    }
    try {
        QuicEndpoint::sendUdpPacket($tcp, '127.0.0.1:1', 'invalid');
        throw new RuntimeException('TCP stream accepted by UDP sender.');
    } catch (LogicException) {
    }
    if (!is_resource($tcp)) {
        throw new RuntimeException('Native policy closed borrowed descriptor.');
    }
} finally {
    fclose($tcp);
}
echo "QUIC_UDP_PMTU_REJECTS_TCP=ok\n";
