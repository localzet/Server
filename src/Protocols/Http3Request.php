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

final class Http3Request
{
    /** Create a request from one completely framed HTTP/3 stream. */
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

    /** Send a complete response for this request stream. */
    public function respond(int $status, array $headers = [], string $body = ''): bool
    {
        return $this->connection->send(new Http3Response($this->streamId, $status, $headers, $body)) ?? false;
    }
}
