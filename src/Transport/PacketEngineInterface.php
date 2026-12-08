<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

namespace localzet\Server\Transport;

/**
 * Пакетный транспортный движок: приём датаграмм, исходящие пакеты и таймеры.
 * Прикладные события и управление потоками определяются отдельно.
 */
interface PacketEngineInterface
{
    public function receive(string $datagram, string $remoteAddress, string $localAddress): void;

    /** @return list<array{address:string,datagram:string,local_address?:string}> */
    public function drainOutput(): array;

    /** Задержка до ближайшего транспортного deadline в секундах. */
    public function nextTimeout(): ?float;

    public function handleTimeout(): void;
}
