<?php

declare(strict_types=1);

use localzet\Server\Transport\DatagramSocketIo;
use localzet\Server\Transport\DatagramTransportRuntime;
use localzet\Server\Transport\Quic\QuicConnection;
use localzet\Server\Transport\Quic\QuicServerEngine;
use localzet\Server\Transport\Quic\QuicStream;
use localzet\Server\Events\Select;
use localzet\Server;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[$script, $certificate, $key, $ready, $trace] = $argv;

if (($argv[5] ?? '') === '--validate-listener') {
    // Отдельный процесс: не оставляем заведомо неверные listener-ы в supervisor.
    $context = [
        'ssl' => ['local_cert' => $certificate, 'local_pk' => $key],
        'quic' => ['alpn' => 'localzet-php-test/1'],
    ];
    foreach (['0.0.0.0', '[::]', '[0:0:0:0:0:0:0:0]', '[::ffff:0.0.0.0]', 'localhost'] as $host) {
        $invalid = new Server("quic://{$host}:0", $context);
        try {
            $invalid->listen();
            throw new RuntimeException("QUIC accepted unsupported local address {$host}.");
        } catch (InvalidArgumentException $error) {
            if (!str_contains($error->getMessage(), 'concrete numeric local IP address')
                || is_resource($invalid->getMainSocket())) {
                throw new RuntimeException("Unexpected QUIC validation result for {$host}.", 0, $error);
            }
        }
    }
    foreach (['127.0.0.1', '[::1]'] as $host) {
        $valid = new Server("quic://{$host}:0", $context);
        // Проверяем IPv6-конфигурацию независимо от поддержки IPv6 в CI.
        $options = \localzet\Server\Transport\Quic\QuicListener::options($valid, $context['ssl']);
        if ($options['alpn'] !== 'localzet-php-test/1') {
            throw new RuntimeException("Invalid QUIC options for {$host}.");
        }
    }
    // Dual-stack требует явного opt-in на IPv6 wildcard и согласованной socket policy.
    foreach ([
        ['127.0.0.1', ['udp_pktinfo' => 1, 'udp_dual_stack' => 1], []],
        ['[::1]', ['udp_pktinfo' => 1, 'udp_dual_stack' => 1], []],
        ['[::]', ['udp_dual_stack' => 1], []],
        ['[::]', ['udp_pktinfo' => 1, 'udp_dual_stack' => 2], []],
        ['[::]', ['udp_pktinfo' => 1, 'udp_dual_stack' => 1], ['ipv6_v6only' => true]],
        ['[::]', ['udp_pktinfo' => 1], ['ipv6_v6only' => false]],
    ] as [$host, $options, $socketOptions]) {
        $invalid = new Server("quic://{$host}:0", [
            'ssl' => $context['ssl'],
            'quic' => $options + $context['quic'],
            'socket' => $socketOptions,
        ]);
        try {
            $invalid->listen();
            throw new LogicException('Invalid dual-stack listener accepted.');
        } catch (InvalidArgumentException|RuntimeException) {
            if (is_resource($invalid->getMainSocket())) {
                throw new LogicException('Invalid dual-stack listener acquired a descriptor.');
            }
        }
    }
    echo "QUIC_DUAL_STACK_LISTENER_VALIDATION=ok\n";
    echo "QUIC_LISTENER_ADDRESS_VALIDATION=ok\n";
    exit(0);
}
$onDatagramStatus = static function (QuicConnection $connection, int $id, bool $ack) use ($trace): void {
    if ($ack) {
        file_put_contents($trace . '.datagram-ack', $id . "\n", FILE_APPEND);
    }
};
$nextDatagramId = 0;
$onDatagram = static function (QuicConnection $connection, string $data) use (&$nextDatagramId): void {
    if ($connection->getMaxDatagramSize() !== 1100 || !$connection->sendTrackedDatagram($data, ++$nextDatagramId)) {
        throw new RuntimeException('PHP DATAGRAM echo failed.');
    }
};
$onConnection = static function (QuicConnection $connection) use ($trace): void {
    if ((!$connection->isIpV4() && !in_array(getenv('LOCALZET_QUIC_WILDCARD'), ['6', 'dual'], true)) || $connection->getRemotePort() <= 0 || $connection->getLocalPort() <= 0) {
        throw new RuntimeException('Invalid QUIC connection address.');
    }
    $connection->onStream = static function (QuicStream $stream) use ($trace): void {
        if (!$stream->isBidirectional() || $stream->isLocallyInitiated() || $stream->read(1) !== '') {
            throw new RuntimeException('Unexpected incoming stream state.');
        }
        file_put_contents($trace, "open {$stream->getId()}\n", FILE_APPEND);
        $pending = '';
        $pump = static function (QuicStream $stream) use (&$pending, $trace): void {
            if (!$stream->canSend()) {
                return;
            }
            $capacity = $stream->getWritableBytes();
            if ($pending === '' && $capacity > 0) {
                // Возвращаем кредит только за данные, которые помещаются
                // в очередной локальный блок отправки.
                $data = $stream->read($capacity);
                if ($data !== null && $data !== '') {
                    $pending = $data;
                    file_put_contents($trace, "read {$stream->getId()} " . strlen($data) . "\n", FILE_APPEND);
                }
            }
            if ($pending !== '' && $capacity > 0) {
                $written = $stream->write($pending);
                $pending = substr($pending, $written);
                file_put_contents($trace, "write {$stream->getId()} $written\n", FILE_APPEND);
                if ($written > 4096 || ($written > 0 && $stream->getWritableBytes() !== 0)) {
                    throw new RuntimeException('Invalid writable capacity.');
                }
            }
            // FIN не требует свободной очереди записи: ставим его после
            // принятия последнего байта, не ожидая ACK последнего блока.
            if ($pending === '' && !$stream->canReceive() && $stream->getReadableBytes() === 0) {
                if ($stream->read(1) !== null) {
                    throw new RuntimeException('Expected stream EOF.');
                }
                $stream->finish();
                file_put_contents($trace, "finish {$stream->getId()}\n", FILE_APPEND);
            }
        };
        $stream->onReadable($pump);
        $stream->onWritable($pump);
    };
};
if (getenv('LOCALZET_QUIC_SERVER_LISTENER')) {
    $wildcard = in_array(getenv('LOCALZET_QUIC_WILDCARD'), ['1', '6', 'dual'], true);
    $host = in_array(getenv('LOCALZET_QUIC_WILDCARD'), ['6', 'dual'], true) ? '[::]' : ($wildcard ? '0.0.0.0' : '127.0.0.1');
    $server = new Server("quic://{$host}:0", [
        'ssl' => ['local_cert' => $certificate, 'local_pk' => $key],
        'quic' => ['alpn' => 'localzet-php-test/1', 'max_body_bytes' => 4096, 'max_streams' => 32, 'max_datagram_frame_size' => 1200, 'pmtu_socket' => 1, 'udp_error_queue' => 1, 'allow_rebinding' => 1, 'allow_ip_migration' => 1],
    ]);
    if ($wildcard) {
        $server->quicOptions['udp_pktinfo'] = 1;
        $server->quicOptions['udp_dual_stack'] = getenv('LOCALZET_QUIC_WILDCARD') === 'dual' ? 1 : 0;
    }
    $server->name = 'integration-raw-quic';
    $server->count = 2;
    try {
        $server->listen();
        throw new RuntimeException('QUIC accepted multiple workers.');
    } catch (InvalidArgumentException) {
        if (is_resource($server->getMainSocket())) {
            throw new RuntimeException('Invalid QUIC listener acquired a socket.');
        }
    }
    $server->count = 1;
    $server->onQuicConnection = static function (QuicConnection $connection) use ($onConnection, $trace, $wildcard): void {
        if ($wildcard) {
            file_put_contents($trace . '.local', $connection->getLocalAddress() . "\n", FILE_APPEND);
        }
        $onConnection($connection);
    };
    $server->onQuicPathValidated = static function (QuicConnection $connection, string $previous) use ($trace): void {
        file_put_contents($trace . '.path', $previous . ' ' . $connection->getRemoteAddress() . "\n", FILE_APPEND);
    };
    $server->onQuicDatagram = $onDatagram;
    $server->onQuicDatagramStatus = $onDatagramStatus;
    $server->onQuicError = static function (Throwable $error): void {
        fwrite(STDERR, (string)$error . "\n");
    };
    $server->onServerStart = static function (Server $server) use ($ready): void {
        file_put_contents($ready, stream_socket_get_name($server->getMainSocket(), false));
    };
    $server->onServerStop = static function (Server $server) use ($trace): void {
        file_put_contents($trace . '.stop', "clean\n");
    };
    Server::$pidFile = $ready . '.pid';
    Server::$statusFile = $ready . '.status';
    Server::$logFile = $ready . '.log';
    Server::$stopTimeout = 3;
    $argv = [$script, 'start'];
    $_SERVER['argv'] = $argv;
    Server::runAll();
    return;
}

$engine = new QuicServerEngine([
    'certificate' => $certificate,
    'private_key' => $key,
    'alpn' => 'localzet-php-test/1',
    'max_body_bytes' => 4096,
    'max_streams' => 32,
    'max_datagram_frame_size' => 1200,
]);
$socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($socket)) {
    throw new RuntimeException($error);
}
stream_set_blocking($socket, false);
$local = stream_socket_get_name($socket, false);
$loop = new Select();
$engine->onConnection = static function (QuicConnection $connection) use ($onConnection, $onDatagram, $onDatagramStatus): void {
    $connection->onDatagram = $onDatagram;
    $connection->onDatagramStatus = $onDatagramStatus;
    $onConnection($connection);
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
