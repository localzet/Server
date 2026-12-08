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
use localzet\Server\Events\EventInterface;
use Localzet\Server\Native\QuicEndpoint;
use Throwable;

/**
 * Независимый ограниченный polling Linux error queue.
 * Не вызываем диагностику внутри отправки UDP FIFO: callback может закрыть runtime.
 * @internal
 */
final class QuicUdpErrorMonitor
{
    private ?int $timer = null;
    private bool $closed = false;
    private bool $polling = false;

    /**
     * @param resource $socket
     * @param Closure(array<string,mixed>):void $onRecord
     * @param Closure(Throwable):void $onError
     */
    public function __construct(
        private $socket,
        private readonly EventInterface $loop,
        private readonly Closure $onRecord,
        private readonly Closure $onError,
    ) {
        QuicEndpoint::configureUdpErrorQueue($socket, true);
        try {
            $this->timer = $loop->repeat(0.05, $this->poll(...));
        } catch (Throwable $error) {
            QuicEndpoint::configureUdpErrorQueue($socket, false);
            throw $error;
        }
    }

    public function poll(): void
    {
        if ($this->closed || $this->polling || !is_resource($this->socket)) {
            return;
        }
        $this->polling = true;
        try {
            foreach (QuicEndpoint::pollUdpErrors($this->socket, 32) as $record) {
                if ($this->closed) {
                    break;
                }
                ($this->onRecord)($record);
            }
        } catch (Throwable $error) {
            ($this->onError)($error);
        } finally {
            $this->polling = false;
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->timer !== null) {
            $this->loop->offRepeat($this->timer);
            $this->timer = null;
        }
        // Сокет остаётся у владельца; отключаем диагностику до его закрытия.
        if (is_resource($this->socket)) {
            try {
                QuicEndpoint::configureUdpErrorQueue($this->socket, false);
            } catch (Throwable) {
                // Не препятствуем освобождению сокета при ошибке shutdown.
            }
        }
        $this->socket = null;
    }
}
