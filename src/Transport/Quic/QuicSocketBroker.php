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
use Localzet\Server\Native\QuicEndpoint;
use Throwable;
use UnexpectedValueException;

/**
 * Единственный читатель UDP listener-а. Вход распределяется по CID,
 * выход всех worker-ов отправляется с исходного listener socket.
 * Нет состояния QUIC/TLS и неограниченных очередей в broker-е.
 *
 * @internal
 */
final class QuicSocketBroker
{
    private bool $started = false;
    private bool $closed = false;
    /** @var list<QuicIpcChannel|null> */
    private array $channels;
    public int $forwarded = 0;
    public int $sent = 0;
    public int $dropped = 0;
    public int $malformed = 0;

    /**
     * @param resource $socket
     * @param list<QuicIpcChannel|null> $channels Фиксированные worker IDs 0..N-1.
     * @param Closure(Throwable):void $onError
     */
    public function __construct(
        private $socket,
        private readonly EventInterface $loop,
        array $channels,
        private readonly string $routingKey,
        private readonly Closure $onError,
    ) {
        if (!is_resource($socket) || !array_is_list($channels) || count($channels) < 1
            || count($channels) > 65536 || strlen($routingKey) !== 32
            || !method_exists(QuicEndpoint::class, 'routePacket')) {
            throw new InvalidArgumentException('Invalid QUIC broker configuration.');
        }
        $this->channels = $channels;
        // Не принимаем wildcard: исходящий IP должен совпадать с входящим.
        $local = stream_socket_get_name($socket, false);
        if (!is_string($local)) {
            throw new InvalidArgumentException('QUIC broker requires a bound UDP socket.');
        }
        QuicIpcChannel::encode($local, '');
        $host = trim(substr($local, 0, (int)strrpos($local, ':')), '[]');
        $packed = inet_pton($host);
        if ($packed === false || $packed === str_repeat("\0", strlen($packed))
            || $packed === inet_pton('::ffff:0.0.0.0') || !stream_set_blocking($socket, false)) {
            throw new InvalidArgumentException('QUIC broker requires a concrete nonblocking UDP address.');
        }
    }

    public function start(): void
    {
        if ($this->started || $this->closed) {
            throw new InvalidArgumentException('QUIC broker is single-use.');
        }
        $this->started = true;
        try {
            $this->loop->onReadable($this->socket, $this->readUdp(...));
            foreach ($this->channels as $channel) {
                if ($channel !== null) {
                    $this->loop->onReadable($channel->socket(), fn () => $this->readWorker($channel));
                }
            }
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    /**
     * В master нет event loop: supervisor собирает descriptors всех broker-ов
     * в один stream_select. Список обновляется после reap/fork.
     * @return list<resource>
     */
    public function readableSockets(): array
    {
        if ($this->closed || $this->started) {
            return [];
        }
        $sockets = [$this->socket];
        foreach ($this->channels as $channel) {
            if ($channel !== null) {
                $sockets[] = $channel->socket();
            }
        }
        return $sockets;
    }

    /** @param resource $socket */
    public function dispatchReadable($socket): void
    {
        if ($this->closed || $this->started) {
            return;
        }
        if ($socket === $this->socket) {
            $this->readUdp();
            return;
        }
        foreach ($this->channels as $channel) {
            if ($channel !== null && $channel->socket() === $socket) {
                $this->readWorker($channel);
                return;
            }
        }
    }

    /** Меняем только слот, а не число worker-ов или routing key поколения. */
    public function setChannel(int $worker, ?QuicIpcChannel $channel): void
    {
        if ($this->closed || $this->started || !array_key_exists($worker, $this->channels)) {
            throw new InvalidArgumentException('Cannot replace QUIC broker slot.');
        }
        $this->channels[$worker] = $channel;
    }

    private function readUdp(): void
    {
        try {
            for ($i = 0; $i < 32 && !$this->closed; ++$i) {
                $packet = DatagramSocketIo::receive($this->socket);
                if ($packet === null) {
                    break;
                }
                $worker = QuicEndpoint::routePacket($packet['datagram'], $this->routingKey, count($this->channels));
                if ($worker === null || $this->channels[$worker] === null
                    || !$this->channels[$worker]->send($packet['address'], $packet['datagram'])) {
                    ++$this->dropped;
                } else {
                    ++$this->forwarded;
                }
            }
        } catch (Throwable $error) {
            ($this->onError)($error);
        }
    }

    private function readWorker(QuicIpcChannel $channel): void
    {
        try {
            for ($i = 0; $i < 32 && !$this->closed; ++$i) {
                try {
                    $packet = $channel->receive();
                } catch (UnexpectedValueException) {
                    ++$this->malformed;
                    continue;
                }
                if ($packet === null) {
                    break;
                }
                // При EAGAIN/EMSGSIZE теряем отдельную датаграмму, а не весь worker.
                $written = QuicEndpoint::sendUdpPacket($this->socket, $packet['address'], $packet['datagram'], true);
                if ($written === null || $written === false) {
                    ++$this->dropped;
                } else {
                    ++$this->sent;
                }
            }
        } catch (Throwable $error) {
            ($this->onError)($error);
        }
    }

    /** Снимаем watchers; descriptor закрывает владелец. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->started) {
            $this->loop->offReadable($this->socket);
            foreach ($this->channels as $channel) {
                if ($channel !== null) {
                    $this->loop->offReadable($channel->socket());
                }
            }
        }
    }
}
