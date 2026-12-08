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
use localzet\Server\Transport\DatagramTransportRuntime;
use Throwable;
use UnexpectedValueException;

/**
 * Связывает worker-owned QUIC engine с закрытым IPC каналом.
 * Worker не читает и не пишет публичный UDP descriptor.
 *
 * @internal
 */
final class QuicWorkerRuntime
{
    private readonly DatagramTransportRuntime $runtime;
    private bool $closed = false;
    public int $received = 0;
    public int $sent = 0;
    public int $dropped = 0;
    public int $malformed = 0;

    /** @param Closure(Throwable):void $onError */
    public function __construct(
        private readonly QuicServerEngine $engine,
        private readonly QuicIpcChannel $channel,
        private readonly EventInterface $loop,
        string $localAddress,
        private readonly Closure $onError,
    ) {
        QuicIpcChannel::encode($localAddress, '');
        $this->runtime = new DatagramTransportRuntime(
            $engine,
            $loop,
            $channel->socket(),
            $localAddress,
            $engine->dispatchEvents(...),
            function (int $bytes): void {
                ++$this->received;
            },
            function (int $bytes): void {
                ++$this->sent;
            },
            $onError,
            sender: fn ($socket, string $address, string $data) => $this->channel->send($address, $data) ? strlen($data) : false,
            onDropped: function (int $bytes): void {
                ++$this->dropped;
            },
        );
        try {
            $engine->onProgress = function (): void {
                $this->runtime->flushOutput();
                $this->runtime->refreshTimeout();
            };
            $loop->onReadable($channel->socket(), $this->read(...));
            $this->runtime->refreshTimeout();
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    private function read(): void
    {
        try {
            for ($i = 0; $i < 32 && !$this->closed; ++$i) {
                try {
                    $packet = $this->channel->receive();
                } catch (UnexpectedValueException) {
                    ++$this->malformed;
                    continue;
                }
                if ($packet === null) {
                    break;
                }
                if ($packet['datagram'] !== '') {
                    $this->runtime->receive($packet['datagram'], $packet['address']);
                }
            }
        } catch (Throwable $error) {
            ($this->onError)($error);
        }
    }

    public function beginDrain(): void
    {
        if (!$this->closed) {
            $this->engine->beginDrain();
        }
    }

    public function hasPendingDrain(): bool
    {
        return !$this->closed && ($this->runtime->hasPendingOutput() || $this->engine->hasPendingDrain());
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->engine->onProgress = null;
        $this->loop->offReadable($this->channel->socket());
        $this->runtime->close();
    }
}
