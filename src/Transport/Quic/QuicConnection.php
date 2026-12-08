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
use localzet\Server\Transport\MultiplexedConnectionInterface;
use LogicException;
use Throwable;

/** Одно установленное QUIC-соединение с явно заданной ролью локального узла. */
final class QuicConnection implements MultiplexedConnectionInterface
{
    /** @var array<int,QuicStream> */
    private array $streams = [];
    private bool $closed = false;
    /** @var (Closure(QuicStream):void)|null */
    public ?Closure $onStream = null;
    /** @var (Closure(QuicConnection,string):void)|null */
    public ?Closure $onDatagram = null;
    /** @var (Closure(QuicConnection,int,bool):void)|null ACK=true, оценка потери=false. */
    public ?Closure $onDatagramStatus = null;
    /** @var (Closure(QuicConnection,string):void)|null Старый проверенный адрес. */
    public ?Closure $onPathValidated = null;

    /** @internal Создаётся движком после handshake. */
    public function __construct(
        private readonly QuicStreamEngine $engine,
        private readonly int $id,
        private string $remoteAddress,
        private string $localAddress,
        private readonly bool $localIsServer = true,
    ) {
    }

    /** @internal Только после подтверждения native пути. */
    public function nativeLocalAddressChanged(string $address): void
    {
        $this->localAddress = $address;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function isServer(): bool
    {
        return $this->localIsServer;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** @internal */
    public function engine(): QuicStreamEngine
    {
        return $this->engine;
    }

    /** Ноль означает, что обмен DATAGRAM недоступен. */
    public function getPathMaxUdpPayloadSize(): int
    {
        return !$this->closed && $this->engine instanceof QuicPathEngine
            ? $this->engine->getPathMaxUdpPayloadSize($this->id) : 0;
    }

    public function getMaxDatagramSize(): int
    {
        return !$this->closed && $this->engine instanceof QuicDatagramEngine
            ? $this->engine->getMaxDatagramSize($this->id) : 0;
    }

    /** true — сообщение принято encoder-ом, а не доставлено peer-у. */
    public function sendDatagram(string $data): bool
    {
        if ($this->closed) {
            throw new LogicException('QUIC connection is closed.');
        }
        if (!$this->engine instanceof QuicDatagramEngine) {
            return false;
        }
        try {
            return $this->engine->sendDatagram($this->id, $data);
        } finally {
            // Даже false может означать, что encoder создал служебный пакет.
            $this->engine->changed();
        }
    }

    /** ID должен возрастать после каждого принятого сообщения. */
    public function sendTrackedDatagram(string $data, int $datagramId): bool
    {
        if ($this->closed) {
            throw new LogicException('QUIC connection is closed.');
        }
        if ($datagramId <= 0) {
            throw new \InvalidArgumentException('Tracked DATAGRAM ID must be positive.');
        }
        if (!$this->engine instanceof QuicDatagramFeedbackEngine) {
            throw new LogicException('QUIC DATAGRAM feedback is unavailable.');
        }
        try {
            return $this->engine->sendTrackedDatagram($this->id, $data, $datagramId);
        } finally {
            $this->engine->changed();
        }
    }

    public function openStream(bool $bidirectional = true): ?QuicStream
    {
        if ($this->closed) {
            throw new LogicException('QUIC connection is closed.');
        }
        $id = $this->engine->openStream($this->id, $bidirectional);
        if ($id === null) {
            return null;
        }
        return $this->streams[$id] = new QuicStream($this, $id);
    }

    public function getStream(int $streamId): ?QuicStream
    {
        return $this->streams[$streamId] ?? null;
    }

    public function getStreams(): iterable
    {
        return $this->streams;
    }

    public function close(): void
    {
        $this->abort();
    }

    public function abort(int $applicationErrorCode = 0): void
    {
        if ($this->closed) {
            return;
        }
        $this->engine->abortConnection($this->id, $applicationErrorCode);
        try {
            $this->nativeClosed();
        } finally {
            $this->engine->changed();
        }
    }

    /** @internal */
    public function nativeClosed(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->onDatagram = null;
        $this->onDatagramStatus = null;
        $this->onPathValidated = null;
        $streams = $this->streams;
        $this->streams = [];
        $error = null;
        foreach ($streams as $stream) {
            try {
                $stream->transportClosed(true);
            } catch (Throwable $streamError) {
                $error ??= $streamError;
            }
        }
        if ($error !== null) {
            throw $error;
        }
    }

    /** @internal */
    public function forget(QuicStream $stream): void
    {
        if (($this->streams[$stream->getId()] ?? null) === $stream) {
            unset($this->streams[$stream->getId()]);
        }
    }

    /** @internal @param array<string,mixed> $event */
    public function dispatch(array $event): void
    {
        if ($this->closed) {
            return;
        }
        if ($event['type'] === 'path_validated') {
            $previous = $this->remoteAddress;
            $this->remoteAddress = $event['remote_address'];
            if ($this->onPathValidated !== null) {
                ($this->onPathValidated)($this, $previous);
            }
            return;
        }
        if ($event['type'] === 'datagram') {
            if ($this->onDatagram !== null) {
                ($this->onDatagram)($this, $event['data']);
            }
            return;
        }
        if ($event['type'] === 'datagram_acknowledged' || $event['type'] === 'datagram_lost') {
            if ($this->onDatagramStatus !== null) {
                ($this->onDatagramStatus)($this, $event['datagram_id'], $event['type'] === 'datagram_acknowledged');
            }
            return;
        }
        $id = $event['stream_id'] ?? null;
        if (!is_int($id)) {
            return;
        }
        $stream = $this->streams[$id] ?? null;
        if ($stream === null && ($event['type'] === 'stream_data' || $event['type'] === 'stream_reset')
            && !StreamId::isLocallyInitiated($id, $this->localIsServer)) {
            $stream = $this->streams[$id] = new QuicStream($this, $id);
            if ($this->onStream !== null) {
                ($this->onStream)($stream);
            }
        }
        if ($stream === null || $this->closed) {
            return;
        }
        switch ($event['type']) {
            case 'stream_data':
                $stream->receiveData($event['data'], $event['offset'], $event['fin']);
                break;
            case 'stream_writable':
                $stream->writableAgain();
                break;
            case 'stream_reset':
                $stream->peerReset($event['error_code']);
                break;
            case 'stream_closed':
                $stream->transportClosed(false, $event['error_set'] ? $event['error_code'] : null);
                break;
        }
    }

    /** @internal */
    public function notifyWritable(): void
    {
        foreach ($this->streams as $stream) {
            $stream->notifyWritable();
        }
    }

    public function getRemoteAddress(): string
    {
        return $this->remoteAddress;
    }
    public function getLocalAddress(): string
    {
        return $this->localAddress;
    }
    public function getRemoteIp(): string
    {
        return self::ip($this->remoteAddress);
    }
    public function getLocalIp(): string
    {
        return self::ip($this->localAddress);
    }
    public function getRemotePort(): int
    {
        return (int)substr(strrchr($this->remoteAddress, ':') ?: ':0', 1);
    }
    public function getLocalPort(): int
    {
        return (int)substr(strrchr($this->localAddress, ':') ?: ':0', 1);
    }
    public function getRemoteScopeId(): int
    {
        return self::scope($this->remoteAddress);
    }

    public function getLocalScopeId(): int
    {
        return self::scope($this->localAddress);
    }

    public function isIpV4(): bool
    {
        return filter_var($this->getRemoteIp(), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }
    public function isIpV6(): bool
    {
        return filter_var($this->getRemoteIp(), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    private static function ip(string $address): string
    {
        $separator = strrpos($address, ':');
        $host = $separator === false ? $address : trim(substr($address, 0, $separator), '[]');
        return explode('%', $host, 2)[0];
    }

    private static function scope(string $address): int
    {
        if (!str_contains($address, '%')) {
            return 0;
        }
        return QuicAddress::parse($address)->scopeId;
    }
}
