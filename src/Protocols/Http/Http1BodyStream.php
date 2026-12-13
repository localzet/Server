<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

namespace localzet\Server\Protocols\Http;

use Closure;
use LogicException;
use localzet\Server\Protocols\HttpBodyStreamInterface;
use Throwable;

/** Ограниченная очередь тела HTTP/1; транспорт приостанавливается на high-water mark. */
final class Http1BodyStream implements HttpBodyStreamInterface
{
    public const MAX_BUFFER_BYTES = 262_144;
    public const RESUME_BUFFER_BYTES = 131_072;

    private string $buffer = '';
    private int $offset = 0;
    private bool $complete = false;
    private bool $cancelled = false;
    private array $trailers = [];
    private ?Throwable $error = null;
    private ?Closure $readable = null;

    /** @param Closure():void $onSpace */
    public function __construct(
        private readonly Closure $onSpace,
        private readonly Closure $onCancel,
    ) {
    }

    public function read(int $maxBytes): ?string
    {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException('Read size must be positive.');
        }

        $available = strlen($this->buffer) - $this->offset;
        if ($available > 0) {
            $length = min($maxBytes, $available);
            $data = substr($this->buffer, $this->offset, $length);
            $this->offset += $length;
            if ($this->offset === strlen($this->buffer)) {
                $this->buffer = '';
                $this->offset = 0;
            } elseif ($this->offset >= self::RESUME_BUFFER_BYTES) {
                $this->buffer = (string)substr($this->buffer, $this->offset);
                $this->offset = 0;
            }
            if ($this->getBufferedBytes() <= self::RESUME_BUFFER_BYTES) {
                ($this->onSpace)();
            }
            return $data;
        }

        if ($this->error !== null) {
            throw $this->error;
        }
        return $this->complete ? null : '';
    }

    public function onReadable(?Closure $callback): void
    {
        $this->readable = $callback;
        if ($callback !== null && ($this->getBufferedBytes() > 0 || $this->complete || $this->error !== null)) {
            $callback($this);
        }
    }

    public function cancel(): void
    {
        if ($this->cancelled || $this->complete) {
            return;
        }
        $this->cancelled = true;
        $this->complete = true;
        $this->buffer = '';
        $this->offset = 0;
        ($this->onCancel)();
        ($this->readable)?->__invoke($this);
    }

    public function isComplete(): bool
    {
        return $this->complete && $this->getBufferedBytes() === 0;
    }

    public function getTrailers(): array
    {
        return $this->trailers;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    public function getAvailableBytes(): int
    {
        return max(0, self::MAX_BUFFER_BYTES - $this->getBufferedBytes());
    }

    public function getBufferedBytes(): int
    {
        return strlen($this->buffer) - $this->offset;
    }

    public function append(string $data): void
    {
        if ($this->complete || $this->cancelled || $data === '') {
            if ($data !== '' && $this->complete) {
                throw new LogicException('HTTP request body is already complete.');
            }
            return;
        }
        if (strlen($data) > $this->getAvailableBytes()) {
            throw new LogicException('HTTP request body buffer limit exceeded.');
        }
        $this->buffer .= $data;
        ($this->readable)?->__invoke($this);
    }

    /** @param array<string,string> $trailers */
    public function finish(array $trailers = []): void
    {
        if ($this->complete) {
            return;
        }
        $this->trailers = $trailers;
        $this->complete = true;
        ($this->readable)?->__invoke($this);
    }

    public function fail(Throwable $error): void
    {
        if ($this->complete || $this->error !== null) {
            return;
        }
        $this->error = $error;
        $this->complete = true;
        $this->buffer = '';
        $this->offset = 0;
        ($this->readable)?->__invoke($this);
    }
}
