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

use LogicException;
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Protocols\HttpBodyStreamInterface;
use localzet\Server\Protocols\HttpResponseStreamInterface;
use localzet\Server\Protocols\HttpStreamRequestInterface;

/** HTTP/1 request exposed as soon as its complete header section is available. */
final class Http1StreamRequest implements HttpStreamRequestInterface
{
    private ?HttpResponseStreamInterface $response = null;

    public function __construct(
        private readonly TcpConnection $connection,
        private readonly Request $request,
        private readonly Http1BodyStream $bodyStream,
    ) {
    }

    public function getMethod(): string
    {
        return $this->request->getMethod();
    }

    public function getScheme(): string
    {
        return $this->request->getScheme();
    }

    public function getAuthority(): string
    {
        return $this->request->getAuthority();
    }

    public function getPath(): string
    {
        return $this->request->getPath();
    }

    public function getHeaders(): array
    {
        return $this->request->getHeaders();
    }

    public function getTrailers(): array
    {
        return $this->bodyStream->getTrailers();
    }

    public function getProtocolVersion(): string
    {
        return $this->request->getProtocolVersion();
    }

    public function getBodyStream(): HttpBodyStreamInterface
    {
        return $this->bodyStream;
    }

    public function respondStream(int $status, array $headers = []): HttpResponseStreamInterface
    {
        if ($this->response !== null) {
            throw new LogicException('An HTTP request can have only one response stream.');
        }
        $this->response = new Http1ResponseStream($this->connection, $this->request, $status, $headers);
        if (isset($this->connection->context->http1StreamState)) {
            $this->connection->context->http1StreamState['response'] = $this->response;
        }
        return $this->response;
    }
}
