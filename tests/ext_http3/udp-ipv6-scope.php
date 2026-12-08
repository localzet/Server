<?php

declare(strict_types=1);

use Localzet\Server\Native\QuicEndpoint;

function scopeCheck(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

// CI добавляет два link-local адреса только в изолированный network namespace
// тестового контейнера. В приложении не требуется CAP_NET_ADMIN.
$scope = (int)trim(file_get_contents('/sys/class/net/lo/ifindex'));
$ctx = stream_context_create(['socket' => ['ipv6_v6only' => true]]);
$server = stream_socket_server('udp://[::]:0', $errno, $error, STREAM_SERVER_BIND, $ctx);
$client = stream_socket_server('udp://[::]:0', $errno, $error, STREAM_SERVER_BIND, $ctx);
if (!is_resource($server) || !is_resource($client) || $scope < 1) {
    throw new RuntimeException('Scoped UDP fixture unavailable: ' . $error);
}
try {
    $serverPort = (int)substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    $clientPort = (int)substr(strrchr(stream_socket_get_name($client, false), ':'), 1);
    $local = "[fe80::a1%{$scope}]:{$serverPort}";
    $peer = "[fe80::a2%{$scope}]:{$clientPort}";
    QuicEndpoint::configureUdpPacketInfo($server, true);
    QuicEndpoint::configureUdpPacketInfo($client, true);
    foreach (["bin\0ary", '', str_repeat('p', 1452)] as $payload) {
        scopeCheck(
            QuicEndpoint::sendUdpPacketFrom($client, $local, $payload, $peer) === strlen($payload),
            'Scoped UDP input failed.'
        );
        $read = [$server];
        $write = $except = [];
        scopeCheck(stream_select($read, $write, $except, 2) === 1, 'Scoped UDP input missing.');
        $packet = QuicEndpoint::receiveUdpPacketInfo($server, true);
        scopeCheck($packet === [
            'address' => $peer,
            'datagram' => $payload,
            'local_address' => $local,
            'interface_index' => $scope,
        ], 'Scoped packet info mismatch: ' . json_encode($packet));
        scopeCheck(
            QuicEndpoint::sendUdpPacketFrom($server, $peer, $payload, $local, $scope) === strlen($payload),
            'Scoped UDP reply failed.'
        );
        $read = [$client];
        $write = $except = [];
        scopeCheck(stream_select($read, $write, $except, 2) === 1, 'Scoped UDP reply missing.');
        $packet = QuicEndpoint::receiveUdpPacketInfo($client, true);
        scopeCheck($packet === [
            'address' => $local,
            'datagram' => $payload,
            'local_address' => $peer,
            'interface_index' => $scope,
        ], 'Scoped UDP reply used another interface.');
    }
    // Передачу scoped metadata нужно включить явно: старый IPC не понимает zone.
    scopeCheck(QuicEndpoint::sendUdpPacketFrom($client, $local, 'off', $peer) === 3, 'Scoped fixture send failed.');
    $read = [$server];
    $write = $except = [];
    scopeCheck(stream_select($read, $write, $except, 2) === 1, 'Scoped input missing.');
    scopeCheck(QuicEndpoint::receiveUdpPacketInfo($server) === null, 'Legacy receive exposed scoped path.');
    try {
        QuicEndpoint::sendUdpPacketFrom($server, $peer, 'bad', $local, $scope + 1);
        throw new RuntimeException('Conflicting interface accepted.');
    } catch (ValueError) {
    }
    echo "QUIC_UDP_IPV6_LINK_LOCAL=ok\n";
} finally {
    fclose($client);
    fclose($server);
}
