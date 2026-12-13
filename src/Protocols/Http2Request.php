<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

namespace localzet\Server\Protocols;

use localzet\Server\Connection\TcpConnection;

final class Http2Request implements HttpRequestInterface, HttpStreamRequestInterface
{
    private readonly Http2BodyStream $bodyStream;

    /** @param \Closure(int):?string $reader @param \Closure():void|null $canceller */
    public static function createBodyStream(\Closure $reader, bool $complete, ?\Closure $canceller): Http2BodyStream
    {
        return new Http2BodyStream($reader, $complete, $canceller);
    }

    public function __construct(
        private readonly TcpConnection $connection,
        public readonly int $streamId,
        public readonly string $method,
        public readonly string $scheme,
        public readonly string $authority,
        public readonly string $path,
        public readonly array $headers,
        public array $trailers = [],
        public readonly string $body = '',
        ?Http2BodyStream $bodyStream = null,
    ) {
        $this->bodyStream = $bodyStream ?? Http2BodyStream::completed($body);
    }

    public function getMethod(): string
    {
        return $this->method;
    }
    public function getScheme(): string
    {
        return $this->scheme;
    }
    public function getAuthority(): string
    {
        return $this->authority;
    }
    public function getPath(): string
    {
        return $this->path;
    }
    public function getHeaders(): array
    {
        return $this->headers;
    }
    public function getTrailers(): array
    {
        return $this->trailers;
    }
    public function getBody(): string
    {
        return $this->body;
    }
    public function getProtocolVersion(): string
    {
        return '2';
    }
    public function getBodyStream(): HttpBodyStreamInterface
    {
        return $this->bodyStream;
    }
    public function respondStream(int $status, array $headers = []): HttpResponseStreamInterface
    {
        return Http2::respondStream($this->connection, $this->streamId, $status, $headers);
    }
    public function respond(int $status, array $headers = [], string $body = '', array $trailers = []): bool
    {
        return $this->connection->send(new Http2Response($this->streamId, $status, $headers, $body, $trailers)) ?? false;
    }

    /** @internal */
    public function nativeReadable(): void
    {
        $complete = Http2::isRequestBodyComplete($this->connection, $this->streamId);
        if ($complete) {
            $this->trailers = Http2::requestTrailers($this->connection, $this->streamId);
        }
        $this->bodyStream->nativeReadable($complete);
    }
    /** @internal */
    public function nativeClosed(int $errorCode): void
    {
        $this->bodyStream->nativeClosed($errorCode);
    }
}

/** @internal Pulls bytes directly from the bounded nghttp2 receive queue. */
final class Http2BodyStream implements HttpBodyStreamInterface
{
    private ?\Closure $readable = null;
    private bool $complete;
    private bool $cancelled = false;

    /** @param \Closure(int):?string $reader */
    /** @param \Closure():void|null $canceller */
    public function __construct(private readonly \Closure $reader, bool $complete = false, private readonly ?\Closure $canceller = null)
    {
        $this->complete = $complete;
    }

    public static function completed(string $body): self
    {
        $stream = new self(static fn (int $maxBytes): ?string => null, true);
        return $stream;
    }

    public function read(int $maxBytes): ?string
    {
        if ($maxBytes <= 0) {
            throw new \InvalidArgumentException('maxBytes must be positive.');
        }
        if ($this->cancelled) {
            return null;
        }
        $data = ($this->reader)($maxBytes);
        if ($data === null) {
            $this->complete = true;
        }
        return $data;
    }

    public function onReadable(?\Closure $callback): void
    {
        $this->readable = $callback;
        if ($callback !== null && $this->complete) {
            $callback($this);
        }
    }

    public function cancel(): void
    {
        // A peer reset already discarded the native stream and its body queue.
        if ($this->cancelled) {
            return;
        }
        $this->cancelled = true;
        $this->complete = true;
        ($this->canceller)?->__invoke();
        $this->notify();
    }

    public function isComplete(): bool
    {
        return $this->complete;
    }
    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    /** @internal */
    public function nativeReadable(bool $complete): void
    {
        $this->complete = $this->complete || $complete;
        $this->notify();
    }
    /** @internal */
    public function nativeClosed(int $errorCode): void
    {
        $this->complete = true;
        $this->cancelled = $errorCode !== 0;
        $this->notify();
    }

    private function notify(): void
    {
        if ($this->readable !== null) {
            ($this->readable)($this);
        }
    }
}

/** @internal */
final class Http2ResponseStream implements HttpResponseStreamInterface
{
    private bool $finishing = false;
    private bool $complete = false;
    private ?\Closure $writable = null;

    /** @param \Closure(string):int $writer @param \Closure(array):bool $finisher @param \Closure():void $canceller */
    public function __construct(
        private readonly \Closure $writer,
        private readonly \Closure $finisher,
        private readonly \Closure $canceller,
    ) {
    }

    public function write(string $data): int
    {
        if ($this->finishing || $this->complete) {
            return 0;
        }
        return ($this->writer)($data);
    }
    public function onWritable(?\Closure $callback): void
    {
        $this->writable = $callback;
    }
    public function finish(array $trailers = []): bool
    {
        if ($this->complete || $this->finishing) {
            return $this->finishing;
        }
        if (!(($this->finisher)($trailers))) {
            return false;
        }
        $this->finishing = true;
        return true;
    }
    public function cancel(): void
    {
        if ($this->complete) {
            return;
        }
        $this->complete = true;
        ($this->canceller)();
    }
    public function isComplete(): bool
    {
        return $this->complete;
    }
    /** @internal */
    public function nativeWritable(): void
    {
        if (!$this->finishing && !$this->complete && $this->writable !== null) {
            ($this->writable)($this);
        }
    }
    /** @internal */
    public function nativeClosed(int $errorCode): void
    {
        $this->complete = true;
    }
}
