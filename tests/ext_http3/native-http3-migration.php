<?php

declare(strict_types=1);

use Localzet\Server\Native\Http3Endpoint;

[$script, $remote, $certificate] = $argv;
foreach ([
    ['client' => 1, 'allow_rebinding' => 1],
    ['client' => 1, 'client_migration' => 2],
    ['client_migration' => 1],
    ['allow_ip_migration' => 1],
] as $invalid) {
    try {
        new Http3Endpoint($invalid);
        throw new RuntimeException('Invalid HTTP/3 migration configuration accepted.');
    } catch (ValueError) {
    }
}
$endpoint = new Http3Endpoint([
    'client' => 1,
    'client_migration' => 1,
    'ca_file' => $certificate,
    'idle_timeout_ms' => 15000,
]);
$sockets = [];
try {
    foreach (['127.0.0.1:0', '127.0.0.2:0', '127.0.0.3:0'] as $bind) {
        $context = stream_context_create(['socket' => ['bindto' => $bind]]);
        $socket = stream_socket_client('udp://' . $remote, $errno, $error, 2, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($socket)) {
            throw new RuntimeException($error);
        }
        stream_set_blocking($socket, false);
        $local = stream_socket_get_name($socket, false);
        if (!is_string($local) || isset($sockets[$local]) || !str_starts_with($local, substr($bind, 0, -1))) {
            fclose($socket);
            throw new RuntimeException('UDP bind did not select the requested source address.');
        }
        $sockets[$local] = $socket;
    }
    [$original, $candidate, $blackhole] = array_keys($sockets);
    $id = $endpoint->connect($remote, $original, 'localhost');
    if ($endpoint->migrateLocalAddress($id, $candidate)) {
        throw new RuntimeException('HTTP/3 migration started before handshake.');
    }
    $stage = 'handshake';
    $stream = null;
    $validated = false;
    $failed = false;
    $candidatePackets = 0;
    $blackholePackets = 0;
    $deadline = hrtime(true) + 12_000_000_000;
    while (hrtime(true) < $deadline) {
        if ($stage === 'ready') {
            if ($endpoint->migrateLocalAddress($id, $original)) {
                throw new RuntimeException('Identical migration address accepted.');
            }
            if ($endpoint->migrateLocalAddress($id, $candidate)) {
                $stage = 'validating';
                if ($endpoint->migrateLocalAddress($id, $blackhole)) {
                    throw new RuntimeException('Concurrent migration accepted.');
                }
            }
        }
        if ($stage === 'migrated' && $endpoint->writeRequestBody($id, $stream, 'after') === 5) {
            $stage = 'ready-fallback';
        }
        if ($stage === 'ready-fallback' && $endpoint->migrateLocalAddress($id, $blackhole)) {
            $stage = 'failing';
        }
        if ($stage === 'fallback' && $endpoint->writeRequestBody($id, $stream, 'fallback') === 8) {
            $endpoint->finishRequestBody($id, $stream);
            $stage = 'fin';
        }
        foreach ($endpoint->drainOutput() as $packet) {
            $source = $packet['local_address'] ?? '';
            if ($packet['address'] !== $remote || (!isset($sockets[$source]) && !($source === $original && $validated))) {
                throw new RuntimeException('Invalid HTTP/3 output path.');
            }
            if ($source === $original && $validated) {
                continue;
            }
            if ($source === $blackhole) {
                ++$blackholePackets;
                continue;
            }
            if ($source === $candidate) {
                ++$candidatePackets;
            }
            if (fwrite($sockets[$source], $packet['datagram']) !== strlen($packet['datagram'])) {
                throw new RuntimeException('UDP output failed.');
            }
        }
        $read = array_values($sockets);
        $write = $except = [];
        if (stream_select($read, $write, $except, 0, 10000) === false) {
            throw new RuntimeException('UDP select failed.');
        }
        foreach ($read as $socket) {
            $packet = stream_socket_recvfrom($socket, 65535);
            if (is_string($packet) && $packet !== '') {
                $endpoint->receive($packet, $remote, stream_socket_get_name($socket, false));
            }
        }
        if (($timeout = $endpoint->nextTimeout()) !== null && $timeout <= 0.0) {
            $endpoint->handleTimeout();
        }
        foreach ($endpoint->pollEvents() as $event) {
            if ($event['connection_id'] !== $id) {
                throw new RuntimeException('HTTP/3 connection identity changed.');
            }
            switch ($event['type']) {
                case 'connected':
                    if ($stage !== 'handshake'
                        || ($stream = $endpoint->submitRequest(
                            $id,
                            'POST',
                            'localhost',
                            '/migration',
                            ['content-length' => '19'],
                            '',
                            true
                        )) !== 0
                        || $endpoint->writeRequestBody($id, $stream, 'before') !== 6) {
                        throw new RuntimeException('Initial HTTP/3 upload failed.');
                    }
                    $stage = 'await-ack';
                    break;
                case 'request_writable':
                    if ($event['stream_id'] !== $stream) {
                        throw new RuntimeException('HTTP/3 stream identity changed.');
                    }
                    if ($stage === 'await-ack') {
                        $stage = 'ready';
                    }
                    break;
                case 'local_path_validated':
                    if ($stage !== 'validating' || $event['local_address'] !== $candidate || $validated) {
                        throw new RuntimeException('Unexpected HTTP/3 path validation: ' . $stage);
                    }
                    $validated = true;
                    $stage = 'migrated';
                    fclose($sockets[$original]);
                    unset($sockets[$original]);
                    break;
                case 'local_path_failed':
                    if ($stage !== 'failing' || $event['local_address'] !== $blackhole || $failed) {
                        throw new RuntimeException('Unexpected HTTP/3 path failure: ' . $stage);
                    }
                    $failed = true;
                    $stage = 'fallback';
                    break;
                case 'response':
                    if ($stage !== 'fin' || $event['stream_id'] !== $stream || $event['status'] !== 200
                        || $event['body'] !== hash('sha256', 'beforeafterfallback')
                        || ($event['headers']['x-peer-address'] ?? []) !== [$candidate]
                        || ($event['headers']['x-validated-address'] ?? []) !== [$candidate]
                        || !$validated || !$failed || !$candidatePackets || !$blackholePackets) {
                        throw new RuntimeException('HTTP/3 migration response mismatch: ' . json_encode($event));
                    }
                    $endpoint->closeConnection($id);
                    foreach ($endpoint->drainOutput() as $packet) {
                        if ($packet['local_address'] !== $candidate) {
                            throw new RuntimeException('Close used an invalid local path.');
                        }
                        fwrite($sockets[$candidate], $packet['datagram']);
                    }
                    echo "HTTP3_NATIVE_CLIENT_MIGRATION=ok\n";
                    echo "HTTP3_NATIVE_CLIENT_MIGRATION_FALLBACK=ok\n";
                    exit(0);
                case 'request_failed':
                case 'closed':
                    throw new RuntimeException('HTTP/3 migration interrupted request: ' . json_encode($event));
                default:
                    throw new RuntimeException('Unexpected migration event: ' . $event['type']);
            }
        }
    }
    throw new RuntimeException('HTTP/3 migration test exceeded deadline: ' . $stage);
} finally {
    foreach ($sockets as $socket) {
        fclose($socket);
    }
}
