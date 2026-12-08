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

use InvalidArgumentException;
use OverflowException;
use LogicException;
use SplQueue;

/**
 * Ограниченная FIFO-очередь исходящих датаграмм.
 *
 * Очередь не владеет сокетом и ничего не знает о QUIC или HTTP/3.
 * Пакет остаётся в очереди до подтверждения полной записи в UDP-сокет.
 * Добавление batch атомарно: при превышении лимита очередь не меняется.
 */
final class DatagramOutputQueue
{
    /** @var SplQueue<array{address:string,datagram:string,local_address?:string}> */
    private SplQueue $packets;
    private int $bytes = 0;

    public function __construct(private readonly int $maxBytes, private readonly int $maxPackets = 65536)
    {
        if ($maxBytes <= 0 || $maxPackets <= 0) {
            throw new InvalidArgumentException('Datagram queue limits must be positive.');
        }
        $this->packets = new SplQueue();
    }

    /** @param list<array{address:string,datagram:string,local_address?:string}> $batch */
    public function appendBatch(array $batch): void
    {
        if (count($batch) > $this->maxPackets - $this->packets->count()) {
            throw new OverflowException('Datagram output queue packet limit exceeded.');
        }
        $remaining = $this->maxBytes - $this->bytes;
        $batchBytes = 0;
        foreach ($batch as $packet) {
            if (!is_string($packet['address'] ?? null) || $packet['address'] === ''
                || !is_string($packet['datagram'] ?? null)
                || (array_key_exists('local_address', $packet) && (!is_string($packet['local_address']) || $packet['local_address'] === ''))) {
                throw new InvalidArgumentException('Invalid queued datagram.');
            }
            $length = strlen($packet['datagram']);
            if ($length > $remaining - $batchBytes) {
                throw new OverflowException('Datagram output queue byte limit exceeded.');
            }
            $batchBytes += $length;
        }
        foreach ($batch as $packet) {
            $this->packets->enqueue($packet);
        }
        $this->bytes += $batchBytes;
    }

    /** @return array{address:string,datagram:string,local_address?:string}|null */
    public function peek(): ?array
    {
        return $this->packets->isEmpty() ? null : $this->packets->bottom();
    }

    /**
     * Удаляет первый пакет только после успешной полной записи.
     * Пустые датаграммы имеют длину 0, но тоже занимают место в очереди.
     */
    public function acknowledge(int $written): void
    {
        $packet = $this->peek();
        if ($packet === null || $written !== strlen($packet['datagram'])) {
            throw new LogicException('A datagram must be acknowledged in full.');
        }
        $this->packets->dequeue();
        $this->bytes -= $written;
    }

    /** Удаляет пакет, который транспорт явно признал непригодным к отправке. */
    public function discard(): void
    {
        $packet = $this->peek();
        if ($packet === null) {
            throw new LogicException('Cannot discard an empty datagram queue.');
        }
        $this->packets->dequeue();
        $this->bytes -= strlen($packet['datagram']);
    }

    public function getByteCount(): int
    {
        return $this->bytes;
    }

    public function getPacketCount(): int
    {
        return $this->packets->count();
    }

    public function isEmpty(): bool
    {
        return $this->packets->isEmpty();
    }
}
