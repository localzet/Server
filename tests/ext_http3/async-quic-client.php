<?php

declare(strict_types=1);

use localzet\Server\Events\Select;
use localzet\Server\Transport\Quic\QuicClient;
use localzet\Server\Transport\Quic\QuicConnection;
use localzet\Server\Transport\Quic\QuicStream;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[$script, $remote, $certificate, $untrusted] = $argv;

function scenario(string $remote, string $caFile, string $name, bool $success, ?string $expectedReason = null): void
{
    $loop = new Select();
    $client = new QuicClient($remote, $name, [
        'alpn' => 'localzet-native-client/1',
        'ca_file' => $caFile,
        'max_body_bytes' => 4096,
        'max_datagram_frame_size' => 1200,
        'pmtu_socket' => 1,
        'udp_error_queue' => 1,
        'idle_timeout_ms' => 3000,
    ], $loop, 0.75 + ($expectedReason === 'handshake_timeout' ? 0 : 5));
    $connected = 0;
    $closed = 0;
    $completed = 0;
    $reason = null;
    $datagramReceived = false;
    $acknowledged = false;
    $client->onDatagramStatus = static function (QuicConnection $connection, int $id, bool $ack) use ($client, &$acknowledged, &$completed, &$datagramReceived): void {
        if ($id !== 42 || $connection !== $client->getConnection()) {
            throw new RuntimeException('Unexpected asynchronous DATAGRAM status.');
        }
        if ($ack) {
            $acknowledged = true;
            if ($completed === 3 && $datagramReceived) {
                $client->close();
            }
        }
    };
    $client->onDatagram = static function (QuicConnection $connection, string $data) use (&$datagramReceived, &$completed, &$acknowledged, $client): void {
        if ($data !== "async\x00datagram" || $datagramReceived || $connection !== $client->getConnection()) {
            throw new RuntimeException('Unexpected asynchronous DATAGRAM.');
        }
        $datagramReceived = true;
        if ($completed === 3 && $acknowledged) {
            $client->close();
        }
    };
    $client->onError = static function (Throwable $e): void {
        throw $e;
    };
    $client->onConnect = static function (QuicConnection $connection) use ($client, $success, &$connected, &$completed, &$datagramReceived, &$acknowledged): void {
        if (!$success || $connection->isServer() || ++$connected !== 1) {
            throw new RuntimeException('Unexpected asynchronous handshake.');
        }
        if ($connection->getPathMaxUdpPayloadSize() < 1200 || $connection->getPathMaxUdpPayloadSize() > 1452
            || $connection->getMaxDatagramSize() !== 1100 || !$connection->sendTrackedDatagram("async\x00datagram", 42)) {
            throw new RuntimeException('Asynchronous DATAGRAM not accepted.');
        }
        foreach ([str_repeat('a', 8192), str_repeat("b\x00", 4096), ''] as $payload) {
            $stream = $connection->openStream();
            if ($stream === null || !$stream->isLocallyInitiated() || !$stream->isBidirectional()) {
                throw new RuntimeException('Invalid asynchronous client stream.');
            }
            $offset = 0;
            $received = '';
            $stream->onReadable(static function (QuicStream $stream) use ($payload, &$received, &$completed, &$datagramReceived, &$acknowledged, $client): void {
                while (($chunk = $stream->read(1024)) !== '') {
                    if ($chunk === null) {
                        if ($received !== $payload) {
                            throw new RuntimeException('Unexpected asynchronous QUIC echo.');
                        }
                        $stream->onReadable(null);
                        if (++$completed === 3 && $datagramReceived && $acknowledged) {
                            $client->close();
                        }
                        break;
                    }
                    $received .= $chunk;
                }
            });
            $stream->onWritable(static function (QuicStream $stream) use ($payload, &$offset): void {
                $offset += $stream->write(substr($payload, $offset));
                if ($offset === strlen($payload)) {
                    $stream->finish();
                }
            });
            // Отдельное состояние замыканий каждого потока.
            unset($offset, $received);
        }
    };
    $client->onClose = static function (?QuicConnection $connection, string $why) use ($loop, $client, $success, &$closed, &$reason): void {
        if (++$closed !== 1 || !$client->isClosed() || $client->getConnection() !== null
            || ($success && ($connection === null || !$connection->isClosed()))
            || (!$success && $connection !== null)) {
            throw new RuntimeException('Invalid asynchronous QUIC close lifecycle.');
        }
        $reason = $why;
        $loop->stop();
    };
    $guard = $loop->delay(10, static function (): void {
        throw new RuntimeException('Asynchronous QUIC client stalled.');
    });
    try {
        $client->connect();
        if ($client->getConnection() !== null || $client->bytesWritten < 1200) {
            throw new RuntimeException('Connect must queue Initial without waiting for handshake.');
        }
        $loop->run();
    } finally {
        $loop->offDelay($guard);
        $client->close();
    }
    if ($closed !== 1 || $connected !== ($success ? 1 : 0)
        || $datagramReceived !== $success || $acknowledged !== $success
        || $completed !== ($success ? 3 : 0) || $loop->getTimerCount() !== 0
        || ($success && ($client->bytesRead <= 0 || $reason !== 'local_abort'))
        || ($expectedReason !== null && $reason !== $expectedReason)) {
        throw new RuntimeException('Asynchronous QUIC client did not clean up correctly: ' . $reason);
    }
}

scenario($remote, $certificate, 'localhost', true);
echo "ASYNC_QUIC_CLIENT_MULTIPLEX=ok\n";
echo "ASYNC_QUIC_CLIENT_DATAGRAM=ok\n";
echo "ASYNC_QUIC_CLIENT_DATAGRAM_ACK=ok\n";
scenario($remote, $untrusted, 'localhost', false);
echo "ASYNC_QUIC_CLIENT_TLS_REJECTED=ok\n";
$blackhole = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($blackhole)) {
    throw new RuntimeException($error);
}
try {
    scenario(stream_socket_get_name($blackhole, false), $certificate, 'localhost', false, 'handshake_timeout');
} finally {
    fclose($blackhole);
}
echo "ASYNC_QUIC_CLIENT_TIMEOUT_CLEANUP=ok\n";

// Port Unreachable не должен закрыть pending handshake как runtime_error.
$unused = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($unused)) {
    throw new RuntimeException($error);
}
$unusedAddress = stream_socket_get_name($unused, false);
fclose($unused);
$loop = new Select();
$client = new QuicClient($unusedAddress, 'localhost', [
    'alpn' => 'localzet-native-client/1',
    'ca_file' => $certificate,
    'udp_error_queue' => 1,
    'pmtu_socket' => 1,
    'idle_timeout_ms' => 3000,
], $loop, 0.75);
$records = 0;
$reason = null;
$client->onUdpError = static function (array $record) use (&$records, $unusedAddress, $client): void {
    if ($record['address'] !== $unusedAddress || $record['origin'] !== 2
        || $record['type'] !== 3 || $record['code'] !== 3 || $record['packet_too_big']
        || $client->isClosed()) {
        throw new RuntimeException('Unexpected client UDP diagnostic.');
    }
    ++$records;
};
$client->onConnect = static function (): void {
    throw new RuntimeException('Unreachable peer connected.');
};
$client->onError = static function (Throwable $error): void {
    throw $error;
};
$client->onClose = static function (?QuicConnection $connection, string $why) use (&$reason, $loop): void {
    if ($connection !== null) {
        throw new RuntimeException('Unreachable peer established a connection.');
    }
    $reason = $why;
    $loop->stop();
};
$guard = $loop->delay(5, static function (): void {
    throw new RuntimeException('Unreachable client did not time out.');
});
try {
    $client->connect();
    $loop->run();
} finally {
    $loop->offDelay($guard);
    $client->close();
}
if ($reason !== 'handshake_timeout' || $records < 1 || $client->udpErrorCount !== $records
    || $loop->getTimerCount() !== 0 || !$client->isClosed()) {
    throw new RuntimeException('ICMP diagnostic broke QUIC timeout or cleanup.');
}
echo "ASYNC_QUIC_ICMP_NONFATAL=ok\n";
