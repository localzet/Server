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
use localzet\Server\Transport\MultiplexedStreamInterface;
use LogicException;
use RuntimeException;

/**
 * Логический поток QUIC. Входящий буфер ограничен native receive credit.
 * Кредит возвращается при read(), а не при dispatch события.
 */
final class QuicStream implements MultiplexedStreamInterface
{
    private string $input = '';
    private int $received = 0;
    private bool $sendFinished = false;
    private bool $receiveFinished = false;
    private bool $receiveStopped = false;
    private bool $transportClosed = false;
    private ?int $readError = null;
    private bool $writableNotified = false;
    private ?Closure $readable = null;
    private ?Closure $writable = null;

    /** @internal */
    public function __construct(private readonly QuicConnection $connection, private readonly int $id)
    {
        StreamId::validate($id);
    }

    public function getId(): int
    {
        return $this->id;
    }
    public function getConnection(): QuicConnection
    {
        return $this->connection;
    }
    public function isBidirectional(): bool
    {
        return StreamId::isBidirectional($this->id);
    }
    public function isLocallyInitiated(): bool
    {
        return StreamId::isLocallyInitiated($this->id, $this->connection->isServer());
    }

    public function canSend(): bool
    {
        return StreamId::allowsSend($this->id, $this->connection->isServer()) && !$this->sendFinished
            && !$this->transportClosed && !$this->connection->isClosed();
    }

    public function canReceive(): bool
    {
        return StreamId::allowsReceive($this->id, $this->connection->isServer()) && !$this->receiveFinished
            && !$this->receiveStopped && !$this->transportClosed && $this->readError === null;
    }

    public function getReadableBytes(): int
    {
        return strlen($this->input);
    }

    public function getWritableBytes(): int
    {
        return $this->canSend()
            ? $this->connection->engine()->getWritableBytes($this->connection->getId(), $this->id)
            : 0;
    }

    public function write(string $data): int
    {
        $this->requireSend();
        $written = $this->connection->engine()->writeStream($this->connection->getId(), $this->id, $data);
        // Пустая запись не создаёт новый переход готовности.
        if ($written > 0 || $this->getWritableBytes() === 0) {
            $this->writableNotified = false;
        }
        $this->connection->engine()->changed();
        return $written;
    }

    /** Пустая строка означает would-block, null — нормальный EOF. */
    public function read(int $maxBytes): ?string
    {
        if ($maxBytes <= 0) {
            throw new InvalidArgumentException('Read size must be positive.');
        }
        if (!StreamId::allowsReceive($this->id, $this->connection->isServer())) {
            throw new LogicException('QUIC stream does not permit reading.');
        }
        if ($this->input !== '') {
            $data = substr($this->input, 0, $maxBytes);
            $this->input = substr($this->input, strlen($data));
            $this->consume(strlen($data));
            $this->prune();
            return $data;
        }
        if ($this->readError !== null) {
            throw new RuntimeException('QUIC receive direction was reset or connection was closed.', $this->readError);
        }
        return $this->canReceive() ? '' : null;
    }

    public function onReadable(?Closure $callback): void
    {
        $this->readable = $callback;
        if ($callback !== null && ($this->input !== '' || ! $this->canReceive())) {
            $callback($this);
        }
    }

    public function onWritable(?Closure $callback): void
    {
        $this->writable = $callback;
        $this->writableNotified = false;
        $this->notifyWritable();
    }

    /** @internal ACK завершил предыдущий блок. */
    public function writableAgain(): void
    {
        $this->writableNotified = false;
    }

    /** @internal Уведомление только на переходе к доступной ёмкости. */
    public function notifyWritable(): void
    {
        if ($this->writable === null || $this->getWritableBytes() === 0) {
            $this->writableNotified = false;
            return;
        }
        if (!$this->writableNotified) {
            $this->writableNotified = true;
            ($this->writable)($this);
        }
    }

    public function finish(): void
    {
        $this->requireSend();
        $this->connection->engine()->finishStream($this->connection->getId(), $this->id);
        $this->sendFinished = true;
        $this->writable = null;
        $this->connection->engine()->changed();
    }

    public function reset(int $applicationErrorCode = 0): void
    {
        $this->requireSend();
        $this->connection->engine()->resetStream($this->connection->getId(), $this->id, $applicationErrorCode);
        $this->sendFinished = true;
        $this->writable = null;
        $this->connection->engine()->changed();
    }

    public function stopReceiving(int $applicationErrorCode = 0): void
    {
        if (!StreamId::allowsReceive($this->id, $this->connection->isServer())) {
            throw new LogicException('QUIC stream does not permit reading.');
        }
        if ($this->receiveStopped) {
            return;
        }
        if ($this->canReceive()) {
            $this->connection->engine()->stopReceiving($this->connection->getId(), $this->id, $applicationErrorCode);
        }
        $this->receiveStopped = true;
        $bytes = strlen($this->input);
        $this->input = '';
        $this->consume($bytes);
        $this->prune();
        $this->connection->engine()->changed();
    }

    /** @internal */
    public function receiveData(string $data, int $offset, bool $fin): void
    {
        if ($offset !== $this->received) {
            throw new LogicException('Unexpected QUIC stream receive offset.');
        }
        $this->received += strlen($data);
        if ($this->receiveStopped) {
            $this->consume(strlen($data));
            return;
        }
        $this->input .= $data;
        $this->receiveFinished = $fin;
        if ($this->readable !== null) {
            ($this->readable)($this);
        }
    }

    /** @internal */
    public function peerReset(int $errorCode): void
    {
        if ($this->receiveStopped || $this->receiveFinished) {
            return;
        }
        $this->readError = $errorCode;
        if ($this->readable !== null) {
            ($this->readable)($this);
        }
    }

    /** @internal Не отбрасываем уже полученные байты при native stream_close. */
    public function transportClosed(bool $connectionClosed, ?int $errorCode = null): void
    {
        $notify = !$this->transportClosed && $this->canReceive();
        $this->transportClosed = true;
        $this->writable = null;
        if (StreamId::allowsReceive($this->id, $this->connection->isServer()) && !$this->receiveFinished && !$this->receiveStopped
            && $this->readError === null && ($connectionClosed || $errorCode !== null)) {
            $this->readError = $errorCode ?? 0;
            $notify = true;
        }
        $this->prune();
        if ($notify && $this->readable !== null) {
            ($this->readable)($this);
        }
    }

    private function consume(int $bytes): void
    {
        if ($bytes > 0 && !$this->connection->isClosed()) {
            $this->connection->engine()->consumeStream($this->connection->getId(), $this->id, $bytes);
            $this->connection->engine()->changed();
        }
    }

    private function prune(): void
    {
        if ($this->transportClosed && $this->input === '') {
            $this->connection->forget($this);
        }
    }

    private function requireSend(): void
    {
        if (!$this->canSend()) {
            throw new LogicException('QUIC send direction is unavailable.');
        }
    }
}
