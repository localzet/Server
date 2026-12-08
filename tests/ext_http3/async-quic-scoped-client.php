<?php

declare(strict_types=1);

use localzet\Server\Events\Select;
use localzet\Server\Transport\Quic\QuicAddress;
use localzet\Server\Transport\Quic\QuicClient;
use localzet\Server\Transport\Quic\QuicConnection;
use localzet\Server\Transport\Quic\QuicStream;
use Localzet\Server\Native\QuicEndpoint;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[$script, $bound, $certificate] = $argv;
$port = (int)substr(strrchr($bound, ':'), 1);
$scope = (int)trim(file_get_contents('/sys/class/net/lo/ifindex'));
$options = [
    'alpn' => 'localzet-php-test/1',
    'ca_file' => $certificate,
    'client_ipv6_scope' => 1,
    'pmtu_socket' => 1,
    'udp_error_queue' => 1,
    'max_body_bytes' => 4096,
    'idle_timeout_ms' => 3000,
];

function scopedClientScenario(string $remote, string $name, array $options, bool $success): void
{
    $loop = new Select();
    $client = new QuicClient($remote, $name, $options, $loop, 3.0);
    $connected = $closed = $completed = 0;
    $reason = null;
    $client->onError = static function (Throwable $error): void {
        throw $error;
    };
    $client->onConnect = static function (QuicConnection $connection) use ($client, $remote, $success, &$connected, &$completed): void {
        $peer = QuicAddress::parse($remote);
        $local = QuicAddress::parse($connection->getLocalAddress());
        if (!$success || ++$connected !== 1 || $connection->isServer()
            || !$connection->isIpV6() || $connection->isIpV4()
            || $connection->getRemoteAddress() !== $remote
            || $connection->getRemoteIp() !== $peer->ip
            || $connection->getLocalIp() !== $local->ip
            || $connection->getRemoteScopeId() !== $peer->scopeId
            || $connection->getLocalScopeId() !== $peer->scopeId
            || $local->scopeId !== $peer->scopeId) {
            throw new RuntimeException('Invalid scoped QUIC client path.');
        }
        foreach ([str_repeat("scoped\0", 1200), ''] as $payload) {
            $stream = $connection->openStream();
            if ($stream === null) {
                throw new RuntimeException('Unable to open scoped stream.');
            }
            $offset = 0;
            $received = '';
            $stream->onReadable(static function (QuicStream $stream) use ($payload, $client, &$received, &$completed): void {
                while (($chunk = $stream->read(1024)) !== '') {
                    if ($chunk === null) {
                        if ($received !== $payload) {
                            throw new RuntimeException('Scoped echo mismatch.');
                        }
                        $stream->onReadable(null);
                        if (++$completed === 2) {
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
            unset($offset, $received);
        }
    };
    $client->onClose = static function (?QuicConnection $connection, string $why) use ($client, $loop, $success, &$closed, &$reason): void {
        if (++$closed !== 1 || !$client->isClosed() || $client->getConnection() !== null
            || ($success && ($connection === null || !$connection->isClosed()))
            || (!$success && $connection !== null)) {
            throw new RuntimeException('Invalid scoped client close lifecycle.');
        }
        $reason = $why;
        $loop->stop();
    };
    $guard = $loop->delay(8, static function (): void {
        throw new RuntimeException('Scoped QUIC client stalled.');
    });
    try {
        $client->connect();
        if ($client->getConnection() !== null || $client->bytesWritten < 1200) {
            throw new RuntimeException('Scoped connect did not emit Initial asynchronously.');
        }
        $loop->run();
    } finally {
        $loop->offDelay($guard);
        $client->close();
    }
    if ($closed !== 1 || $connected !== ($success ? 1 : 0) || $completed !== ($success ? 2 : 0)
        || $loop->getTimerCount() !== 0 || ($success && ($reason !== 'local_abort' || $client->bytesRead <= 0))
        || (!$success && $reason === 'local_abort')) {
        throw new RuntimeException('Scoped client lifecycle mismatch: ' . $reason);
    }
}

foreach (['fe80::a1', 'fe80::a2'] as $host) {
    scopedClientScenario("[{$host}%{$scope}]:{$port}", 'localhost', $options, true);
}
echo "ASYNC_QUIC_SCOPED_ECHO=ok\n";
scopedClientScenario("[fe80::a1%{$scope}]:{$port}", 'wrong.example', $options, false);
echo "ASYNC_QUIC_SCOPED_TLS_REJECTED=ok\n";

// Ошибочные конфигурации отклоняются до создания UDP descriptor.
$remote = "[fe80::a1%{$scope}]:{$port}";
foreach ([
    [$remote, array_replace($options, ['client_ipv6_scope' => 0])],
    [$remote, array_replace($options, ['client_migration' => 1])],
    ["[::1]:{$port}", $options],
    ["[fe80::a1]:{$port}", $options],
] as [$address, $invalid]) {
    try {
        new QuicClient($address, 'localhost', $invalid, new Select());
        throw new RuntimeException('Invalid scoped client accepted.');
    } catch (InvalidArgumentException) {
    }
}
$loop = new Select();
$client = new QuicClient("[fe80::a1%2147483647]:{$port}", 'localhost', $options, $loop);
try {
    $client->connect();
    throw new LogicException('Nonexistent IPv6 interface accepted.');
} catch (RuntimeException) {
    if (!$client->isClosed() || $loop->getTimerCount() !== 0) {
        throw new RuntimeException('Failed scoped UDP connect leaked state.');
    }
}
// Нативный API не принимает другой тип сокета или unscoped destination.
$udp = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($udp)) {
    throw new RuntimeException($error);
}
try {
    try {
        QuicEndpoint::connectScopedUdpSocket($udp, $remote);
        throw new RuntimeException('IPv4 socket accepted by scoped IPv6 API.');
    } catch (LogicException) {
    }
    if (!is_resource($udp)) {
        throw new RuntimeException('Borrowed descriptor closed.');
    }
} finally {
    fclose($udp);
}
echo "ASYNC_QUIC_SCOPED_VALIDATION_CLEANUP=ok\n";
