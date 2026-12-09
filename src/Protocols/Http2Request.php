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

final class Http2Request implements HttpRequestInterface
{
    public function __construct(
        private readonly TcpConnection $connection,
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
        return '2';
    }

    public function respond(int $status, array $headers = [], string $body = '', array $trailers = []): bool
    {
        return $this->connection->send(new Http2Response($this->streamId, $status, $headers, $body, $trailers)) ?? false;
    }
}
