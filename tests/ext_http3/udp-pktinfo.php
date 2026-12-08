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

// Один AF_INET6 descriptor одновременно обслуживает IPv4 и IPv6.
$dual = @stream_socket_server(
    'udp://[::]:0',
    $errno,
    $error,
    STREAM_SERVER_BIND,
    stream_context_create(['socket' => ['ipv6_v6only' => false]])
);
if (!is_resource($dual)) {
    echo "QUIC_UDP_PKTINFO_DUAL_STACK=skipped\n";
    exit(0);
}
$clients = [];
try {
    $bound = stream_socket_get_name($dual, false);
    $port = (int)substr($bound, strrpos($bound, ':') + 1);
    stream_set_blocking($dual, false);
    QuicEndpoint::configureUdpPacketInfo($dual, true);
    QuicEndpoint::configurePmtuSocket($dual);
    QuicEndpoint::configureUdpErrorQueue($dual, true);
    foreach (['127.0.0.1', '[::1]'] as $host) {
        $client = stream_socket_server("udp://{$host}:0", $errno, $error, STREAM_SERVER_BIND);
        if (!is_resource($client)) {
            throw new RuntimeException($error);
        }
        stream_set_blocking($client, false);
        $clients[$host] = $client;
    }
    $paths = [
        ['127.0.0.1', '127.0.0.2:' . $port],
        ['[::1]', '[::1]:' . $port],
        ['127.0.0.1', '127.0.0.1:' . $port],
    ];
    // Чередуем семейства на одном descriptor; IPv4 не должен стать mapped IPv6.
    foreach (["bin\0ary", '', str_repeat('p', 1452)] as $payload) {
        foreach ($paths as [$host, $destination]) {
            $client = $clients[$host];
            $peer = stream_socket_get_name($client, false);
            pktinfoCheck(QuicEndpoint::sendUdpPacket($client, $destination, $payload) === strlen($payload), 'Dual-stack input failed.');
            pktinfoReadable($dual);
            $packet = QuicEndpoint::receiveUdpPacketInfo($dual);
            pktinfoCheck($packet !== null && $packet['address'] === $peer
                && $packet['local_address'] === $destination && $packet['datagram'] === $payload
                && $packet['interface_index'] > 0, 'Dual-stack path normalization failed: ' . json_encode($packet));
            foreach ([0, $packet['interface_index']] as $interface) {
                pktinfoCheck(
                    QuicEndpoint::sendUdpPacketFrom($dual, $peer, $payload, $destination, $interface) === strlen($payload),
                    'Dual-stack output failed.'
                );
                pktinfoReadable($client);
                pktinfoCheck(
                    QuicEndpoint::receiveUdpPacket($client) === ['address' => $destination, 'datagram' => $payload],
                    'Dual-stack reply used another source.'
                );
            }
        }
    }
    echo "QUIC_UDP_PKTINFO_DUAL_STACK=ok\n";

    // Не принимаем mixed family и mapped input от приложения.
    foreach ([
        ['127.0.0.1:1234', '[::1]:' . $port],
        ['[::1]:1234', '127.0.0.1:' . $port],
        ['[::ffff:127.0.0.1]:1234', '[::ffff:127.0.0.2]:' . $port],
        ['127.0.0.1:1234', '0.0.0.0:' . $port],
    ] as [$remote, $source]) {
        try {
            QuicEndpoint::sendUdpPacketFrom($dual, $remote, 'invalid', $source);
            throw new RuntimeException('Invalid dual-stack path accepted.');
        } catch (ValueError) {
        }
    }
    QuicEndpoint::configureUdpPacketInfo($dual, false);
    foreach ($paths as [$host, $destination]) {
        pktinfoCheck(QuicEndpoint::sendUdpPacket($clients[$host], $destination, 'off') === 3, 'UDP input failed.');
        pktinfoReadable($dual);
        pktinfoCheck(QuicEndpoint::receiveUdpPacketInfo($dual) === null, 'Disabled ancillary data accepted.');
    }
    QuicEndpoint::configureUdpPacketInfo($dual, true);
    // Ошибки ICMP обеих IP family приходят на тот же error queue.
    foreach ($paths as [$host, $source]) {
        $dead = stream_socket_server("udp://{$host}:0", $errno, $error, STREAM_SERVER_BIND);
        if (!is_resource($dead)) {
            throw new RuntimeException($error);
        }
        $deadAddress = stream_socket_get_name($dead, false);
        fclose($dead);
        pktinfoCheck(QuicEndpoint::sendUdpPacketFrom($dual, $deadAddress, 'icmp', $source) === 4, 'ICMP fixture send failed.');
        $records = [];
        $deadline = hrtime(true) + 2_000_000_000;
        while ($records === [] && hrtime(true) < $deadline) {
            $records = QuicEndpoint::pollUdpErrors($dual);
            usleep(1000);
        }
        $record = $records[0] ?? null;
        $v6 = $host === '[::1]';
        pktinfoCheck(
            $record !== null && $record['address'] === $deadAddress
            && $record['origin'] === ($v6 ? 3 : 2) && $record['type'] === ($v6 ? 1 : 3)
            && $record['code'] === ($v6 ? 4 : 3) && !$record['packet_too_big'],
            'Dual-stack error queue lost family/address: ' . json_encode($records)
        );
        $client = $clients[$host];
        pktinfoCheck(QuicEndpoint::sendUdpPacket($client, $source, 'live') === 4, 'UDP recovery input failed.');
        pktinfoReadable($dual);
        $packet = QuicEndpoint::receiveUdpPacketInfo($dual);
        pktinfoCheck(
            $packet !== null && $packet['local_address'] === $source && $packet['datagram'] === 'live',
            'PKTINFO did not recover after ICMP.'
        );
    }
    QuicEndpoint::configureUdpErrorQueue($dual, false);
    echo "QUIC_UDP_DUAL_STACK_ICMP=ok\n";
    echo "QUIC_UDP_DUAL_STACK_VALIDATION=ok\n";
} finally {
    foreach ($clients as $client) {
        fclose($client);
    }
    fclose($dual);
}
