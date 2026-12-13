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
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Protocols\HttpResponseStreamInterface;
use RuntimeException;

/** HTTP/1 response body writer with bounded TCP queue and chunked framing. */
final class Http1ResponseStream implements HttpResponseStreamInterface
{
    private const MAX_WRITE_BYTES = 64 * 1024;

    private ?Closure $writable = null;
    private mixed $previousDrain = null;
    private ?Closure $drainWrapper = null;
    private bool $awaitingDrain = false;
    private bool $complete = false;
    private bool $cancelled = false;
    private bool $chunked = false;
    private bool $bodyless = false;
    private bool $shouldClose = false;
    private ?int $expectedLength = null;
    private int $written = 0;

    /** @param array<string,string|list<string>> $headers */
    public function __construct(
        private readonly TcpConnection $connection,
        private readonly Request $request,
        int $status,
        array $headers,
    ) {
        if ($status < 200 || $status > 599) {
            throw new \InvalidArgumentException('A streaming response requires a final HTTP status.');
        }

        if ($connection->headers !== []) {
            $headers = [...$headers, ...$connection->headers];
            $connection->headers = [];
        }
        $altSvc = $connection->server?->getHttp3AltSvcHeader();
        if ($altSvc !== null && !$this->containsHeader($headers, 'alt-svc')) {
            $headers['alt-svc'] = $altSvc;
        }

        $response = new Response($status, $headers, '');
        $response->withProtocolVersion($request->getProtocolVersion());
        $requestClose = (bool)($connection->context->httpShouldCloseAfterResponse ?? false);
        $responseConnection = strtolower(implode(',', (array)($response->getHeader('Connection') ?? '')));
        $this->shouldClose = $requestClose || in_array('close', array_map('trim', explode(',', $responseConnection)), true);
        if ($this->shouldClose) {
            $response->withHeader('Connection', 'close');
        } elseif ($request->getProtocolVersion() === '1.0' && $response->getHeader('Connection') === null) {
            $response->withHeader('Connection', 'keep-alive');
        }
        $this->bodyless = $request->getMethod() === 'HEAD'
            || ($status >= 100 && $status < 200)
            || in_array($status, [204, 205, 304], true);

        $contentLength = $response->getHeader('Content-Length');
        $transferEncoding = $response->getHeader('Transfer-Encoding');
        if ($contentLength !== null && $transferEncoding !== null) {
            throw new \InvalidArgumentException('Content-Length and Transfer-Encoding cannot be combined.');
        }

        if ($contentLength !== null) {
            $values = (array)$contentLength;
            if (count($values) !== 1 || !ctype_digit((string)$values[0])) {
                throw new \InvalidArgumentException('Streaming Content-Length must be one non-negative integer.');
            }
            $this->expectedLength = (int)$values[0];
        } elseif ($transferEncoding !== null) {
            $values = array_map('trim', explode(',', strtolower(implode(',', (array)$transferEncoding))));
            if ($values !== ['chunked']) {
                throw new \InvalidArgumentException('HTTP/1 streaming supports only chunked Transfer-Encoding.');
            }
            $this->chunked = true;
        } elseif (!$this->bodyless) {
            if ($request->getProtocolVersion() === '1.0') {
                $this->shouldClose = true;
                $response->withHeader('Connection', 'close');
            } else {
                $response->withChunkedTransfer();
                $this->chunked = true;
            }
        }

        if ($this->bodyless) {
            $response->withoutHeader('Transfer-Encoding');
            $this->expectedLength = null;
            if ($status === 204 || $status === 205) {
                $response->withoutHeader('Content-Length');
                $this->expectedLength = 0;
            }
            if ($request->getMethod() === 'HEAD') {
                $response->withoutBody(false);
            }
            $this->chunked = false;
        }

        if ($request->getProtocolVersion() === '1.0' && $this->chunked) {
            throw new \InvalidArgumentException('Chunked HTTP response framing requires HTTP/1.1.');
        }

        if ($this->chunked && $response->getHeader('Transfer-Encoding') === null) {
            $response->withChunkedTransfer();
        }

        $this->attachDrainCallback();
        $result = $connection->send((string)$response, true);
        if ($result === false) {
            $this->detachDrainCallback();
            throw new RuntimeException('Unable to queue HTTP streaming response headers.');
        }
        $this->awaitingDrain = $result === null || $connection->getSendBufferQueueSize() > 0;
        unset($connection->context->httpRequestVersion, $connection->context->httpShouldCloseAfterResponse);
    }

    public function write(string $data): int
    {
        if ($this->complete || $this->cancelled) {
            throw new LogicException('HTTP response stream is already terminal.');
        }
        if ($data === '') {
            return 0;
        }
        if ($this->bodyless) {
            throw new LogicException('This HTTP response does not allow a body.');
        }
        if ($this->expectedLength !== null && $this->written + strlen($data) > $this->expectedLength) {
            throw new LogicException('HTTP response body exceeds its declared Content-Length.');
        }
        if ($this->awaitingDrain || $this->connection->getSendBufferQueueSize() > 0) {
            $this->awaitingDrain = true;
            return 0;
        }

        $available = $this->connection->maxSendBufferSize - $this->connection->getSendBufferQueueSize();
        $overhead = $this->chunked ? 32 : 0;
        $limit = min(self::MAX_WRITE_BYTES, max(0, $available - $overhead), strlen($data));
        if ($this->expectedLength !== null) {
            $limit = min($limit, max(0, $this->expectedLength - $this->written));
        }
        if ($limit === 0) {
            $this->awaitingDrain = true;
            return 0;
        }

        $chunk = substr($data, 0, $limit);
        $wire = $this->chunked ? dechex(strlen($chunk)) . "\r\n" . $chunk . "\r\n" : $chunk;
        $result = $this->connection->send($wire, true);
        if ($result === false) {
            $this->cancel();
            return 0;
        }

        $this->written += $limit;
        $this->awaitingDrain = $result === null;
        return $limit;
    }

    public function onWritable(?Closure $callback): void
    {
        $this->writable = $callback;
        if ($callback !== null && !$this->awaitingDrain && $this->connection->getSendBufferQueueSize() === 0) {
            $callback($this);
        }
    }

    public function finish(array $trailers = []): bool
    {
        if ($this->complete || $this->cancelled) {
            return false;
        }
        if ($trailers !== []) {
            if (!$this->chunked) {
                throw new LogicException('HTTP/1 trailers require a chunked response.');
            }
            $trailers = $this->validateTrailers($trailers);
        }
        if ($this->expectedLength !== null && $this->written !== $this->expectedLength) {
            $this->connection->destroy();
            $this->cancelled = true;
            $this->detachDrainCallback();
            return false;
        }

        if ($this->chunked) {
            $terminator = "0\r\n";
            foreach ($trailers as $name => $value) {
                foreach ((array)$value as $item) {
                    $terminator .= $name . ': ' . $item . "\r\n";
                }
            }
            $terminator .= "\r\n";
            if ($this->connection->getSendBufferQueueSize() > 0
                && $this->connection->maxSendBufferSize - $this->connection->getSendBufferQueueSize() < strlen($terminator)) {
                $this->awaitingDrain = true;
                return false;
            }
            if ($this->connection->send($terminator, true) === false) {
                $this->cancel();
                return false;
            }
        }

        $this->complete = true;
        $this->detachDrainCallback();
        if ($this->shouldClose) {
            $this->connection->close(null, true);
        }
        \localzet\Server\Protocols\Http::streamResponseFinished($this->connection, $this->shouldClose);
        return true;
    }

    public function cancel(): void
    {
        if ($this->complete || $this->cancelled) {
            return;
        }
        $this->cancelled = true;
        $this->detachDrainCallback();
        $this->connection->destroy();
    }

    public function isComplete(): bool
    {
        return $this->complete || $this->cancelled;
    }

    private function attachDrainCallback(): void
    {
        $this->previousDrain = $this->connection->onBufferDrain;
        $this->drainWrapper = function (TcpConnection $connection): void {
            try {
                if ($this->previousDrain !== null) {
                    ($this->previousDrain)($connection);
                }
            } finally {
                $this->awaitingDrain = false;
                if (!$this->complete && !$this->cancelled && $this->writable !== null) {
                    ($this->writable)($this);
                }
            }
        };
        $this->connection->onBufferDrain = $this->drainWrapper;
    }

    private function detachDrainCallback(): void
    {
        if ($this->drainWrapper !== null && $this->connection->onBufferDrain === $this->drainWrapper) {
            $this->connection->onBufferDrain = $this->previousDrain;
        }
        $this->drainWrapper = null;
        $this->previousDrain = null;
        $this->writable = null;
    }

    /** @param array<string,string|list<string>> $headers */
    private function containsHeader(array $headers, string $name): bool
    {
        foreach (array_keys($headers) as $header) {
            if (strcasecmp((string)$header, $name) === 0) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,string|list<string>> $trailers
     *  @return array<string,string|list<string>>
     */
    private function validateTrailers(array $trailers): array
    {
        foreach ($trailers as $name => $value) {
            if (!preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/D", (string)$name)
                || in_array(strtolower((string)$name), [
                    'content-length', 'transfer-encoding', 'host', 'connection', 'trailer', 'upgrade', 'te', 'expect',
                ], true)) {
                throw new \InvalidArgumentException('Invalid HTTP/1 response trailer field.');
            }
            foreach ((array)$value as $item) {
                if (!is_string($item) || preg_match('/[\r\n\0]/', $item)) {
                    throw new \InvalidArgumentException('Invalid HTTP/1 response trailer value.');
                }
            }
        }
        return $trailers;
    }
}
