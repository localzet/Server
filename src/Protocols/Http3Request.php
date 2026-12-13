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

use InvalidArgumentException;
use localzet\Server\Connection\Http3Connection;

final class Http3Request implements HttpRequestInterface, HttpStreamRequestInterface
{
    private readonly Http3BodyStream $bodyStream;

    /**
     * Create a request from one completely framed HTTP/3 stream.
     *
     * @param Http3Connection $connection Connection that received the request.
     * @param int $streamId HTTP/3 stream identifier.
     * @param string $method Request method.
     * @param string $scheme Request URI scheme.
     * @param string $authority Request authority value.
     * @param string $path Request path and query.
     * @param array<string,string|list<string>> $headers Request headers.
     * @param array<string,string|list<string>> $trailers Request trailers.
     * @param string $body Fully buffered request body.
     * @return void
     */
    public function __construct(
        private readonly Http3Connection $connection,
        public readonly int $streamId,
        public readonly string $method,
        public readonly string $scheme,
        public readonly string $authority,
        public readonly string $path,
        public readonly array $headers,
        public array $trailers,
        public readonly string $body,
        ?Http3BodyStream $bodyStream = null,
    ) {
        $this->bodyStream = $bodyStream ?? Http3BodyStream::completed($body);
    }

    /** @internal Load the stream implementation before the native event loop constructs it. */
    public static function createBodyStream(?\Closure $consume = null): Http3BodyStream
    {
        return new Http3BodyStream($consume);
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

    public function getBodyStream(): HttpBodyStreamInterface
    {
        return $this->bodyStream;
    }

    public function respondStream(int $status, array $headers = []): HttpResponseStreamInterface
    {
        return Http3::respondStream($this->connection, $this->streamId, $status, $headers);
    }

    /** @internal */
    public function nativeTrailers(array $trailers): void
    {
        $this->trailers = $trailers;
    }

    public function getProtocolVersion(): string
    {
        return '3';
    }

    /**
     * Send a complete response for this request stream.
     *
     * @param int $status HTTP response status.
     * @param array<string,string|list<string>> $headers Response headers.
     * @param string $body Fully buffered response body.
     * @return bool Whether the response was accepted.
     */
    public function respond(int $status, array $headers = [], string $body = ''): bool
    {
        return $this->connection->send(new Http3Response($this->streamId, $status, $headers, $body)) ?? false;
    }
}

/** @internal Bounded by native HTTP/3 receive credit until read or cancel. */
final class Http3BodyStream implements HttpBodyStreamInterface
{
    /** @var list<string> */
    private array $chunks = [];
    private int $queuedBytes = 0;
    private bool $complete = false;
    private bool $cancelled = false;
    private ?\Closure $readable = null;

    /** @param null|\Closure(int):void $consume */
    public function __construct(private readonly ?\Closure $consume = null)
    {
    }

    public static function completed(string $body): self
    {
        $stream = new self();
        if ($body !== '') {
            $stream->chunks[] = $body;
        }
        $stream->queuedBytes = strlen($body);
        $stream->complete = true;
        return $stream;
    }

    public function append(string $data): void
    {
        if ($this->complete || $this->cancelled || $data === '') {
            return;
        }
        $this->chunks[] = $data;
        $this->queuedBytes += strlen($data);
        $this->notify();
    }

    public function finish(): void
    {
        if ($this->complete || $this->cancelled) {
            return;
        }
        $this->complete = true;
        $this->notify();
    }

    public function read(int $maxBytes): ?string
    {
        if ($maxBytes <= 0) {
            throw new InvalidArgumentException('maxBytes must be positive.');
        }
        if ($this->queuedBytes === 0) {
            return $this->complete ? null : '';
        }
        $first = $this->chunks[0];
        $take = min($maxBytes, strlen($first));
        $data = substr($first, 0, $take);
        $this->queuedBytes -= $take;
        if ($take === strlen($first)) {
            array_shift($this->chunks);
        } else {
            $this->chunks[0] = substr($first, $take);
        }
        unset($first);
        if ($take > 0) {
            ($this->consume)?->__invoke($take);
        }
        return $data;
    }

    public function onReadable(?\Closure $callback): void
    {
        $this->readable = $callback;
        if ($callback !== null && ($this->queuedBytes > 0 || $this->complete)) {
            $this->notify();
        }
    }

    public function cancel(): void
    {
        if ($this->cancelled) {
            return;
        }
        $this->cancelled = true;
        $remaining = $this->queuedBytes;
        $this->chunks = [];
        $this->queuedBytes = 0;
        $this->complete = true;
        if ($remaining > 0) {
            ($this->consume)?->__invoke($remaining);
        }
        $this->notify();
    }

    /** @internal The transport is gone, so no further receive credit can be returned. */
    public function nativeClosed(): void
    {
        $this->cancelled = true;
        $this->chunks = [];
        $this->queuedBytes = 0;
        $this->complete = true;
        $this->notify();
    }

    public function isComplete(): bool
    {
        return $this->complete && $this->queuedBytes === 0;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    private function notify(): void
    {
        if ($this->readable !== null) {
            ($this->readable)($this);
        }
    }
}

/** @internal One HTTP/3 response uses a single bounded native DATA block at a time. */
final class Http3ResponseStream implements HttpResponseStreamInterface
{
    private bool $finishing = false;
    private bool $complete = false;
    private ?\Closure $writable = null;

    /** @param \Closure(string):int $write @param \Closure(array):bool $finish @param \Closure():void $cancel */
    public function __construct(
        private readonly \Closure $write,
        private readonly \Closure $finishCallback,
        private readonly \Closure $cancelCallback,
    ) {
    }

    public function write(string $data): int
    {
        if ($this->finishing || $this->complete) {
            return 0;
        }
        return ($this->write)($data);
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
        if (!(($this->finishCallback)($trailers))) {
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
        ($this->cancelCallback)();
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
    public function nativeClosed(): void
    {
        $this->complete = true;
    }
}
