<?php

declare(strict_types=1);

use Localzet\Server\Native\QuicEndpoint;

[$script, $remote, $certificate] = $argv;
$endpoint = new QuicEndpoint([
    'client' => 1,
    'client_migration' => 1,
    'ca_file' => $certificate,
    'alpn' => 'localzet-native-client/1',
    'streaming_receive' => 1,
    'max_body_bytes' => 65536,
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
        throw new RuntimeException('Migration started before handshake.');
    }
    $stream = null;
    $stage = 'handshake';
    $received = '';
    $probePackets = 0;
    $failedPackets = 0;
    $validated = false;
    $failed = false;
    $originalRetired = false;
    $deadline = hrtime(true) + 12_000_000_000;
    while (hrtime(true) < $deadline) {
        if ($stage === 'ready' && $received === 'before') {
            if ($endpoint->migrateLocalAddress($id, $original)) {
                throw new RuntimeException('Migration to identical address accepted.');
            }
            if ($endpoint->migrateLocalAddress($id, $candidate)) {
                $stage = 'validating';
                if ($endpoint->migrateLocalAddress($id, $blackhole)) {
                    throw new RuntimeException('Concurrent migration accepted.');
                }
            }
        }
        if ($stage === 'migrated' && $endpoint->writeStream($id, $stream, 'after') === 5) {
            $stage = 'echo-after';
        }
        if ($stage === 'echo-after' && $received === 'beforeafter') {
            if ($endpoint->migrateLocalAddress($id, $blackhole)) {
                $stage = 'failing';
            }
        }
        if ($stage === 'fallback' && $endpoint->writeStream($id, $stream, 'fallback') === 8) {
            $stage = 'fin';
            $endpoint->finishStream($id, $stream);
        }
        foreach ($endpoint->drainOutput() as $packet) {
            $source = $packet['local_address'] ?? '';
            if ($packet['address'] !== $remote || (!isset($sockets[$source]) && !($source === $original && $originalRetired))) {
                throw new RuntimeException('Missing or unknown UDP output path.');
            }
            if ($source === $original && $originalRetired) {
                // Уже закодированные пакеты старого пути после переключения не пересылаем.
                continue;
            }
            if ($source === $blackhole) {
                // Проверяем failure без поддельного PATH_RESPONSE.
                ++$failedPackets;
                continue;
            }
            if ($source === $candidate) {
                ++$probePackets;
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
                throw new RuntimeException('Connection identity changed.');
            }
            switch ($event['type']) {
                case 'connected':
                    if ($stage !== 'handshake' || ($stream = $endpoint->openStream($id)) !== 0
                        || $endpoint->writeStream($id, $stream, 'before') !== 6) {
                        throw new RuntimeException('Initial stream failed.');
                    }
                    $stage = 'ready';
                    break;
                case 'local_path_validated':
                    if ($stage !== 'validating' || $event['local_address'] !== $candidate || $validated) {
                        throw new RuntimeException('Unexpected local path validation at ' . $stage . ': ' . json_encode($event));
                    }
                    $validated = true;
                    $stage = 'migrated';
                    // После успешного события старый socket больше не нужен.
                    fclose($sockets[$original]);
                    unset($sockets[$original]);
                    $originalRetired = true;
                    break;
                case 'local_path_failed':
                    if ($stage !== 'failing' || $event['local_address'] !== $blackhole || $failed) {
                        throw new RuntimeException('Unexpected local path failure at ' . $stage . ': ' . json_encode($event));
                    }
                    $failed = true;
                    $stage = 'fallback';
                    break;
                case 'stream_data':
                    if ($event['stream_id'] !== $stream || $event['offset'] !== strlen($received)) {
                        throw new RuntimeException('Stream identity or offset changed.');
                    }
                    $received .= $event['data'];
                    if ($event['fin']) {
                        if ($stage !== 'fin' || $received !== 'beforeafterfallback'
                            || !$validated || !$failed || !$probePackets || !$failedPackets) {
                            throw new RuntimeException('Migration did not preserve the active stream.');
                        }
                        $endpoint->abortConnection($id);
                        foreach ($endpoint->drainOutput() as $output) {
                            if ($output['local_address'] !== $candidate) {
                                throw new RuntimeException('Close used an invalid local path.');
                            }
                            fwrite($sockets[$candidate], $output['datagram']);
                        }
                        echo "QUIC_NATIVE_CLIENT_MIGRATION=ok\n";
                        echo "QUIC_NATIVE_CLIENT_MIGRATION_FALLBACK=ok\n";
                        exit(0);
                    }
                    break;
                case 'closed':
                    throw new RuntimeException('Migration closed the connection: ' . json_encode($event));
            }
        }
    }
    throw new RuntimeException('Migration test exceeded deadline: ' . $stage);
} finally {
    foreach ($sockets as $socket) {
        fclose($socket);
    }
}
