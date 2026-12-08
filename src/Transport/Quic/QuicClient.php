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
    private ?QuicUdpErrorMonitor $errorMonitor = null;
    /** @var resource|null */
    private $socket = null;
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
        // Не запускаем блокирующее разрешение DNS внутри event loop.
        if (!preg_match('/^(?:\[([0-9a-fA-F:.]+)\]|([0-9.]+)):([0-9]{1,5})$/D', $remoteAddress, $parts)) {
            throw new InvalidArgumentException('QUIC client requires a numeric IP and port.');
        }
        $host = $parts[1] !== '' ? $parts[1] : $parts[2];
        $packed = filter_var($host, FILTER_VALIDATE_IP) !== false ? inet_pton($host) : false;
        $port = (int)$parts[3];
        if ($packed === false || $port < 1 || $port > 65535
            || $packed === str_repeat("\0", strlen($packed)) || $packed === inet_pton('::ffff:0.0.0.0')
            || !is_finite($handshakeTimeout) || $handshakeTimeout <= 0) {
            throw new InvalidArgumentException('Invalid QUIC client address or handshake timeout.');
        }
        $ip = inet_ntop($packed);
        if ($ip === false) {
            throw new InvalidArgumentException('Invalid QUIC client IP address.');
        }
        $this->remoteAddress = (strlen($packed) === 16 ? '[' . $ip . ']' : $ip) . ':' . $port;
        $allowed = ['alpn', 'ca_file', 'max_streams', 'max_body_bytes', 'max_buffer_bytes', 'idle_timeout_ms', 'max_output_bytes', 'max_datagram_frame_size',
            'max_tx_udp_payload_size', 'max_datagram_payload_size', 'pmtud', 'pmtu_socket', 'udp_error_queue'];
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
            // UDP connect выбирает конкретный локальный адрес и фильтрует peer.
            $socket = @stream_socket_client('udp://' . $this->remoteAddress, $errno, $error, 0);
            if (!is_resource($socket)) {
                throw new RuntimeException('Unable to open QUIC UDP socket: ' . $error, $errno);
            }
            $this->socket = $socket;
            stream_set_blocking($socket, false);
            if ($this->pmtuSocket) {
                QuicEndpoint::configurePmtuSocket($socket);
            }
            $local = stream_socket_get_name($socket, false);
            if (!is_string($local) || $local === '') {
                throw new RuntimeException('Unable to determine local QUIC address.');
            }
            if ($this->udpErrorQueue) {
                $this->errorMonitor = new QuicUdpErrorMonitor($socket, $this->loop, function (array $record): void {
                    ++$this->udpErrorCount;
                    if ($this->onUdpError !== null) {
                        ($this->onUdpError)($record);
                    }
                }, $this->fail(...));
            }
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
                sender: $this->udpErrorQueue
                    ? static fn ($socket, string $address, string $data) => QuicEndpoint::sendUdpPacket($socket, $address, $data, true)
                    : ($this->pmtuSocket ? QuicEndpoint::sendUdpPacket(...) : null),
                onDropped: function (int $bytes): void {
                    ++$this->droppedOutputPackets;
                },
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
            $this->engine->onAttemptClosed = function (string $reason, ?QuicConnection $connection): void {
                if (!$this->closing) {
                    $this->finish($reason, $connection);
                }
            };
            $this->engine->connect($this->remoteAddress, $local, $this->serverName);
            $this->loop->onReadable($socket, $this->readDatagrams(...));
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

    /** Ограничиваем число датаграмм за tick, чтобы не монополизировать loop. */
    private function readDatagrams(): void
    {
        try {
            $this->errorMonitor?->poll();
            for ($i = 0; $i < 32 && is_resource($this->socket) && !$this->closed; $i++) {
                $packet = $this->udpErrorQueue ? QuicEndpoint::receiveUdpPacket($this->socket) : DatagramSocketIo::receive($this->socket);
                if ($packet === null) {
                    break;
                }
                if ($packet['datagram'] !== '') {
                    $this->runtime?->receive($packet['datagram'], $packet['address']);
                }
            }
        } catch (Throwable $e) {
            $this->fail($e);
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
        $this->engine->onError = null;
        $this->runtime?->close();
        $this->runtime = null;
        $this->errorMonitor?->close();
        $this->errorMonitor = null;
        if (is_resource($this->socket)) {
            $this->loop->offReadable($this->socket);
            fclose($this->socket);
        }
        $this->socket = null;
    }
}
