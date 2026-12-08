<?php

declare(strict_types=1);

use Localzet\Server\Native\QuicEndpoint;

function pktinfoCheck(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

/** @param resource $socket */
function pktinfoReadable($socket): void
{
    $read = [$socket];
    $write = $except = [];
    pktinfoCheck(stream_select($read, $write, $except, 2) === 1, 'UDP datagram did not arrive.');
}

function testPacketInfo(bool $ipv6): void
{
    $wildcard = $ipv6 ? '[::]' : '0.0.0.0';
    $hosts = $ipv6 ? ['[::1]'] : ['127.0.0.1', '127.0.0.2'];
    $context = stream_context_create($ipv6 ? ['socket' => ['ipv6_v6only' => true]] : []);
    $server = @stream_socket_server("udp://{$wildcard}:0", $errno, $error, STREAM_SERVER_BIND, $context);
    if (!is_resource($server)) {
        if (!$ipv6) {
            throw new RuntimeException($error);
        }
        echo "QUIC_UDP_PKTINFO_IPV6=skipped\n";
        return;
    }
    $client = stream_socket_server('udp://' . $hosts[0] . ':0', $errno, $error, STREAM_SERVER_BIND, $context);
    if (!is_resource($client)) {
        fclose($server);
        throw new RuntimeException($error);
    }
    try {
        $bound = stream_socket_get_name($server, false);
        $peer = stream_socket_get_name($client, false);
        $port = (int)substr($bound, strrpos($bound, ':') + 1);
        stream_set_blocking($server, false);
        stream_set_blocking($client, false);
        QuicEndpoint::configureUdpPacketInfo($server, true);
        QuicEndpoint::configureUdpPacketInfo($server, true);
        QuicEndpoint::configurePmtuSocket($server);
        QuicEndpoint::configureUdpErrorQueue($server, true);
        pktinfoCheck(QuicEndpoint::receiveUdpPacketInfo($server) === null, 'PKTINFO receive must not block.');
        foreach ($hosts as $host) {
            $destination = $host . ':' . $port;
            foreach (["binary\0payload", '', str_repeat('p', 1452)] as $payload) {
                pktinfoCheck(QuicEndpoint::sendUdpPacket($client, $destination, $payload) === strlen($payload), 'UDP input failed.');
                pktinfoReadable($server);
                $packet = QuicEndpoint::receiveUdpPacketInfo($server);
                pktinfoCheck($packet !== null && $packet['address'] === $peer
                    && $packet['local_address'] === $destination && $packet['datagram'] === $payload
                    && $packet['interface_index'] > 0, 'Incorrect destination or interface: ' . json_encode($packet));
                // И с явным ifindex, и без него source IP должен совпадать с destination.
                foreach ([0, $packet['interface_index']] as $interface) {
                    pktinfoCheck(QuicEndpoint::sendUdpPacketFrom($server, $peer, $payload, $destination, $interface)
                        === strlen($payload), 'Source-selected UDP output failed.');
                    pktinfoReadable($client);
                    pktinfoCheck(
                        QuicEndpoint::receiveUdpPacket($client) === ['address' => $destination, 'datagram' => $payload],
                        'Reply source IP or port changed.'
                    );
                }
            }
        }
        $destination = $hosts[0] . ':' . $port;
        pktinfoCheck(
            QuicEndpoint::sendUdpPacketFrom($server, $peer, str_repeat('x', 65535), $destination) === false,
            'Oversized source-selected datagram was not dropped.'
        );
        foreach ([
            [$peer, $wildcard . ':' . $port, 0],
            [$peer, $hosts[0] . ':' . ($port === 65535 ? 65534 : $port + 1), 0],
            [$peer, $destination, -1],
            [$ipv6 ? '127.0.0.1:1234' : '[::1]:1234', $destination, 0],
        ] as [$remote, $source, $interface]) {
            try {
                QuicEndpoint::sendUdpPacketFrom($server, $remote, 'invalid', $source, $interface);
                throw new RuntimeException('Invalid source, destination or interface accepted.');
            } catch (ValueError) {
            }
        }
        // После выключения ancillary data не угадываем wildcard source.
        QuicEndpoint::configureUdpPacketInfo($server, false);
        pktinfoCheck(QuicEndpoint::sendUdpPacket($client, $destination, 'without-info') === 12, 'UDP input failed.');
        pktinfoReadable($server);
        pktinfoCheck(QuicEndpoint::receiveUdpPacketInfo($server) === null, 'Missing PKTINFO was accepted.');
        QuicEndpoint::configureUdpPacketInfo($server, true);
        pktinfoCheck(QuicEndpoint::sendUdpPacket($client, $destination, 'restored') === 8, 'UDP input failed.');
        pktinfoReadable($server);
        $packet = QuicEndpoint::receiveUdpPacketInfo($server);
        pktinfoCheck(
            $packet !== null && $packet['local_address'] === $destination && $packet['datagram'] === 'restored',
            'PKTINFO did not recover.'
        );
        QuicEndpoint::configureUdpErrorQueue($server, false);
        echo ($ipv6 ? 'QUIC_UDP_PKTINFO_IPV6' : 'QUIC_UDP_PKTINFO_IPV4_MULTI_ADDRESS') . "=ok\n";
    } finally {
        fclose($client);
        fclose($server);
    }
}

testPacketInfo(false);
testPacketInfo(true);

// Конкретный bind запрещает подмену локального IP даже при валидном порте.
$bound = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
$tcp = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!is_resource($bound) || !is_resource($tcp)) {
    throw new RuntimeException($error);
}
try {
    QuicEndpoint::configureUdpPacketInfo($bound, true);
    $local = stream_socket_get_name($bound, false);
    $port = substr($local, strrpos($local, ':') + 1);
    try {
        QuicEndpoint::sendUdpPacketFrom($bound, '127.0.0.1:1234', 'invalid', '127.0.0.2:' . $port);
        throw new RuntimeException('Source override on concrete bind accepted.');
    } catch (ValueError) {
    }
    try {
        QuicEndpoint::configureUdpPacketInfo($tcp, true);
        throw new RuntimeException('TCP accepted by UDP PKTINFO.');
    } catch (LogicException) {
    }
    pktinfoCheck(is_resource($bound) && is_resource($tcp), 'Borrowed descriptor closed.');
} finally {
    fclose($bound);
    fclose($tcp);
}
echo "QUIC_UDP_PKTINFO_VALIDATION=ok\n";

$dual = @stream_socket_server(
    'udp://[::]:0',
    $errno,
    $error,
    STREAM_SERVER_BIND,
    stream_context_create(['socket' => ['ipv6_v6only' => false]])
);
if (is_resource($dual)) {
    try {
        try {
            QuicEndpoint::configureUdpPacketInfo($dual, true);
            throw new RuntimeException('Unsupported dual-stack socket accepted.');
        } catch (LogicException) {
        }
        echo "QUIC_UDP_PKTINFO_REJECTS_DUAL_STACK=ok\n";
    } finally {
        fclose($dual);
    }
}
