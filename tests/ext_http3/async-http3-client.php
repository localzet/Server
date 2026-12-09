<?php

declare(strict_types=1);

use localzet\Server\Events\Select;
use localzet\Server\Protocols\Http3Client;
use localzet\Server\Protocols\Http3ClientResponse;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[$script, $remote, $certificate, $untrusted] = $argv;

function scenario(string $remote, string $caFile, string $mode): void
{
    $loop = new Select();
    $client = new Http3Client($remote, 'localhost', [
        'ca_file' => $caFile,
        'idle_timeout_ms' => 3000,
        'max_streams' => 8,
    ], $loop, $mode === 'handshake_timeout' ? 0.2 : 5.0);
    $connected = 0;
    $closed = 0;
    $completed = 0;
    $reason = null;
    $client->onError = static function (Throwable $error): void {
        throw $error;
    };
    $client->onConnect = static function (Http3Client $client) use ($mode, &$connected, &$completed): void {
        if (!in_array($mode, ['success', 'request_timeout', 'request_cancelled', 'local_close'], true)
            || !$client->isConnected() || ++$connected !== 1) {
            throw new RuntimeException('Unexpected asynchronous HTTP/3 handshake.');
        }
        if ($mode === 'success') {
            $payload = str_repeat("async\x00h3", 1024);
            foreach ([['POST', '/echo', $payload, $payload], ['GET', '/get', '', 'ok']] as [$method, $path, $body, $expected]) {
                $id = $client->request(
                    $method,
                    'localhost',
                    $path,
                    [],
                    $body,
                    static function (?Http3ClientResponse $response, ?Throwable $error) use ($client, $expected, $path, &$completed): void {
                        if ($error !== null || $response === null || $response->status !== 200 || $response->body !== $expected) {
                            throw new RuntimeException('Asynchronous HTTP/3 response mismatch.');
                        }
                        if ($path === '/echo' && ($response->trailers['x-trailer'] ?? []) !== ['done']) {
                            throw new RuntimeException('Asynchronous HTTP/3 trailers mismatch.');
                        }
                        if (++$completed === 2) {
                            $client->close();
                        }
                    },
                    2.0
                );
                if ($id === null) {
                    throw new RuntimeException('Unexpected HTTP/3 stream credit exhaustion.');
                }
            }
        } elseif ($mode === 'request_timeout' || $mode === 'request_cancelled') {
            $cancelId = $client->request(
                'GET',
                'localhost',
                '/stall',
                [],
                '',
                static function (?Http3ClientResponse $response, ?Throwable $error) use ($client, $mode, &$completed): void {
                    if ($response !== null || $error === null || !$client->isConnected()
                        || !str_contains($error->getMessage(), $mode)) {
                        throw new RuntimeException('Cancellation affected the whole HTTP/3 connection.');
                    }
                    ++$completed;
                },
                $mode === 'request_timeout' ? 0.2 : 3.0
            );
            $survivorId = $client->request(
                'GET',
                'localhost',
                '/after-cancel',
                [],
                '',
                static function (?Http3ClientResponse $response, ?Throwable $error) use ($client, &$completed): void {
                    if ($error !== null || $response === null || $response->body !== 'ok'
                        || $completed !== 1 || $client->cancelRequest($response->streamId)) {
                        throw new RuntimeException('Concurrent request failed after cancellation.');
                    }
                    ++$completed;
                    // После отмены соединение должно принимать новые запросы.
                    $next = $client->request(
                        'GET',
                        'localhost',
                        '/get',
                        [],
                        '',
                        static function (?Http3ClientResponse $response, ?Throwable $error) use ($client, &$completed): void {
                            if ($error !== null || $response === null || $response->body !== 'ok') {
                                throw new RuntimeException('Unable to reuse HTTP/3 connection after cancellation.');
                            }
                            ++$completed;
                            $client->close();
                        },
                        2.0
                    );
                    if ($next === null) {
                        throw new RuntimeException('No credit for subsequent HTTP/3 request.');
                    }
                },
                2.0
            );
            if ($cancelId === null || $survivorId === null || $cancelId === $survivorId) {
                throw new RuntimeException('Unable to submit cancellation test requests.');
            }
            if ($mode === 'request_cancelled'
                && (!$client->cancelRequest($cancelId) || $client->cancelRequest($cancelId))) {
                throw new RuntimeException('HTTP/3 cancellation is not idempotent.');
            }
        } else {
            for ($i = 0; $i < 2; ++$i) {
                $id = $client->request(
                    'GET',
                    'localhost',
                    '/stall',
                    [],
                    '',
                    static function (?Http3ClientResponse $response, ?Throwable $error) use ($client, $mode, &$completed): void {
                        if ($response !== null || $error === null || !$client->isClosed()
                            || $client->getPendingRequestCount() !== 0
                            || !str_contains($error->getMessage(), $mode)) {
                            throw new RuntimeException('Invalid terminal request notification.');
                        }
                        ++$completed;
                    },
                    $i === 0 ? 0.2 : 2.0
                );
                if ($id === null) {
                    throw new RuntimeException('Unable to submit stalled request.');
                }
            }
            if ($mode === 'local_close') {
                $client->close();
                $client->close(); // Идемпотентность и отсутствие повторных callback.
            }
        }
    };
    $client->onClose = static function (Http3Client $client, string $why) use ($loop, &$closed, &$reason): void {
        if (++$closed !== 1 || !$client->isClosed() || $client->isConnected()
            || $client->getPendingRequestCount() !== 0) {
            throw new RuntimeException('Invalid HTTP/3 close lifecycle.');
        }
        $reason = $why;
        $loop->stop();
    };
    $guard = $loop->delay(8, static function (): void {
        throw new RuntimeException('Asynchronous HTTP/3 client stalled.');
    });
    try {
        $client->connect();
        if ($client->isConnected() || $client->bytesWritten < 1200) {
            throw new RuntimeException('HTTP/3 connect must not wait for handshake.');
        }
        $loop->run();
    } finally {
        $loop->offDelay($guard);
        $client->close();
    }
    $success = in_array($mode, ['success', 'request_timeout', 'request_cancelled', 'local_close'], true);
    $expectedCompleted = in_array($mode, ['request_timeout', 'request_cancelled'], true) ? 3 : ($success ? 2 : 0);
    if ($closed !== 1 || $connected !== ($success ? 1 : 0)
        || $completed !== $expectedCompleted || $loop->getTimerCount() !== 0
        || ($mode !== 'tls_rejected' && $reason !== ($success ? 'local_close' : $mode))
        || ($success && $client->bytesRead <= 0)) {
        throw new RuntimeException('HTTP/3 client did not clean up correctly: ' . json_encode([
            'mode' => $mode, 'closed' => $closed, 'connected' => $connected,
            'completed' => $completed, 'reason' => $reason, 'timers' => $loop->getTimerCount(),
        ]));
    }
}

foreach (['success', 'request_timeout', 'request_cancelled', 'local_close'] as $mode) {
    scenario($remote, $certificate, $mode);
    echo 'ASYNC_HTTP3_CLIENT_' . strtoupper($mode) . "=ok\n";
}
scenario($remote, $untrusted, 'tls_rejected');
echo "ASYNC_HTTP3_CLIENT_TLS_REJECTED=ok\n";
$blackhole = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($blackhole)) {
    throw new RuntimeException($error, $errno);
}
try {
    scenario((string)stream_socket_get_name($blackhole, false), $certificate, 'handshake_timeout');
} finally {
    fclose($blackhole);
}
echo "ASYNC_HTTP3_CLIENT_HANDSHAKE_TIMEOUT=ok\n";
