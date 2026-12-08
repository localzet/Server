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
use localzet\Server\Transport\PacketEngineInterface;
use Localzet\Server\Native\QuicEndpoint;
use LogicException;
use Throwable;

/**
 * Общий QUIC-движок с объектами соединений и потоков.
 * Сокет и event loop остаются во владении внешнего пакетного runtime.
 */
abstract class QuicEngine implements PacketEngineInterface, QuicStreamEngine, QuicDatagramEngine, QuicDatagramFeedbackEngine, QuicPathEngine
{
    /** @var array<int,QuicConnection> */
    private array $connections = [];
    private readonly QuicEndpoint $endpoint;
    protected ?string $localAddress = null;
    private bool $dispatching = false;
    private readonly bool $localAddressMetadata;
    /** @var (Closure(QuicConnection):void)|null */
    public ?Closure $onConnection = null;
    /** @var (Closure(QuicConnection):void)|null */
    public ?Closure $onClose = null;
    /** @var (Closure(Throwable,?QuicConnection):void)|null */
    public ?Closure $onError = null;
    /** @var (Closure():void)|null Уведомление runtime о новом выводе или deadline. */
    public ?Closure $onProgress = null;

    /** @param array<string,int|string> $options */
    protected function __construct(array $options, private readonly bool $localIsServer)
    {
        if (!class_exists(QuicEndpoint::class) || !method_exists(QuicEndpoint::class, 'consumeStream')
            || !method_exists(QuicEndpoint::class, 'getWritableBytes')) {
            throw new LogicException('The native QUIC extension with stream API is required.');
        }
        if (($options['max_datagram_frame_size'] ?? 0) !== 0
            && (!method_exists(QuicEndpoint::class, 'sendDatagram')
                || !method_exists(QuicEndpoint::class, 'getMaxDatagramSize'))) {
            throw new LogicException('The native QUIC DATAGRAM extension is required.');
        }
        if (!method_exists(QuicEndpoint::class, 'getPathMaxUdpPayloadSize')
            && (isset($options['max_tx_udp_payload_size']) || isset($options['max_datagram_payload_size'])
                || isset($options['pmtud']) || ($options['max_datagram_frame_size'] ?? 0) > 1200)) {
            throw new LogicException('Native QUIC path MTU options require a compatible extension.');
        }
        if (($options['allow_rebinding'] ?? 0) !== 0 && !method_exists(QuicEndpoint::class, 'supportsRebinding')) {
            throw new LogicException('Native QUIC rebinding is unavailable.');
        }
        if (($options['allow_ip_migration'] ?? 0) !== 0 && !method_exists(QuicEndpoint::class, 'supportsPeerIpMigration')) {
            throw new LogicException('Native QUIC peer IP migration is unavailable.');
        }
        if ((isset($options['worker_id']) || isset($options['worker_route_key']))
            && !method_exists(QuicEndpoint::class, 'routePacket')) {
            throw new LogicException('Native QUIC worker routing is unavailable.');
        }
        $this->localAddressMetadata = ($options['local_address_metadata'] ?? 0) === 1;
        if ($this->localAddressMetadata && (!$localIsServer
            || !method_exists(QuicEndpoint::class, 'supportsLocalAddressMetadata'))) {
            throw new LogicException('Native QUIC local address metadata is unavailable.');
        }
        $this->endpoint = new QuicEndpoint(array_replace($options, [
            'client' => $localIsServer ? 0 : 1,
            'streaming_receive' => 1,
            'manual_receive_credit' => 1,
        ]));
    }

    public function receive(string $datagram, string $remoteAddress, string $localAddress): void
    {
        if (!$this->allowsLocalAddress($localAddress)) {
            throw new LogicException('A QUIC engine owns one local address.');
        }
        $this->localAddress ??= $localAddress;
        $this->endpoint->receive($datagram, $remoteAddress, $localAddress);
    }

    protected function allowsLocalAddress(string $address): bool
    {
        return $this->localAddressMetadata || $this->localAddress === null || $this->localAddress === $address;
    }

    /** @param array<string,mixed> $event */
    protected function onNativeEvent(QuicConnection $connection, array $event): bool
    {
        return false;
    }

    public function drainOutput(): array
    {
        return $this->endpoint->drainOutput();
    }

    public function nextTimeout(): ?float
    {
        return $this->endpoint->nextTimeout();
    }

    public function handleTimeout(): void
    {
        $this->endpoint->handleTimeout();
    }

    /** @internal Доступ только для объектов соединения и потока. */
    public function native(): QuicEndpoint
    {
        return $this->endpoint;
    }

    public function getPathMaxUdpPayloadSize(int $connectionId): int
    {
        return method_exists($this->endpoint, 'getPathMaxUdpPayloadSize')
            ? $this->endpoint->getPathMaxUdpPayloadSize($connectionId) : 0;
    }

    public function getMaxDatagramSize(int $connectionId): int
    {
        return method_exists($this->endpoint, 'getMaxDatagramSize')
            ? $this->endpoint->getMaxDatagramSize($connectionId) : 0;
    }

    public function sendDatagram(int $connectionId, string $data): bool
    {
        return method_exists($this->endpoint, 'sendDatagram')
            && $this->endpoint->sendDatagram($connectionId, $data);
    }

    public function sendTrackedDatagram(int $connectionId, string $data, int $datagramId): bool
    {
        if (!method_exists($this->endpoint, 'sendTrackedDatagram')) {
            throw new LogicException('Native QUIC DATAGRAM feedback is unavailable.');
        }
        return $this->endpoint->sendTrackedDatagram($connectionId, $data, $datagramId);
    }

    public function openStream(int $connectionId, bool $bidirectional): ?int
    {
        return $this->endpoint->openStream($connectionId, $bidirectional);
    }

    public function getWritableBytes(int $connectionId, int $streamId): int
    {
        return $this->endpoint->getWritableBytes($connectionId, $streamId);
    }

    public function writeStream(int $connectionId, int $streamId, string $data): int
    {
        return $this->endpoint->writeStream($connectionId, $streamId, $data);
    }

    public function finishStream(int $connectionId, int $streamId): void
    {
        $this->endpoint->finishStream($connectionId, $streamId);
    }

    public function resetStream(int $connectionId, int $streamId, int $applicationErrorCode): void
    {
        $this->endpoint->resetStream($connectionId, $streamId, $applicationErrorCode);
    }

    public function stopReceiving(int $connectionId, int $streamId, int $applicationErrorCode): void
    {
        $this->endpoint->stopReceiving($connectionId, $streamId, $applicationErrorCode);
    }

    public function consumeStream(int $connectionId, int $streamId, int $bytes): void
    {
        $this->endpoint->consumeStream($connectionId, $streamId, $bytes);
    }

    public function abortConnection(int $connectionId, int $applicationErrorCode): void
    {
        $this->endpoint->abortConnection($connectionId, $applicationErrorCode);
    }

    /** @internal */
    public function changed(): void
    {
        if (!$this->dispatching) {
            // Операция из пользовательского таймера может создать closed
            // без последующего сетевого события.
            $this->dispatchEvents();
            if ($this->onProgress !== null) {
                ($this->onProgress)();
            }
        }
    }

    /** @return array<int,QuicConnection> */
    public function getConnections(): array
    {
        return $this->connections;
    }

    public function beginDrain(): void
    {
        $this->endpoint->beginDrain();
        $this->changed();
    }

    public function hasPendingDrain(): bool
    {
        return $this->endpoint->hasPendingDrain();
    }

    /**
     * Вызывает callbacks последовательно, без вложенного dispatch.
     * События соединений, уже уничтоженных native-движком, не оживляют их.
     */
    public function dispatchEvents(): void
    {
        if ($this->dispatching) {
            return;
        }
        $this->dispatching = true;
        try {
            $events = $this->endpoint->pollEvents();
            do {
                $this->dispatchBatch($events);
                // Даже writable callback на пустом batch может закрыть соединение.
                $events = $this->endpoint->pollEvents();
            } while ($events !== []);
        } finally {
            $this->dispatching = false;
        }
    }

    /** @param list<array<string,mixed>> $events */
    private function dispatchBatch(array $events): void
    {
        $closed = [];
        foreach ($events as $event) {
            if ($event['type'] === 'closed') {
                $closed[$event['connection_id']] = true;
            }
        }
        foreach ($events as $event) {
            $id = $event['connection_id'];
            $connection = $this->connections[$id] ?? null;
            try {
                if ($event['type'] === 'closed') {
                    if ($connection !== null) {
                        unset($this->connections[$id]);
                        try {
                            $connection->nativeClosed();
                        } finally {
                            try {
                                if ($this->onClose !== null) {
                                    ($this->onClose)($connection);
                                }
                            } finally {
                                $this->onNativeClose($id, $event['reason'] ?? 'unknown', $connection);
                            }
                        }
                    } else {
                        $this->onNativeClose($id, $event['reason'] ?? 'unknown', null);
                    }
                    continue;
                }
                if (isset($closed[$id])) {
                    continue;
                }
                if ($event['type'] === 'connected' && $connection === null) {
                    $connection = new QuicConnection($this, $id, $event['remote_address'], $this->localAddressMetadata ? $event['local_address'] : ($this->localAddress ?? ''), $this->localIsServer);
                    $this->connections[$id] = $connection;
                    if ($this->onConnection !== null) {
                        ($this->onConnection)($connection);
                    }
                } elseif ($connection !== null && !$connection->isClosed()) {
                    if (!$this->onNativeEvent($connection, $event)) {
                        $connection->dispatch($event);
                    }
                }
            } catch (Throwable $error) {
                $this->failConnection($error, $connection);
            }
        }
        // Общий бюджет может освободиться при ACK другого потока.
        foreach ($this->connections as $connection) {
            try {
                $connection->notifyWritable();
            } catch (Throwable $error) {
                $this->failConnection($error, $connection);
            }
        }
    }

    /** Позволяет клиенту обработать завершение ещё не установленного соединения. */
    protected function onNativeClose(int $id, string $reason, ?QuicConnection $connection): void
    {
    }

    /** Ошибка callback одного соединения не должна терять события других. */
    private function failConnection(Throwable $error, ?QuicConnection $connection): void
    {
        if ($this->onError === null) {
            throw $error;
        }
        try {
            $connection?->abort(1);
        } catch (Throwable $closeError) {
            ($this->onError)($closeError, $connection);
        }
        ($this->onError)($error, $connection);
    }
}
