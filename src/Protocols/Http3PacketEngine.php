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

use localzet\Server\Transport\PacketEngineInterface;
use Localzet\Server\Native\Http3Endpoint;

/** @internal Адаптирует существующий native ABI без изменений расширения. */
final class Http3PacketEngine implements PacketEngineInterface
{
    public function __construct(private readonly Http3Endpoint $endpoint)
    {
    }

    public function receive(string $datagram, string $remoteAddress, string $localAddress): void
    {
        $this->endpoint->receive($datagram, $remoteAddress, $localAddress);
    }

    public function drainOutput(): array
    {
        return $this->endpoint->drainOutput();
    }

    public function nextTimeout(): ?float
    {
        return $this->endpoint->nextTimeout();
    }

    public function handleTimeout(): void
    {
        $this->endpoint->handleTimeout();
    }
}
