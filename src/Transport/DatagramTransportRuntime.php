<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

namespace localzet\Server\Transport;

use Closure;
use LogicException;
use localzet\Server\Events\EventInterface;
use Throwable;

/**
 * Связывает пакетный движок с UDP-сокетом и выбранной событийной петлёй.
 * Владеет исходящей очередью, writable watcher и одним deadline.
 * Сокет, readable watcher и прикладные события принадлежат вызывающей стороне.
 */
final class DatagramTransportRuntime
{
    private ?DatagramOutputQueue $output;
    private ?int $timerId = null;
    private int $timerGeneration = 0;
    /** @var resource|null */
    private $writableSocket = null;
    /** @var array<string,resource> */
    private array $paths = [];
    private bool $closed = false;

    /**
     * @param resource $socket
     * @param Closure():void $onEvents Обработка событий движка.
     * @param Closure(int):void $onRead Учёт входящих байтов.
     * @param Closure(int):void $onSent Учёт записанных байтов.
     * @param Closure(Throwable):void $onError Ошибка асинхронного callback.
     * @param null|Closure(resource,string,string):(int|false|null) $sender
     * @param null|Closure(int):void $onDropped
     * @param null|Closure(resource,array{address:string,datagram:string,local_address?:string}):(int|false|null) $packetSender
     */
    public function __construct(
        private readonly PacketEngineInterface $engine,
        private readonly EventInterface $loop,
        private $socket,
        private readonly string $localAddress,
        private readonly Closure $onEvents,
        private readonly Closure $onRead,
        private readonly Closure $onSent,
        private readonly Closure $onError,
        int $maxOutputBytes = 1048576,
        private readonly ?Closure $sender = null,
        private readonly ?Closure $onDropped = null,
        private readonly bool $multiPath = false,
        private readonly bool $sharedSocketPaths = false,
        private readonly ?Closure $packetSender = null,
    ) {
        if ($sharedSocketPaths && ($multiPath || $packetSender === null)) {
            throw new LogicException('Shared UDP paths require a packet-aware sender and one socket.');
        }
        $this->output = new DatagramOutputQueue($maxOutputBytes);
        $this->paths[$localAddress] = $socket;
    }

    /** @param resource $socket */
    public function addPath(string $localAddress, $socket): void
    {
        if (!$this->multiPath || $this->closed || isset($this->paths[$localAddress])
            || count($this->paths) >= 2 || !is_resource($socket)) {
            throw new LogicException('Unable to register UDP path.');
        }
        $this->paths[$localAddress] = $socket;
    }

    /** Снимаем watcher до закрытия ресурса его владельцем. */
    public function removePath(string $localAddress): void
    {
        if (!$this->multiPath || !isset($this->paths[$localAddress])) {
            return;
        }
        if ($this->writableSocket === $this->paths[$localAddress]) {
            $this->unwatchWritable();
        }
        unset($this->paths[$localAddress]);
    }

    /** @param array{address:string,datagram:string,local_address?:string} $packet
     * @return resource|null
     */
    private function resolveSocket(array $packet)
    {
        return $this->multiPath
            ? ($this->paths[$packet['local_address'] ?? ''] ?? null)
            : $this->socket;
    }

    public function receive(string $datagram, string $remoteAddress, ?string $localAddress = null): void
    {
        if ($this->closed) {
            return;
        }
        $localAddress ??= $this->localAddress;
        if (!$this->sharedSocketPaths && !isset($this->paths[$localAddress])) {
            return;
        }
        $this->engine->receive($datagram, $remoteAddress, $localAddress);
        ($this->onRead)(strlen($datagram));
        $this->progress();
    }

    private function progress(): void
    {
        if ($this->closed) {
            return;
        }
        ($this->onEvents)();
        // Прикладной callback мог закрыть listener во время обработки события.
        $this->flushOutput();
        $this->refreshTimeout();
    }

    public function flushOutput(): void
    {
        if ($this->closed || $this->paths === [] || $this->output === null
            || (!$this->multiPath && !is_resource($this->socket))) {
            return;
        }
        // Не извлекаем новый native batch, пока предыдущий не передан сокету.
        if (!DatagramSocketIo::flush($this->paths[array_key_first($this->paths)], $this->output, $this->onSent, $this->sender, $this->onDropped, $this->multiPath ? $this->resolveSocket(...) : null, $this->packetSender)) {
            $this->watchWritable();
            return;
        }
        $this->unwatchWritable();
        $this->output->appendBatch($this->engine->drainOutput());
        if (!DatagramSocketIo::flush($this->paths[array_key_first($this->paths)], $this->output, $this->onSent, $this->sender, $this->onDropped, $this->multiPath ? $this->resolveSocket(...) : null, $this->packetSender)) {
            $this->watchWritable();
        }
    }

    public function hasPendingOutput(): bool
    {
        return $this->output !== null && !$this->output->isEmpty();
    }

    private function watchWritable(): void
    {
        $packet = $this->output?->peek();
        $socket = $packet === null ? null : $this->resolveSocket($packet);
        if ($this->closed || !is_resource($socket) || $this->writableSocket === $socket) {
            return;
        }
        $this->unwatchWritable();
        $this->loop->onWritable($socket, function () use ($socket): void {
            if ($this->closed || $this->writableSocket !== $socket) {
                return;
            }
            try {
                $this->flushOutput();
            } catch (Throwable $e) {
                $this->unwatchWritable();
                ($this->onError)($e);
            }
        });
        $this->writableSocket = $socket;
    }

    private function unwatchWritable(): void
    {
        $socket = $this->writableSocket;
        $this->writableSocket = null;
        if (is_resource($socket)) {
            $this->loop->offWritable($socket);
        }
    }

    public function refreshTimeout(): void
    {
        if ($this->closed) {
            return;
        }
        $this->cancelTimeout();
        $timeout = $this->engine->nextTimeout();
        if ($timeout === null) {
            return;
        }

        $generation = $this->timerGeneration;
        $this->timerId = $this->loop->delay(max(0.001, $timeout), function () use ($generation): void {
            if ($this->closed || $generation !== $this->timerGeneration) {
                return;
            }
            $this->timerId = null;
            try {
                $this->engine->handleTimeout();
                $this->progress();
            } catch (Throwable $e) {
                ($this->onError)($e);
            }
        });
    }

    private function cancelTimeout(): void
    {
        // Даже уже поставленный в очередь callback не должен сработать повторно.
        ++$this->timerGeneration;
        if ($this->timerId !== null) {
            $timerId = $this->timerId;
            $this->timerId = null;
            $this->loop->offDelay($timerId);
        }
    }

    /** Освобождает watchers, таймер и очередь, но не закрывает чужой сокет. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->cancelTimeout();
        $this->unwatchWritable();
        $this->output = null;
        $this->socket = null;
        $this->paths = [];
    }
}
