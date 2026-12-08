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
use LogicException;
use Localzet\Server\Native\QuicEndpoint;
use Throwable;

/**
 * Жизненный цикл IPC-слотов одного UDP listener-а.
 * Master хранит только broker ends; каждый fork получает свежую пару.
 * При reap прежняя очередь закрывается целиком до планирования replacement.
 *
 * @internal
 */
final class QuicSupervisorSlots
{
    private readonly QuicSocketBroker $broker;
    private readonly string $routingKey;
    /** @var array<int,QuicIpcChannel> */
    private array $channels = [];
    /** @var array{int,resource,resource}|null */
    private ?array $pending = null;
    private bool $closed = false;

    /**
     * @param resource $socket
     * @param Closure(Throwable):void $onError
     * @param null|Closure(array<string,mixed>):void $onUdpError
     */
    public function __construct(
        $socket,
        EventInterface $loop,
        private readonly int $count,
        Closure $onError,
        bool $pmtuSocket = false,
        ?Closure $onUdpError = null,
        ?string $routingKey = null,
        bool $packetInfo = false,
        bool $allowScoped = false,
    ) {
        if ($count < 2 || $count > 65536) {
            throw new InvalidArgumentException('Invalid QUIC supervisor worker count.');
        }
        if ($routingKey !== null && strlen($routingKey) !== 32) {
            throw new InvalidArgumentException('Invalid inherited QUIC routing key.');
        }
        $this->routingKey = $routingKey ?? random_bytes(32);
        if (method_exists(QuicEndpoint::class, 'markBrokerSocketCloseOnExec')) {
            QuicEndpoint::markBrokerSocketCloseOnExec($socket);
        }
        $this->broker = new QuicSocketBroker($socket, $loop, array_fill(0, $count, null), $this->routingKey, $onError, $pmtuSocket, $onUdpError, $packetInfo, $allowScoped);
    }

    /** Только для приватного SCM_RIGHTS transfer, не для status/log.
     * @return array{key:string,count:int,slots:list<int>}
     */
    public function transferMetadata(): array
    {
        if ($this->closed || $this->pending !== null || count($this->channels) !== $this->count
            || !method_exists(QuicEndpoint::class, 'markBrokerSocketCloseOnExec')) {
            throw new LogicException('QUIC hot upgrade requires all worker slots and close-on-exec support.');
        }
        $slots = array_keys($this->channels);
        sort($slots);
        return ['key' => base64_encode($this->routingKey), 'count' => $this->count, 'slots' => $slots];
    }

    /** @return array<string,resource> */
    public function transferResources(int $index): array
    {
        $this->transferMetadata();
        $resources = [];
        foreach ($this->channels as $worker => $channel) {
            $resources["quic:{$index}:{$worker}"] = $channel->socket();
        }
        return $resources;
    }

    /** @param resource $socket Восстановленный master end, не worker end. */
    public function adoptChannel(int $worker, $socket): void
    {
        if ($this->closed || $this->pending !== null || $worker < 0 || $worker >= $this->count
            || isset($this->channels[$worker]) || !method_exists(QuicEndpoint::class, 'markBrokerSocketCloseOnExec')) {
            throw new LogicException('Invalid inherited QUIC worker slot.');
        }
        QuicEndpoint::markBrokerSocketCloseOnExec($socket);
        $channel = new QuicIpcChannel($socket);
        $this->broker->setChannel($worker, $channel);
        $this->channels[$worker] = $channel;
    }

    public function broker(): QuicSocketBroker
    {
        return $this->broker;
    }

    /** Вызывается до pcntl_fork; пока слот недоступен для broker-а. */
    public function prepare(int $worker): void
    {
        if ($this->closed || $worker < 0 || $worker >= $this->count
            || $this->pending !== null || isset($this->channels[$worker])) {
            throw new LogicException('QUIC supervisor slot is unavailable.');
        }
        [$brokerEnd, $workerEnd] = QuicIpcChannel::pair();
        try {
            if (method_exists(QuicEndpoint::class, 'markBrokerSocketCloseOnExec')) {
                QuicEndpoint::markBrokerSocketCloseOnExec($brokerEnd);
                QuicEndpoint::markBrokerSocketCloseOnExec($workerEnd);
            }
            $this->pending = [$worker, $brokerEnd, $workerEnd];
        } catch (Throwable $error) {
            fclose($brokerEnd);
            fclose($workerEnd);
            throw $error;
        }
    }

    /** Вызывается только в родителе после успешного fork. */
    public function commitParent(): void
    {
        if ($this->pending === null) {
            throw new LogicException('No pending QUIC worker fork.');
        }
        [$worker, $brokerEnd, $workerEnd] = $this->pending;
        $this->pending = null;
        fclose($workerEnd);
        try {
            $channel = new QuicIpcChannel($brokerEnd);
            $this->broker->setChannel($worker, $channel);
            $this->channels[$worker] = $channel;
        } catch (Throwable $error) {
            fclose($brokerEnd);
            throw $error;
        }
    }

    /** Отмена неудавшегося fork: закрываем оба конца новой пары. */
    public function cancel(): void
    {
        if ($this->pending !== null) {
            [, $brokerEnd, $workerEnd] = $this->pending;
            $this->pending = null;
            fclose($brokerEnd);
            fclose($workerEnd);
        }
    }

    /**
     * Вызывается только в дочерней копии объекта. Не выполняет shutdown
     * сокетов master-а, а закрывает унаследованные ссылки на descriptors.
     * @return array{channel:QuicIpcChannel,options:array{worker_id:int,worker_route_key:string}}
     */
    public function takeChild(): array
    {
        if ($this->pending === null) {
            throw new LogicException('No pending QUIC child channel.');
        }
        [$worker, $brokerEnd, $workerEnd] = $this->pending;
        $this->pending = null;
        fclose($brokerEnd);
        $this->close();
        return [
            'channel' => new QuicIpcChannel($workerEnd),
            'options' => ['worker_id' => $worker, 'worker_route_key' => $this->routingKey],
        ];
    }

    /** Слот удаляется до crash backoff или rolling replacement. */
    public function retire(int $worker): void
    {
        if (isset($this->channels[$worker])) {
            $this->broker->setChannel($worker, null);
            fclose($this->channels[$worker]->socket());
            unset($this->channels[$worker]);
        }
    }

    /** Закрывает только принадлежащие pool IPC descriptors, не UDP listener. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->cancel();
        foreach (array_keys($this->channels) as $worker) {
            $this->retire($worker);
        }
        $this->broker->close();
        $this->closed = true;
    }
}
