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

/**
 * Серверный QUIC-движок с объектами соединений и потоков.
 * Сокет и event loop остаются во владении внешнего пакетного runtime.
 */
final class QuicServerEngine implements PacketEngineInterface
{
    /** @var array<int,QuicConnection> */
    private array $connections = [];
    private readonly QuicEndpoint $endpoint;
    private ?string $localAddress = null;
    private bool $dispatching = false;
    /** @var (Closure(QuicConnection):void)|null */
    public ?Closure $onConnection = null;
    /** @var (Closure(QuicConnection):void)|null */
    public ?Closure $onClose = null;
    /** @var (Closure():void)|null Уведомление runtime о новом выводе или deadline. */
    public ?Closure $onProgress = null;

    /** @param array<string,int|string> $options */
    public function __construct(array $options)
    {
        if (!class_exists(QuicEndpoint::class) || !method_exists(QuicEndpoint::class, 'consumeStream')
            || !method_exists(QuicEndpoint::class, 'getWritableBytes')) {
            throw new LogicException('The native QUIC extension with stream API is required.');
        }
        $this->endpoint = new QuicEndpoint(array_replace($options, [
            'streaming_receive' => 1,
            'manual_receive_credit' => 1,
        ]));
    }

    public function receive(string $datagram, string $remoteAddress, string $localAddress): void
    {
        if ($this->localAddress !== null && $localAddress !== $this->localAddress) {
            throw new LogicException('A QUIC server engine owns one local address.');
        }
        $this->localAddress = $localAddress;
        $this->endpoint->receive($datagram, $remoteAddress, $localAddress);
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
            do {
                $events = $this->endpoint->pollEvents();
                $this->dispatchBatch($events);
                // Вызовы приложения внутри callback могут создать новые
                // lifecycle events. Забираем их до обновления deadline.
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
            if ($event['type'] === 'closed') {
                if ($connection !== null) {
                    unset($this->connections[$id]);
                    $connection->nativeClosed();
                    if ($this->onClose !== null) {
                        ($this->onClose)($connection);
                    }
                }
                continue;
            }
            if (isset($closed[$id])) {
                continue;
            }
            if ($event['type'] === 'connected' && $connection === null) {
                $connection = new QuicConnection($this, $id, $event['remote_address'], $this->localAddress ?? '');
                $this->connections[$id] = $connection;
                if ($this->onConnection !== null) {
                    ($this->onConnection)($connection);
                }
            } elseif ($connection !== null && !$connection->isClosed()) {
                $connection->dispatch($event);
            }
        }
        // Общий бюджет может освободиться при ACK другого потока.
        foreach ($this->connections as $connection) {
            $connection->notifyWritable();
        }
    }
}
