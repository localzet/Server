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

/** Итоговый ответ HTTP/3; при потоковом приёме body пуст, bodyBytes содержит десятичный размер. */
final class Http3ClientResponse
{
    /**
     * @param array<string,list<string>> $headers
     * @param array<string,list<string>> $trailers
     */
    public function __construct(
        public readonly int $streamId,
        public readonly int $status,
        public readonly array $headers,
        public readonly array $trailers,
        public readonly string $body,
        public readonly ?string $bodyBytes = null,
    ) {
    }
}
