<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 *
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 *
 *              This program is free software: you can redistribute it and/or modify
 *              it under the terms of the GNU Affero General Public License as published
 *              by the Free Software Foundation, either version 3 of the License, or
 *              (at your option) any later version.
 *
 *              This program is distributed in the hope that it will be useful,
 *              but WITHOUT ANY WARRANTY; without even the implied warranty of
 *              MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 *              GNU Affero General Public License for more details.
 *
 *              You should have received a copy of the GNU Affero General Public License
 *              along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 *              For any questions, please contact <creator@localzet.com>
 */

namespace localzet\Server\Transport\Quic;

use Localzet\Server\Native\QuicEndpoint;
use RuntimeException;

/** Проверка доступности опциональной Linux UDP PMTU policy. @internal */
final class QuicUdpSocket
{
    public static function requireErrorQueueSupport(): void
    {
        self::requireSupport();
        if (!method_exists(QuicEndpoint::class, 'configureUdpErrorQueue')
            || !method_exists(QuicEndpoint::class, 'pollUdpErrors')
            || !method_exists(QuicEndpoint::class, 'receiveUdpPacket')) {
            throw new RuntimeException('QUIC udp_error_queue requires a compatible native extension.');
        }
    }

    public static function requireSupport(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || !method_exists(QuicEndpoint::class, 'configurePmtuSocket')
            || !method_exists(QuicEndpoint::class, 'sendUdpPacket')) {
            throw new RuntimeException('QUIC pmtu_socket requires Linux and a compatible native extension.');
        }
    }
}
