<?php

declare(strict_types=1);

use localzet\Server\Events\Select;
use localzet\Server\Transport\Quic\QuicConnection;
use localzet\Server\Transport\Quic\QuicIpcChannel;
use localzet\Server\Transport\Quic\QuicServerEngine;
use localzet\Server\Transport\Quic\QuicSocketBroker;
use localzet\Server\Transport\Quic\QuicStream;
use localzet\Server\Transport\Quic\QuicWorkerRuntime;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[$script, $certificate, $key, $ready, $trace] = $argv;
$socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($socket)) {
    throw new RuntimeException($error);
}
$local = stream_socket_get_name($socket, false);
$routingKey = random_bytes(32);
$pairs = [QuicIpcChannel::pair(), QuicIpcChannel::pair()];
$pids = [];
$channels = [];
$onError = static function (Throwable $error): void {
    throw $error;
};
try {
    foreach (array_keys($pairs) as $worker) {
        $pid = pcntl_fork();
        if ($pid < 0) {
            throw new RuntimeException('Unable to fork QUIC worker.');
        }
        if ($pid === 0) {
            // Не выполняем parent cleanup при исключении в дочернем процессе.
            try {
                // Ребёнок оставляет только собственный IPC endpoint.
                fclose($socket);
                foreach ($pairs as $index => [$brokerEnd, $workerEnd]) {
                    fclose($brokerEnd);
                    if ($index !== $worker) {
                        fclose($workerEnd);
                    }
                }
                $channel = new QuicIpcChannel($pairs[$worker][1]);
                $loop = new Select();
                $engine = new QuicServerEngine([
                    'certificate' => $certificate,
                    'private_key' => $key,
                    'alpn' => 'localzet-php-test/1',
                    'worker_id' => $worker,
                    'worker_route_key' => $routingKey,
                    'allow_rebinding' => 1,
                    'allow_ip_migration' => 1,
                    'max_body_bytes' => 65536,
                ]);
                $engine->onConnection = static function (QuicConnection $connection) use ($trace, $worker): void {
                    file_put_contents($trace, "connect {$worker} " . getmypid() . ' ' . $connection->getRemoteAddress() . "\n", FILE_APPEND | LOCK_EX);
                    $connection->onPathValidated = static function (QuicConnection $connection, string $previous) use ($trace, $worker): void {
                        file_put_contents($trace . '.path', $previous . ' ' . $connection->getRemoteAddress() . "\n", FILE_APPEND | LOCK_EX);
                        file_put_contents($trace, "migrate {$worker} " . getmypid() . ' ' . $connection->getRemoteAddress() . "\n", FILE_APPEND | LOCK_EX);
                    };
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
                $runtime = new QuicWorkerRuntime($engine, $channel, $loop, $local, $onError);
                $loop->onSignal(SIGTERM, static fn () => $loop->stop());
                $loop->delay(40, static fn () => $loop->stop());
                file_put_contents($ready . '.' . $worker, (string)getmypid());
                try {
                    $loop->run();
                } finally {
                    $runtime->close();
                    fclose($channel->socket());
                }
            } catch (Throwable $error) {
                fwrite(STDERR, (string)$error . "\n");
                exit(1);
            }
            exit(0);
        }
        $pids[$worker] = $pid;
    }
    foreach ($pairs as [$brokerEnd, $workerEnd]) {
        fclose($workerEnd);
        $channels[] = new QuicIpcChannel($brokerEnd);
    }
    $loop = new Select();
    $broker = new QuicSocketBroker($socket, $loop, $channels, $routingKey, $onError);
    $broker->start();
    $loop->onSignal(SIGTERM, static fn () => $loop->stop());
    $loop->delay(35, static fn () => $loop->stop());
    $deadline = hrtime(true) + 5_000_000_000;
    while ((!is_file($ready . '.0') || !is_file($ready . '.1')) && hrtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($ready . '.0') || !is_file($ready . '.1')) {
        throw new RuntimeException('Workers failed to start.');
    }
    file_put_contents($ready, $local);
    try {
        $loop->run();
    } finally {
        $broker->close();
    }
    if ($broker->forwarded === 0 || $broker->sent === 0) {
        throw new RuntimeException('Broker did not forward traffic in both directions.');
    }
    echo "QUIC_IPC_BROKER_FORWARDING=ok\n";
} finally {
    foreach ($pids as $pid) {
        posix_kill($pid, SIGTERM);
    }
    foreach ($pids as $pid) {
        $status = 0;
        pcntl_waitpid($pid, $status);
        if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
            throw new RuntimeException('Worker exited abnormally.');
        }
    }
    foreach ($pairs as $pair) {
        foreach ($pair as $end) {
            if (is_resource($end)) {
                fclose($end);
            }
        }
    }
    if (is_resource($socket)) {
        fclose($socket);
    }
}
echo "QUIC_IPC_WORKERS_CLEANUP=ok\n";
