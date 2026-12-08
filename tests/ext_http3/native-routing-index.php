<?php

declare(strict_types=1);

use Localzet\Server\Native\QuicEndpoint;

[$script, $certificate, $key] = $argv;
$serverAddress = '127.0.0.1:4433';
$serverOptions = [
    'certificate' => $certificate,
    'private_key' => $key,
    'alpn' => 'localzet-routing/1',
    'max_connections' => 64,
    'max_half_open_connections' => 64,
    'max_output_bytes' => 1048576,
    'idle_timeout_ms' => 10000,
];
$clientOptions = [
    'client' => 1,
    'ca_file' => $certificate,
    'alpn' => 'localzet-routing/1',
    'idle_timeout_ms' => 10000,
];
$empty = ['connections' => 0, 'active_cids' => 0, 'initial_aliases' => 0];

function checkRouting(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

// Одинаковый Initial DCID от разных UDP tuple не должен смешивать handshake.
$server = new QuicEndpoint(array_replace($serverOptions, ['max_half_open_connections' => 2]));
$client = new QuicEndpoint($clientOptions);
$cid = $client->connect($serverAddress, '127.0.0.1:20001', 'localhost');
$initial = $client->drainOutput()[0]['datagram'];
checkRouting($server->getRoutingStats() === $empty, 'New server has routing entries.');
$server->receive($initial, '127.0.0.1:20001', $serverAddress);
$first = $server->getRoutingStats();
checkRouting($first['connections'] === 1 && $first['initial_aliases'] === 1 && $first['active_cids'] >= 1, 'Initial route missing.');
$server->receive($initial, '127.0.0.1:20001', $serverAddress);
checkRouting($server->getRoutingStats() === $first, 'Duplicate Initial allocated a second route.');
$server->receive($initial, '127.0.0.1:20002', $serverAddress);
$second = $server->getRoutingStats();
checkRouting($second['connections'] === 2 && $second['initial_aliases'] === 2, 'Initial alias was not isolated by peer tuple.');
$server->receive($initial, '127.0.0.1:20003', $serverAddress);
checkRouting($server->getRoutingStats() === $second, 'Half-open limit was bypassed.');
$server->abortConnection(1);
$server->abortConnection(2);
checkRouting($server->getRoutingStats() === $empty, 'Pending connection routes leaked.');
$client->abortConnection($cid);
checkRouting($client->getRoutingStats() === $empty, 'Pending client routes leaked.');
unset($server, $client);
echo "QUIC_INITIAL_ROUTE_ISOLATION=ok\n";

// Одинаковые peer tuple и Initial DCID на разных локальных IP независимы.
$server = new QuicEndpoint(array_replace($serverOptions, ['local_address_metadata' => 1]));
$client = new QuicEndpoint($clientOptions);
$cid = $client->connect($serverAddress, '127.0.0.1:20001', 'localhost');
$initial = $client->drainOutput()[0]['datagram'];
foreach (['127.0.0.1:4433', '127.0.0.2:4433'] as $local) {
    $server->receive($initial, '127.0.0.1:20001', $local);
    $output = $server->drainOutput();
    checkRouting($output !== [], 'Missing local-path handshake output.');
    foreach ($output as $packet) {
        checkRouting(($packet['local_address'] ?? '') === $local, 'Handshake output used another local IP.');
    }
}
checkRouting($server->getRoutingStats()['connections'] === 2, 'Initial aliases crossed local addresses.');
$server->abortConnection(1);
$server->abortConnection(2);
checkRouting($server->getRoutingStats() === $empty, 'Multi-address routing entries leaked.');
echo "QUIC_INITIAL_LOCAL_ADDRESS_ISOLATION=ok\n";
unset($server, $client);

// Синтетические ifindex позволяют проверить изоляцию независимо от сетевого
// окружения CI. Одинаковый Initial и IP, но разные зоны — разные маршруты.
$server = new QuicEndpoint($serverOptions + ['local_address_metadata' => 1]);
$client = new QuicEndpoint($clientOptions);
$cid = $client->connect('[::1]:4433', '[::1]:20001', 'localhost');
$initial = $client->drainOutput()[0]['datagram'];
foreach ([3, 2147483647] as $zone) {
    $remote = "[fe80::2%{$zone}]:20001";
    $local = "[fe80::1%{$zone}]:4433";
    $server->receive($initial, $remote, $local);
    $output = $server->drainOutput();
    checkRouting($output !== [], 'Missing scoped handshake output.');
    foreach ($output as $packet) {
        checkRouting(
            $packet['address'] === $remote && ($packet['local_address'] ?? '') === $local,
            'Scoped handshake output lost its zone.'
        );
    }
    $snapshot = $server->getRoutingStats();
    $server->receive($initial, $remote, $local);
    checkRouting($server->getRoutingStats() === $snapshot, 'Duplicate scoped Initial allocated a route.');
}
checkRouting($server->getRoutingStats()['connections'] === 2, 'Initial aliases crossed interface zones.');
foreach ([
    ['[fe80::2]:20001', '[fe80::1%3]:4433'],
    ['[fe80::2%0]:20001', '[fe80::1%3]:4433'],
    ['[fe80::2%03]:20001', '[fe80::1%3]:4433'],
    ['[fe80::2%2147483648]:20001', '[fe80::1%3]:4433'],
    ['[fe80::2%eth0]:20001', '[fe80::1%3]:4433'],
    ['[::1%3]:20001', '[fe80::1%3]:4433'],
    ['[fe80::2%4]:20001', '[fe80::1%3]:4433'],
] as [$remote, $local]) {
    try {
        $server->receive($initial, $remote, $local);
        throw new RuntimeException('Invalid scoped path accepted.');
    } catch (ValueError) {
    }
}
checkRouting($server->getRoutingStats()['connections'] === 2, 'Invalid scope modified route table.');
$server->abortConnection(1);
$server->abortConnection(2);
checkRouting($server->getRoutingStats() === $empty, 'Scoped routes leaked.');
echo "QUIC_IPV6_SCOPE_INITIAL_ISOLATION=ok\n";
echo "QUIC_IPV6_SCOPE_VALIDATION=ok\n";
unset($server, $client);

// Независимые TLS-соединения с одинаковым stream ID на одном endpoint.
$server = new QuicEndpoint($serverOptions + ['local_address_metadata' => 1]);
$clients = [];
$serverIds = [];
$echoed = [];
$lastShort = [];
$count = 24;
for ($i = 0; $i < $count; ++$i) {
    $address = '127.0.0.1:' . (21000 + $i);
    $client = new QuicEndpoint($clientOptions);
    $id = $client->connect($serverAddress, $address, 'localhost');
    $clients[$address] = [$client, $id, 'payload:' . $address];
}
$deadline = hrtime(true) + 10_000_000_000;
while (count($echoed) < $count && hrtime(true) < $deadline) {
    foreach ($clients as $address => [$client, $id, $payload]) {
        foreach ($client->drainOutput() as $packet) {
            if ((ord($packet['datagram'][0]) & 0x80) === 0) {
                $lastShort[$address] = $packet['datagram'];
            }
            $server->receive($packet['datagram'], $address, $serverAddress);
        }
        foreach ($client->pollEvents() as $event) {
            checkRouting($event['connection_id'] === $id, 'Client ID crossed a route.');
            if ($event['type'] === 'connected') {
                $stream = $client->openStream($id);
                checkRouting($stream === 0, 'Unexpected stream ID.');
                $client->submitStream($id, $stream, $payload);
            } elseif ($event['type'] === 'stream') {
                checkRouting($event['data'] === $payload && $event['stream_id'] === 0, 'Echo crossed a connection.');
                $echoed[$address] = true;
            } elseif ($event['type'] === 'closed') {
                throw new RuntimeException('Client closed before echo: ' . json_encode($event));
            }
        }
        if (($timeout = $client->nextTimeout()) !== null && $timeout <= 0.0) {
            $client->handleTimeout();
        }
    }
    foreach ($server->pollEvents() as $event) {
        $id = $event['connection_id'];
        if ($event['type'] === 'connected') {
            $address = $event['remote_address'];
            checkRouting(($event['local_address'] ?? '') === $serverAddress, 'Connected event lost local address.');
            checkRouting(isset($clients[$address]) && !isset($serverIds[$id]), 'Unexpected connected route.');
            $serverIds[$id] = $address;
        } elseif ($event['type'] === 'stream') {
            $address = $serverIds[$id] ?? '';
            checkRouting(isset($clients[$address]) && $event['data'] === $clients[$address][2], 'Server stream crossed a connection.');
            $server->submitStream($id, $event['stream_id'], $event['data']);
        } elseif ($event['type'] === 'closed') {
            throw new RuntimeException('Server closed before echo: ' . json_encode($event));
        }
    }
    if (($timeout = $server->nextTimeout()) !== null && $timeout <= 0.0) {
        $server->handleTimeout();
    }
    foreach ($server->drainOutput() as $packet) {
        $address = $packet['address'];
        checkRouting(($packet['local_address'] ?? '') === $serverAddress, 'Output lost local address.');
        checkRouting(isset($clients[$address]), 'Unexpected output route.');
        $clients[$address][0]->receive($packet['datagram'], $serverAddress, $address);
    }
    usleep(1000);
}
checkRouting(count($echoed) === $count && count($serverIds) === $count, 'Concurrent routing echo timed out.');
$stats = $server->getRoutingStats();
checkRouting($stats['connections'] === $count && $stats['initial_aliases'] === $count
    && $stats['active_cids'] >= $count && $stats['active_cids'] <= 8 * $count, 'Invalid active routing cardinality.');
// Даже известный CID на другом destination IP не закрывает соединение.
$server->pollEvents();
$server->drainOutput();
foreach ($lastShort as $address => $packet) {
    $server->receive($packet, $address, '127.0.0.2:4433');
}
checkRouting($server->getRoutingStats() === $stats && $server->pollEvents() === []
    && $server->drainOutput() === [], 'Wrong local destination affected active connections.');
echo "QUIC_WRONG_LOCAL_PATH_IGNORED=ok\n";
foreach ($serverIds as $id => $address) {
    $server->abortConnection($id);
    checkRouting($server->getPathMaxUdpPayloadSize($id) === 0, 'Stale ID survived close.');
}
checkRouting($server->getRoutingStats() === $empty, 'Active server routes leaked.');
// Старый short-header пакет не может создать новое соединение.
foreach ($lastShort as $address => $packet) {
    $server->receive($packet, $address, $serverAddress);
}
checkRouting($server->getRoutingStats() === $empty, 'Retired CID resurrected a connection.');
foreach ($clients as [$client, $id]) {
    $client->abortConnection($id);
    checkRouting($client->getRoutingStats() === $empty, 'Active client routes leaked.');
}
echo "QUIC_CID_INDEX_CONCURRENT=ok\n";
echo "QUIC_CID_INDEX_CLEANUP=ok\n";
