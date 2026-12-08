<?php

declare(strict_types=1);

use Localzet\Server\Native\QuicEndpoint;

[$script, $certificate, $privateKey] = $argv;
$key = random_bytes(32);
$wrongKey = random_bytes(32);
$workerCount = 4;
$serverAddress = '127.0.0.1:4433';
$baseOptions = [
    'certificate' => $certificate,
    'private_key' => $privateKey,
    'alpn' => 'localzet-worker/1',
    'allow_rebinding' => 1,
    'allow_ip_migration' => 1,
    'max_connections' => 64,
    'max_half_open_connections' => 64,
    'worker_route_key' => $key,
];
$clientOptions = [
    'client' => 1,
    'ca_file' => $certificate,
    'alpn' => 'localzet-worker/1',
    'idle_timeout_ms' => 15000,
];
function routingAssert(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}
foreach ([
    ['worker_id' => 0, 'worker_route_key' => 'short'],
    ['worker_id' => 65536],
    ['worker_id' => -1],
    ['worker_id' => '1'],
] as $invalid) {
    try {
        new QuicEndpoint(array_replace($baseOptions, $invalid));
        throw new RuntimeException('Invalid worker options accepted.');
    } catch (ValueError) {
    }
}
try {
    new QuicEndpoint($clientOptions + ['worker_id' => 0, 'worker_route_key' => $key]);
    throw new RuntimeException('Client accepted server CID policy.');
} catch (ValueError) {
}
foreach ([['short', 4], [$key, 0], [$key, 65537]] as [$invalidKey, $invalidCount]) {
    try {
        QuicEndpoint::routePacket('', $invalidKey, $invalidCount);
        throw new RuntimeException('Invalid route classifier options accepted.');
    } catch (ValueError) {
    }
}
foreach (['', "\x40", "\xc0\x00\x00\x00\x01", str_repeat("\x00", 19)] as $invalid) {
    routingAssert(QuicEndpoint::routePacket($invalid, $key, $workerCount) === null, 'Malformed packet routed.');
}

$workers = [];
for ($i = 0; $i < $workerCount; ++$i) {
    $workers[$i] = new QuicEndpoint($baseOptions + ['worker_id' => $i]);
}
$clients = [];
$expectedWorkers = [];
$seenWorkers = [];
$serverIds = [];
$echoed = [];
$shortPackets = [];
$count = 24;
for ($i = 0; $i < $count; ++$i) {
    $address = '127.0.0.1:' . (22000 + $i);
    $client = new QuicEndpoint($clientOptions);
    $id = $client->connect($serverAddress, $address, 'localhost');
    $initialPackets = $client->drainOutput();
    routingAssert(count($initialPackets) > 0, 'Initial missing.');
    $initial = $initialPackets[0]['datagram'];
    $owner = QuicEndpoint::routePacket($initial, $key, $workerCount);
    routingAssert(is_int($owner) && $owner >= 0 && $owner < $workerCount
        && QuicEndpoint::routePacket($initial, $key, $workerCount) === $owner, 'Initial route unstable.');
    $mask = str_repeat("\0", $workerCount);
    routingAssert(QuicEndpoint::routePacket($initial, $key, $workerCount, $mask) === null, 'Initial admitted without an available worker.');
    $alternate = ($owner + 1) % $workerCount;
    $mask[$alternate] = "\1";
    routingAssert(QuicEndpoint::routePacket($initial, $key, $workerCount, $mask) === $alternate, 'Initial was not reassigned.');
    $expectedWorkers[$address] = $owner;
    $seenWorkers[$owner] = true;
    $clients[$address] = [$client, $id, 'worker:' . $address];
    foreach ($initialPackets as $packet) {
        routingAssert(QuicEndpoint::routePacket($packet['datagram'], $key, $workerCount) === $owner, 'Initial packet changed worker.');
        $workers[$owner]->receive($packet['datagram'], $address, $serverAddress);
    }
}
routingAssert(count($seenWorkers) > 1, 'Initial distribution did not exercise multiple workers.');
$deadline = hrtime(true) + 10_000_000_000;
while (count($echoed) < $count && hrtime(true) < $deadline) {
    foreach ($clients as $address => [$client, $id, $payload]) {
        foreach ($client->drainOutput() as $packet) {
            $data = $packet['datagram'];
            $owner = QuicEndpoint::routePacket($data, $key, $workerCount);
            routingAssert($owner === $expectedWorkers[$address], 'Connection packet changed worker.');
            if ((ord($data[0]) & 0x80) === 0) {
                $shortPackets[$address] = $data;
            }
            $workers[$owner]->receive($data, $address, $serverAddress);
        }
        foreach ($client->pollEvents() as $event) {
            routingAssert($event['connection_id'] === $id, 'Client ID crossed a worker.');
            if ($event['type'] === 'connected') {
                $stream = $client->openStream($id);
                routingAssert($stream === 0, 'Unexpected stream ID.');
                $client->submitStream($id, $stream, $payload);
            } elseif ($event['type'] === 'stream') {
                routingAssert($event['stream_id'] === 0 && $event['data'] === $payload, 'Echo crossed a worker.');
                $echoed[$address] = true;
            } elseif ($event['type'] === 'closed') {
                throw new RuntimeException('Client closed: ' . json_encode($event));
            }
        }
        if (($timeout = $client->nextTimeout()) !== null && $timeout <= 0.0) {
            $client->handleTimeout();
        }
    }
    foreach ($workers as $owner => $worker) {
        foreach ($worker->pollEvents() as $event) {
            $id = $event['connection_id'];
            if ($event['type'] === 'connected') {
                $address = $event['remote_address'];
                routingAssert($expectedWorkers[$address] === $owner && !isset($serverIds[$owner][$id]), 'Unexpected worker connection.');
                $serverIds[$owner][$id] = $address;
            } elseif ($event['type'] === 'stream') {
                $address = $serverIds[$owner][$id];
                routingAssert($event['data'] === $clients[$address][2], 'Server stream crossed a worker.');
                $worker->submitStream($id, $event['stream_id'], $event['data']);
            } elseif ($event['type'] === 'closed') {
                throw new RuntimeException('Worker closed: ' . json_encode($event));
            }
        }
        if (($timeout = $worker->nextTimeout()) !== null && $timeout <= 0.0) {
            $worker->handleTimeout();
        }
        foreach ($worker->drainOutput() as $packet) {
            $address = $packet['address'];
            routingAssert($expectedWorkers[$address] === $owner, 'Output crossed worker.');
            $clients[$address][0]->receive($packet['datagram'], $serverAddress, $address);
        }
    }
    usleep(1000);
}
routingAssert(count($echoed) === $count && count($shortPackets) === $count, 'Worker echo timed out.');
foreach ($shortPackets as $address => $data) {
    $owner = $expectedWorkers[$address];
    routingAssert(QuicEndpoint::routePacket($data, $key, $workerCount, str_repeat("\0", $workerCount)) === $owner, 'Established CID was rerouted during drain.');
    // Short header: первый байт, затем 18 байт CID. Проверяем каждый байт CID.
    for ($i = 1; $i <= 18; ++$i) {
        $altered = $data;
        $altered[$i] = chr(ord($altered[$i]) ^ 1);
        routingAssert(QuicEndpoint::routePacket($altered, $key, $workerCount) === null, 'Tampered CID routed.');
    }
    routingAssert(QuicEndpoint::routePacket($data, $wrongKey, $workerCount) === null, 'Foreign generation key accepted.');
    if ($owner > 0) {
        routingAssert(QuicEndpoint::routePacket($data, $key, $owner) === null, 'Unavailable worker accepted.');
    }
    // Даже ошибочно доставленный пакет не создаёт соединение на другом worker-е.
    $wrongWorker = $workers[($owner + 1) % $workerCount];
    $before = $wrongWorker->getRoutingStats();
    $wrongWorker->receive($data, $address, $serverAddress);
    routingAssert($wrongWorker->getRoutingStats() === $before && $wrongWorker->pollEvents() === [], 'Foreign worker modified state.');
}
foreach ($workers as $owner => $worker) {
    foreach ($serverIds[$owner] ?? [] as $id => $address) {
        $worker->abortConnection($id);
    }
    routingAssert($worker->getRoutingStats() === ['connections' => 0, 'active_cids' => 0, 'initial_aliases' => 0], 'Worker routes leaked.');
}
echo "QUIC_WORKER_CID_ROUTING=ok\n";
echo "QUIC_WORKER_CID_AUTHENTICATION=ok\n";
