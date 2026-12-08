<?php

declare(strict_types=1);

use localzet\Server\Events\Select;
use localzet\Server\Transport\Quic\QuicClient;
use localzet\Server\Transport\Quic\QuicConnection;
use localzet\Server\Transport\Quic\QuicStream;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[$script, $remote, $certificate] = $argv;
$loop = new Select();
$client = new QuicClient($remote, 'localhost', [
    'alpn' => 'localzet-native-client/1',
    'ca_file' => $certificate,
    'client_migration' => 1,
    'pmtu_socket' => 1,
    'udp_error_queue' => 1,
    'max_body_bytes' => 65536,
], $loop);
$connection = null;
$stream = null;
$original = '';
$received = '';
$migrated = false;
$closed = false;
$retry = null;
$client->onError = static function (Throwable $error): void {
    throw $error;
};
$client->onConnect = static function (QuicConnection $conn) use ($client, $loop, &$connection, &$stream, &$original, &$received, &$migrated, &$retry): void {
    $connection = $conn;
    $original = $conn->getLocalAddress();
    $stream = $conn->openStream();
    if ($stream === null || $stream->getId() !== 0 || $stream->write('before') !== 6) {
        throw new RuntimeException('Unable to open migration stream.');
    }
    $stream->onReadable(static function (QuicStream $stream) use ($client, $loop, &$received, &$retry, &$migrated): void {
        while (($data = $stream->read(1024)) !== '') {
            if ($data === null) {
                if (!$migrated || $received !== 'beforeafter') {
                    throw new RuntimeException('Migration stream failed.');
                }
                $client->close();
                return;
            }
            $received .= $data;
        }
        if ($received === 'before' && $retry === null && !$migrated) {
            // До HANDSHAKE_DONE native может вернуть false; не блокируем loop.
            $retry = $loop->repeat(0.02, static function () use ($client, $loop, &$retry): void {
                if ($client->migrate('127.0.0.2')) {
                    $loop->offRepeat($retry);
                    $retry = null;
                    if ($client->migrate('127.0.0.3')) {
                        throw new RuntimeException('Concurrent migration accepted.');
                    }
                }
            });
        }
    });
};
$client->onMigration = static function (QuicConnection $conn, string $address, bool $success) use (&$connection, &$stream, &$original, &$migrated): void {
    if (!$success || $migrated || $conn !== $connection || $address === $original
        || !str_starts_with($address, '127.0.0.2:') || $conn->getLocalAddress() !== $address
        || $stream === null || $stream->getId() !== 0) {
        throw new RuntimeException('Unexpected asynchronous migration result.');
    }
    $migrated = true;
    if ($stream->write('after') !== 5) {
        throw new RuntimeException('Migration stream write failed.');
    }
    $stream->finish();
};
$client->onClose = static function (?QuicConnection $conn, string $reason) use ($loop, &$connection, &$closed): void {
    if ($closed || $conn !== $connection || $reason !== 'local_abort') {
        throw new RuntimeException('Unexpected migration close.');
    }
    $closed = true;
    $loop->stop();
};
$guard = $loop->delay(10, static function (): void {
    throw new RuntimeException('Async migration stalled.');
});
try {
    if ($client->migrate('127.0.0.2')) {
        throw new RuntimeException('Migration before connection accepted.');
    }
    $client->connect();
    $loop->run();
} finally {
    $loop->offDelay($guard);
    if ($retry !== null) {
        $loop->offRepeat($retry);
    }
    $client->close();
}
if (!$closed || !$migrated || !$client->isClosed() || $loop->getTimerCount() !== 0
    || $client->getConnection() !== null || $received !== 'beforeafter') {
    throw new RuntimeException('Migration failed to release runtime resources.');
}
echo "QUIC_ASYNC_CLIENT_MIGRATION=ok\n";
