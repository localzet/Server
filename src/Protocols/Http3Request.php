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

use localzet\Server\Connection\Http3Connection;

final class Http3Request implements HttpRequestInterface
{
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
        public readonly array $trailers,
        public readonly string $body,
    ) {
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
