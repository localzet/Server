<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 *
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 *
 *              This program is free software: you can redistribute it and/or modify
 *              it under the terms of the GNU Affero General Public License as published
 *              by the Free Software Foundation, either version 3 of the License, or
 *              (at your option) any later version.
 *
 *              This program is distributed in the hope that it will be useful,
 *              but WITHOUT ANY WARRANTY; without even the implied warranty of
 *              MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 *              GNU Affero General Public License for more details.
 *
 *              You should have received a copy of the GNU Affero General Public License
 *              along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 *              For any questions, please contact <creator@localzet.com>
 */

namespace localzet\Server\Transport\Quic;

use Closure;
use InvalidArgumentException;
use localzet\Server\Events\EventInterface;
use localzet\Server\Transport\DatagramSocketIo;
use localzet\Server\Transport\DatagramTransportRuntime;
use Localzet\Server\Native\QuicEndpoint;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Асинхронный исходящий QUIC-клиент, владеющий UDP-сокетом и watchers.
 * Один экземпляр — одна попытка подключения; DNS разрешает вызывающая сторона.
 */
final class QuicClient
{
    private readonly QuicClientEngine $engine;
    private readonly string $remoteAddress;
    private readonly bool $pmtuSocket;
    private readonly bool $udpErrorQueue;
    private readonly bool $migrationEnabled;
    private readonly bool $scoped;
    /** @var array<string,resource> */
    private array $sockets = [];
    /** @var array<string,QuicUdpErrorMonitor> */
    private array $errorMonitors = [];
    private ?string $localAddress = null;
    private ?string $candidateAddress = null;
    private ?DatagramTransportRuntime $runtime = null;
    private ?QuicConnection $connection = null;
    private ?int $handshakeTimer = null;
    private bool $started = false;
    private bool $closed = false;
    private bool $closing = false;
    private bool $errorReported = false;
    public int $bytesRead = 0;
    public int $bytesWritten = 0;
    public int $droppedOutputPackets = 0;
    public int $udpErrorCount = 0;
    /** @var (Closure(array<string,mixed>):void)|null Диагностика сокета, не соединения. */
    public ?Closure $onUdpError = null;
    /** @var (Closure(QuicConnection,string,bool):void)|null Адрес кандидата и результат проверки. */
    public ?Closure $onMigration = null;
    /** @var (Closure(QuicConnection):void)|null */
    public ?Closure $onConnect = null;
    /** @var (Closure(QuicStream):void)|null */
    public ?Closure $onStream = null;
    /** @var (Closure(QuicConnection,string):void)|null */
    public ?Closure $onDatagram = null;
    /** @var (Closure(QuicConnection,int,bool):void)|null */
    public ?Closure $onDatagramStatus = null;
    /** @var (Closure(?QuicConnection,string):void)|null */
    public ?Closure $onClose = null;
    /** @var (Closure(Throwable):void)|null */
    public ?Closure $onError = null;

    /** @param array<string,int|string> $options */
    public function __construct(
        string $remoteAddress,
        private readonly string $serverName,
        array $options,
        private readonly EventInterface $loop,
        private readonly float $handshakeTimeout = 10.0,
    ) {
        // Числовой endpoint: DNS и имена интерфейсов внутри loop не разрешаем.
        $remote = QuicAddress::parse($remoteAddress);
        $scope = $options['client_ipv6_scope'] ?? 0;
        if (!is_int($scope) || ($scope !== 0 && $scope !== 1)
            || ($scope === 1) !== ($remote->scopeId !== 0)) {
            throw new InvalidArgumentException('Scoped QUIC requires client_ipv6_scope=1 and a numeric link-local destination.');
        }
        $this->scoped = $scope === 1;
        if ($remote->packed === str_repeat("\0", strlen($remote->packed))
            || $remote->packed === inet_pton('::ffff:0.0.0.0')
            || !is_finite($handshakeTimeout) || $handshakeTimeout <= 0) {
            throw new InvalidArgumentException('Invalid QUIC client address or handshake timeout.');
        }
        if ($this->scoped && (PHP_OS_FAMILY !== 'Linux'
            || !method_exists(QuicEndpoint::class, 'connectScopedUdpSocket'))) {
            throw new LogicException('Native scoped QUIC client is unavailable.');
        }
        $this->remoteAddress = (string)$remote;
        $allowed = ['alpn', 'ca_file', 'max_streams', 'max_body_bytes', 'max_buffer_bytes', 'idle_timeout_ms', 'max_output_bytes', 'max_datagram_frame_size',
            'max_tx_udp_payload_size', 'max_datagram_payload_size', 'pmtud', 'pmtu_socket', 'udp_error_queue', 'client_migration', 'client_ipv6_scope'];
        foreach (array_keys($options) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new InvalidArgumentException("Unknown QUIC client option {$key}.");
            }
        }
        if (isset($options['max_body_bytes']) && (!is_int($options['max_body_bytes']) || $options['max_body_bytes'] <= 0)) {
            throw new InvalidArgumentException('QUIC client requires a positive stream receive window.');
        }
        $policy = $options['pmtu_socket'] ?? 0;
        if (!is_int($policy) || ($policy !== 0 && $policy !== 1)) {
            throw new InvalidArgumentException('Invalid QUIC pmtu_socket option.');
        }
        $this->pmtuSocket = $policy === 1;
        if ($this->pmtuSocket) {
            QuicUdpSocket::requireSupport();
        }
        $errorQueue = $options['udp_error_queue'] ?? 0;
        if (!is_int($errorQueue) || ($errorQueue !== 0 && $errorQueue !== 1)) {
            throw new InvalidArgumentException('Invalid QUIC udp_error_queue option.');
        }
        $this->udpErrorQueue = $errorQueue === 1;
        if ($this->udpErrorQueue) {
            QuicUdpSocket::requireErrorQueueSupport();
        }
        unset($options['pmtu_socket'], $options['udp_error_queue']);
        $migration = $options['client_migration'] ?? 0;
        if (!is_int($migration) || ($migration !== 0 && $migration !== 1)) {
            throw new InvalidArgumentException('Invalid QUIC client_migration option.');
        }
        $this->migrationEnabled = $migration === 1;
        if ($this->scoped && $this->migrationEnabled) {
            throw new InvalidArgumentException('Scoped QUIC client requires a fixed local path.');
        }
        if ($this->migrationEnabled && !method_exists(QuicEndpoint::class, 'migrateLocalAddress')) {
            throw new LogicException('Native QUIC client migration is unavailable.');
        }
        $this->engine = new QuicClientEngine($options);
    }

    /** Запускает handshake без ожидания ответа от peer-а. */
    public function connect(): void
    {
        if ($this->started || $this->closed) {
            throw new LogicException('QUIC client is single-use.');
        }
        $this->started = true;
        try {
            [$local, $socket] = $this->openPath();
            $this->localAddress = $local;
            $this->runtime = new DatagramTransportRuntime(
                $this->engine,
                $this->loop,
                $socket,
                $local,
                $this->engine->dispatchEvents(...),
                function (int $bytes): void {
                    $this->bytesRead += $bytes;
                },
                function (int $bytes): void {
                    $this->bytesWritten += $bytes;
                },
                $this->fail(...),
                sender: ($this->udpErrorQueue || $this->scoped)
                    ? static fn ($socket, string $address, string $data) => QuicEndpoint::sendUdpPacket($socket, $address, $data, true)
                    : ($this->pmtuSocket ? QuicEndpoint::sendUdpPacket(...) : null),
                onDropped: function (int $bytes): void {
                    ++$this->droppedOutputPackets;
                },
                multiPath: $this->migrationEnabled,
            );
            $this->engine->onProgress = function (): void {
                $this->runtime?->flushOutput();
                $this->runtime?->refreshTimeout();
            };
            $this->engine->onError = fn (Throwable $e) => $this->fail($e);
            $this->engine->onConnection = function (QuicConnection $connection): void {
                $this->cancelHandshakeTimer();
                $this->connection = $connection;
                $connection->onStream = function (QuicStream $stream): void {
                    if ($this->onStream !== null) {
                        ($this->onStream)($stream);
                    }
                };
                $connection->onDatagram = function (QuicConnection $connection, string $data): void {
                    if ($this->onDatagram !== null) {
                        ($this->onDatagram)($connection, $data);
                    }
                };
                $connection->onDatagramStatus = function (QuicConnection $connection, int $id, bool $acknowledged): void {
                    if ($this->onDatagramStatus !== null) {
                        ($this->onDatagramStatus)($connection, $id, $acknowledged);
                    }
                };
                if ($this->onConnect !== null) {
                    ($this->onConnect)($connection);
                }
            };
            $this->engine->onLocalPathResult = function (QuicConnection $connection, string $address, bool $success): void {
                if ($this->candidateAddress !== $address || $this->localAddress === null) {
                    throw new LogicException('Unexpected QUIC migration result.');
                }
                $this->candidateAddress = null;
                if ($success) {
                    $previous = $this->localAddress;
                    $this->localAddress = $address;
                    $this->retirePath($previous);
                } else {
                    $this->retirePath($address);
                }
                if ($this->onMigration !== null) {
                    ($this->onMigration)($connection, $address, $success);
                }
            };
            $this->engine->onAttemptClosed = function (string $reason, ?QuicConnection $connection): void {
                if (!$this->closing) {
                    $this->finish($reason, $connection);
                }
            };
            $this->engine->connect($this->remoteAddress, $local, $this->serverName);
            $this->watchPath($local, $socket);
            $this->handshakeTimer = $this->loop->delay($this->handshakeTimeout, function (): void {
                $this->handshakeTimer = null;
                if (!$this->closed && $this->connection === null) {
                    $this->shutdown('handshake_timeout', 0);
                }
            });
            $this->runtime->flushOutput();
            $this->runtime->refreshTimeout();
        } catch (Throwable $e) {
            // Ошибка запуска синхронна: возвращаем её вызывающей стороне.
            $this->closing = true;
            try {
                $this->engine->cancel();
            } finally {
                $this->release();
            }
            throw $e;
        }
    }

    /** @return array{string,resource} */
    private function openPath(?string $bind = null): array
    {
        if ($this->scoped) {
            // PHP создаёт descriptor, native connect сохраняет scope при getsockname.
            $context = stream_context_create(['socket' => ['ipv6_v6only' => true]]);
            $socket = @stream_socket_server('udp://[::]:0', $errno, $error, STREAM_SERVER_BIND, $context);
        } else {
            $context = stream_context_create($bind === null ? [] : ['socket' => ['bindto' => $bind]]);
            $socket = @stream_socket_client('udp://' . $this->remoteAddress, $errno, $error, 0, STREAM_CLIENT_CONNECT, $context);
        }
        if (!is_resource($socket)) {
            throw new RuntimeException('Unable to open QUIC UDP socket: ' . $error, $errno);
        }
        try {
            stream_set_blocking($socket, false);
            if ($this->pmtuSocket) {
                QuicEndpoint::configurePmtuSocket($socket);
            }
            $local = $this->scoped ? QuicEndpoint::connectScopedUdpSocket($socket, $this->remoteAddress)
                : stream_socket_get_name($socket, false);
            if (!is_string($local) || $local === '' || isset($this->sockets[$local])) {
                throw new RuntimeException('Unable to determine distinct local QUIC address.');
            }
            if ($this->udpErrorQueue) {
                $this->errorMonitors[$local] = new QuicUdpErrorMonitor($socket, $this->loop, function (array $record): void {
                    ++$this->udpErrorCount;
                    if ($this->onUdpError !== null) {
                        ($this->onUdpError)($record);
                    }
                }, $this->fail(...));
            }
            $this->sockets[$local] = $socket;
            return [$local, $socket];
        } catch (Throwable $error) {
            fclose($socket);
            throw $error;
        }
    }

    /** @param resource $socket */
    private function watchPath(string $local, $socket): void
    {
        $this->loop->onReadable($socket, function () use ($local, $socket): void {
            if (($this->sockets[$local] ?? null) === $socket) {
                $this->readDatagrams($local);
            }
        });
    }

    private function retirePath(string $local): void
    {
        $this->runtime?->removePath($local);
        ($this->errorMonitors[$local] ?? null)?->close();
        unset($this->errorMonitors[$local]);
        $socket = $this->sockets[$local] ?? null;
        unset($this->sockets[$local]);
        if (is_resource($socket)) {
            $this->loop->offReadable($socket);
            fclose($socket);
        }
    }

    /** Проверяем новый локальный IP. Порт 0 выбирает ОС; true — только начало проверки. */
    public function migrate(string $localIp, int $port = 0): bool
    {
        if (!$this->migrationEnabled) {
            throw new LogicException('QUIC client migration is disabled.');
        }
        if ($this->closed || $this->closing || $this->connection === null || $this->runtime === null
            || $this->candidateAddress !== null) {
            return false;
        }
        $packed = filter_var($localIp, FILTER_VALIDATE_IP) !== false ? inet_pton($localIp) : false;
        if ($packed === false || $port < 0 || $port > 65535
            || $packed === str_repeat("\0", strlen($packed)) || $packed === inet_pton('::ffff:0.0.0.0')
            || (strlen($packed) === 16) !== str_starts_with($this->remoteAddress, '[')) {
            throw new InvalidArgumentException('Migration requires a concrete same-family local IP and valid port.');
        }
        $ip = inet_ntop($packed);
        if ($ip === false) {
            throw new InvalidArgumentException('Invalid migration IP.');
        }
        [$local, $socket] = $this->openPath((strlen($packed) === 16 ? '[' . $ip . ']' : $ip) . ':' . $port);
        try {
            $actual = strrpos($local, ':');
            if ($actual === false || inet_pton(trim(substr($local, 0, $actual), '[]')) !== $packed
                || ($port !== 0 && (int)substr($local, $actual + 1) !== $port)) {
                throw new RuntimeException('UDP bind did not select the requested migration address.');
            }
            $this->runtime->addPath($local, $socket);
            $this->candidateAddress = $local;
            $this->watchPath($local, $socket);
            if (!$this->engine->migrate($local)) {
                $this->candidateAddress = null;
                $this->retirePath($local);
                return false;
            }
        } catch (Throwable $error) {
            $this->candidateAddress = null;
            $this->retirePath($local);
            // Native ошибка может создать closed; обрабатываем событие до возврата.
            $this->engine->changed();
            throw $error;
        }
        $this->engine->changed();
        return true;
    }

    /** Ограничиваем число датаграмм за tick для каждого активного сокета. */
    private function readDatagrams(string $local): void
    {
        try {
            ($this->errorMonitors[$local] ?? null)?->poll();
            for ($i = 0; $i < 32 && !$this->closed; $i++) {
                $socket = $this->sockets[$local] ?? null;
                if (!is_resource($socket)) {
                    break;
                }
                $packet = ($this->udpErrorQueue || $this->scoped) ? QuicEndpoint::receiveUdpPacket($socket) : DatagramSocketIo::receive($socket);
                if ($packet === null) {
                    break;
                }
                if ($packet['datagram'] !== '') {
                    $this->runtime?->receive($packet['datagram'], $packet['address'], $local);
                }
            }
        } catch (Throwable $error) {
            $this->fail($error);
        }
    }

    public function getConnection(): ?QuicConnection
    {
        return $this->connection;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function close(int $applicationErrorCode = 0): void
    {
        if ($applicationErrorCode < 0 || $applicationErrorCode > StreamId::MAX_ID) {
            throw new InvalidArgumentException('Invalid QUIC application error code.');
        }
        $this->shutdown('local_abort', $applicationErrorCode);
    }

    private function shutdown(string $reason, int $code): void
    {
        if ($this->closed || $this->closing) {
            return;
        }
        $this->closing = true;
        try {
            $this->engine->cancel($code);
        } finally {
            $this->finish($reason, $this->connection);
        }
    }

    private function finish(string $reason, ?QuicConnection $connection): void
    {
        if ($this->closed) {
            return;
        }
        // CONNECTION_CLOSE отправляется best effort, без удержания loop.
        try {
            $this->runtime?->flushOutput();
        } finally {
            $this->release();
            if ($this->onClose !== null) {
                ($this->onClose)($connection, $reason);
            }
        }
    }

    private function fail(Throwable $error): void
    {
        // Исключение из onError может подняться через несколько уровней runtime.
        // Не уведомляем приложение повторно об одной и той же ошибке.
        if ($this->errorReported) {
            throw $error;
        }
        $this->errorReported = true;
        try {
            $this->shutdown('runtime_error', 1);
        } finally {
            if ($this->onError !== null) {
                ($this->onError)($error);
            } else {
                throw $error;
            }
        }
    }

    private function cancelHandshakeTimer(): void
    {
        if ($this->handshakeTimer !== null) {
            $this->loop->offDelay($this->handshakeTimer);
            $this->handshakeTimer = null;
        }
    }

    private function release(): void
    {
        $this->closed = true;
        if ($this->connection !== null) {
            $this->connection->onStream = null;
            $this->connection->onDatagram = null;
            $this->connection->onDatagramStatus = null;
        }
        $this->connection = null;
        $this->cancelHandshakeTimer();
        $this->engine->onProgress = null;
        $this->engine->onConnection = null;
        $this->engine->onAttemptClosed = null;
        $this->engine->onLocalPathResult = null;
        $this->engine->onError = null;
        $this->runtime?->close();
        $this->runtime = null;
        foreach (array_keys($this->sockets) as $local) {
            $this->retirePath($local);
        }
        $this->localAddress = null;
        $this->candidateAddress = null;
    }
}
