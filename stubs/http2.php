<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

namespace Localzet\Server\Native;

/** @phpstan-type Http2Request array{stream_id: int, method: string, scheme: string, authority: string, path: string, headers: array<string, list<string>>, trailers: array<string, list<string>>, body: string} */
final class Http2Session
{
    /** @param array<string, int> $limits */
    public function __construct(array $limits = [])
    {
    }

    /** @return list<array{stream_id: int, method: string, scheme: string, authority: string, path: string, headers: array<string, list<string>>, trailers: array<string, list<string>>, body: string}> */
    public function receive(string $bytes): array
    {
    }

    /** @param array<string, string|list<string>> $headers */
    public function submitResponse(int $streamId, int $status, array $headers = [], string $body = '', array $trailers = []): void
    {
    }

    public function drain(int $maxBytes = 65536): string
    {
    }

    public function isClosed(): bool
    {
    }

    public function hasPendingResponses(): bool
    {
    }
}
