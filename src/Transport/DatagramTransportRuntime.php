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
    private bool $writable = false;
    private bool $closed = false;

    /**
     * @param resource $socket
     * @param Closure():void $onEvents Обработка событий движка.
     * @param Closure(int):void $onRead Учёт входящих байтов.
     * @param Closure(int):void $onSent Учёт записанных байтов.
     * @param Closure(Throwable):void $onError Ошибка асинхронного callback.
     * @param null|Closure(resource,string,string):(int|false|null) $sender
     * @param null|Closure(int):void $onDropped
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
    ) {
        $this->output = new DatagramOutputQueue($maxOutputBytes);
    }

    public function receive(string $datagram, string $remoteAddress): void
    {
        if ($this->closed) {
            return;
        }
        $this->engine->receive($datagram, $remoteAddress, $this->localAddress);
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
        if ($this->closed || !is_resource($this->socket) || $this->output === null) {
            return;
        }
        // Не извлекаем новый native batch, пока предыдущий не передан сокету.
        if (!DatagramSocketIo::flush($this->socket, $this->output, $this->onSent, $this->sender, $this->onDropped)) {
            $this->watchWritable();
            return;
        }
        $this->unwatchWritable();
        $this->output->appendBatch($this->engine->drainOutput());
        if (!DatagramSocketIo::flush($this->socket, $this->output, $this->onSent, $this->sender, $this->onDropped)) {
            $this->watchWritable();
        }
    }

    public function hasPendingOutput(): bool
    {
        return $this->output !== null && !$this->output->isEmpty();
    }

    private function watchWritable(): void
    {
        if ($this->closed || $this->writable || !is_resource($this->socket)) {
            return;
        }
        $this->loop->onWritable($this->socket, function (): void {
            if ($this->closed) {
                return;
            }
            try {
                $this->flushOutput();
            } catch (Throwable $e) {
                $this->unwatchWritable();
                ($this->onError)($e);
            }
        });
        $this->writable = true;
    }

    private function unwatchWritable(): void
    {
        if ($this->writable) {
            $this->writable = false;
            if (is_resource($this->socket)) {
                $this->loop->offWritable($this->socket);
            }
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
    }
}
