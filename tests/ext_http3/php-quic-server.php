<?php

declare(strict_types=1);

use localzet\Server\Transport\DatagramSocketIo;
use localzet\Server\Transport\DatagramTransportRuntime;
use localzet\Server\Transport\Quic\QuicConnection;
use localzet\Server\Transport\Quic\QuicServerEngine;
use localzet\Server\Transport\Quic\QuicStream;
use localzet\Server\Events\Select;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[$script, $certificate, $key, $ready, $trace] = $argv;
$engine = new QuicServerEngine([
    'certificate' => $certificate,
    'private_key' => $key,
    'alpn' => 'localzet-php-test/1',
    'max_body_bytes' => 4096,
    'max_streams' => 32,
]);
$socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($socket)) {
    throw new RuntimeException($error);
}
stream_set_blocking($socket, false);
$local = stream_socket_get_name($socket, false);
$loop = new Select();
$engine->onConnection = static function (QuicConnection $connection) use ($trace): void {
    if (!$connection->isIpV4() || $connection->getRemotePort() <= 0 || $connection->getLocalPort() <= 0) {
        throw new RuntimeException('Invalid QUIC connection address.');
    }
    $connection->onStream = static function (QuicStream $stream) use ($trace): void {
        if (!$stream->isBidirectional() || $stream->isLocallyInitiated() || $stream->read(1) !== '') {
            throw new RuntimeException('Unexpected incoming stream state.');
        }
        $pending = '';
        $eof = false;
        $pump = static function (QuicStream $stream) use (&$pending, &$eof): void {
            if ($pending !== '') {
                $written = $stream->write($pending);
                $pending = substr($pending, $written);
                if ($written > 4096 || ($written > 0 && $stream->getWritableBytes() !== 0)) {
                    throw new RuntimeException('Invalid writable capacity.');
                }
            }
            if ($pending === '' && $eof && $stream->canSend()) {
                $stream->finish();
            }
        };
        $stream->onWritable($pump);
        $stream->onReadable(static function (QuicStream $stream) use (&$pending, &$eof, $pump, $trace): void {
            // Не накапливаем данные всего сообщения: читаем только свободное место
            // в одном локальном блоке и возвращаем кредит после read().
            if ($pending === '' && $stream->getWritableBytes() > 0) {
                $data = $stream->read(4096);
                if ($data === null) {
                    $eof = true;
                } elseif ($data !== '') {
                    $pending = $data;
                    file_put_contents($trace, (string)strlen($data) . "\n", FILE_APPEND);
                }
                $pump($stream);
            }
        });
        // ACK может освободить место при уже ожидающем входном буфере.
        $stream->onWritable(static function (QuicStream $stream) use (&$pending, &$eof, $pump, $trace): void {
            if ($pending === '') {
                $data = $stream->read(4096);
                if ($data === null) {
                    $eof = true;
                } elseif ($data !== '') {
                    $pending = $data;
                    file_put_contents($trace, (string)strlen($data) . "\n", FILE_APPEND);
                }
            }
            $pump($stream);
        });
    };
};
$runtime = new DatagramTransportRuntime(
    $engine,
    $loop,
    $socket,
    $local,
    static fn () => $engine->dispatchEvents(),
    static function (int $bytes): void {
    },
    static function (int $bytes): void {
    },
    static function (Throwable $e): void {
        throw $e;
    },
);
$engine->onProgress = static function () use ($runtime): void {
    $runtime->flushOutput();
    $runtime->refreshTimeout();
};
$loop->onReadable($socket, static function () use ($socket, $runtime): void {
    $packet = DatagramSocketIo::receive($socket);
    if ($packet !== null && $packet['datagram'] !== '') {
        $runtime->receive($packet['datagram'], $packet['address']);
    }
});
$loop->delay(50, static function (): void {
    throw new RuntimeException('QUIC PHP fixture deadline expired.');
});
file_put_contents($ready, $local);
$loop->run();
