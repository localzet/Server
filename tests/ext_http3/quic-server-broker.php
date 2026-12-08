<?php

declare(strict_types=1);

use localzet\Server;
use localzet\Server\Transport\Quic\QuicConnection;
use localzet\Server\Transport\Quic\QuicStream;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$script = $argv[0];
$certificate = getenv('LOCALZET_QUIC_TEST_CERT') ?: $argv[1];
$key = getenv('LOCALZET_QUIC_TEST_KEY') ?: $argv[2];
$ready = getenv('LOCALZET_QUIC_TEST_READY') ?: $argv[3];
$trace = getenv('LOCALZET_QUIC_TEST_TRACE') ?: $argv[4];
$wildcard = getenv('LOCALZET_QUIC_BROKER_WILDCARD') ?: '0';
$host = in_array($wildcard, ['6', 'dual', 'scope'], true) ? '[::]' : ($wildcard === '1' ? '0.0.0.0' : '127.0.0.1');
$server = new Server("quic://{$host}:0", [
    'ssl' => ['local_cert' => $certificate, 'local_pk' => $key],
    'quic' => [
        'alpn' => 'localzet-php-test/1',
        'worker_broker' => getenv('LOCALZET_QUIC_SCOPED_WORKERS') === '1' ? 0 : 1,
        'udp_pktinfo' => $wildcard === '0' ? 0 : 1,
        'udp_dual_stack' => $wildcard === 'dual' ? 1 : 0,
        'udp_ipv6_scope' => $wildcard === 'scope' ? 1 : 0,
        'pmtu_socket' => 1,
        'udp_error_queue' => 1,
        'allow_rebinding' => 1,
        'allow_ip_migration' => 1,
        'max_body_bytes' => 65536,
    ],
]);
$server->name = 'integration-quic-broker';
$server->count = getenv('LOCALZET_QUIC_SCOPED_WORKERS') === '1' ? 1 : 2;
$server->onServerStart = static function (Server $server) use ($ready): void {
    $address = $server->getQuicBoundAddress();
    if ($address === null || ($server->count > 1) === is_resource($server->getMainSocket())) {
        throw new RuntimeException('QUIC broker worker must not own a UDP descriptor.');
    }
    $file = $ready . '.' . $server->id;
    file_put_contents($file . '.tmp', getmypid() . ' ' . $address);
    rename($file . '.tmp', $file);
};
$server->onQuicConnection = static function (QuicConnection $connection) use ($server, $trace): void {
    file_put_contents($trace, "connect {$server->id} " . getmypid() . ' ' . $connection->getRemoteAddress() . ' ' . $connection->getLocalAddress() . "\n", FILE_APPEND | LOCK_EX);
    file_put_contents($trace . '.local', $connection->getLocalAddress() . "\n", FILE_APPEND | LOCK_EX);
    if (str_contains($connection->getLocalAddress(), '%')) {
        if (!$connection->isIpV6() || $connection->isIpV4() || $connection->getLocalScopeId() <= 0
            || $connection->getRemoteScopeId() !== $connection->getLocalScopeId()
            || str_contains($connection->getLocalIp(), '%') || str_contains($connection->getRemoteIp(), '%')) {
            throw new RuntimeException('Invalid scoped connection getters.');
        }
        file_put_contents($trace . '.scope', $connection->getLocalScopeId() . "\n", FILE_APPEND | LOCK_EX);
    }
    $connection->onStream = static function (QuicStream $stream): void {
        $pending = '';
        $pump = static function (QuicStream $stream) use (&$pending): void {
            if (!$stream->canSend()) {
                return;
            }
            if ($pending === '' && ($capacity = $stream->getWritableBytes()) > 0) {
                $data = $stream->read($capacity);
                if (is_string($data)) {
                    $pending = $data;
                }
            }
            if ($pending !== '') {
                $pending = substr($pending, $stream->write($pending));
            }
            if ($pending === '' && !$stream->canReceive() && $stream->getReadableBytes() === 0) {
                $stream->finish();
            }
        };
        $stream->onReadable($pump);
        $stream->onWritable($pump);
    };
};
$server->onQuicPathValidated = static function (QuicConnection $connection, string $previous) use ($server, $trace): void {
    file_put_contents($trace . '.path', $previous . ' ' . $connection->getRemoteAddress() . "\n", FILE_APPEND | LOCK_EX);
    file_put_contents($trace, "migrate {$server->id} " . getmypid() . ' ' . $connection->getRemoteAddress() . "\n", FILE_APPEND | LOCK_EX);
};
$server->onQuicBrokerUdpError = static function (array $record) use ($trace): void {
    file_put_contents($trace . '.icmp', getmypid() . ' ' . json_encode($record) . "\n", FILE_APPEND | LOCK_EX);
};
$server->onQuicUdpError = static function () use ($server): void {
    if ($server->count > 1) {
        throw new RuntimeException('UDP error queue must not run inside a broker worker.');
    }
};
$server->onQuicError = static function (Throwable $error): void {
    fwrite(STDERR, (string)$error . "\n");
};
$server->onServerReload = static function (Server $server) use ($trace): void {
    file_put_contents($trace . '.reload', $server->id . ' ' . getmypid() . "\n", FILE_APPEND | LOCK_EX);
};
$server->onServerStop = static function (Server $server) use ($trace): void {
    file_put_contents($trace . '.stop', $server->id . ' ' . getmypid() . "\n", FILE_APPEND | LOCK_EX);
};
Server::$pidFile = $ready . '.pid';
Server::$statusFile = $ready . '.status';
Server::$logFile = $ready . '.log';
Server::$stopTimeout = 8;
$argv = [$script, 'start'];
$_SERVER['argv'] = $argv;
Server::runAll();
