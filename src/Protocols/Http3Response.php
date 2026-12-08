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

final class Http3Response
{
    /**
     * Create a buffered response payload for an HTTP/3 stream.
     *
     * @param int $streamId HTTP/3 stream identifier.
     * @param int $status HTTP response status.
     * @param array<string,string|list<string>> $headers Response headers.
     * @param string $body Fully buffered response body.
     * @return void
     */
    public function __construct(
        public readonly int $streamId,
        public readonly int $status,
        public readonly array $headers = [],
        public readonly string $body = '',
    ) {
    }
}
