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

use InvalidArgumentException;
use OverflowException;

/**
 * Идентификатор QUIC-потока по RFC 9000: 62 бита.
 * Младший бит задаёт инициатора, следующий — направление потока.
 */
final class StreamId
{
    public const MAX_ID = 4611686018427387903;
    public const MAX_ORDINAL = 1152921504606846975;

    public static function compose(int $ordinal, bool $initiatedByServer, bool $bidirectional): int
    {
        if ($ordinal < 0 || $ordinal > self::MAX_ORDINAL || PHP_INT_SIZE < 8) {
            throw new InvalidArgumentException('QUIC stream ordinal is out of range.');
        }
        return ($ordinal << 2) | ($initiatedByServer ? 1 : 0) | ($bidirectional ? 0 : 2);
    }

    public static function validate(int $id): void
    {
        if ($id < 0 || $id > self::MAX_ID || PHP_INT_SIZE < 8) {
            throw new InvalidArgumentException('QUIC stream ID is out of range.');
        }
    }

    public static function ordinal(int $id): int
    {
        self::validate($id);
        return $id >> 2;
    }

    public static function initiatedByServer(int $id): bool
    {
        self::validate($id);
        return ($id & 1) !== 0;
    }

    public static function isBidirectional(int $id): bool
    {
        self::validate($id);
        return ($id & 2) === 0;
    }

    public static function isLocallyInitiated(int $id, bool $localIsServer): bool
    {
        return self::initiatedByServer($id) === $localIsServer;
    }

    /** Проверяет направление по идентификатору, независимо от FIN/RESET. */
    public static function allowsSend(int $id, bool $localIsServer): bool
    {
        return self::isBidirectional($id) || self::isLocallyInitiated($id, $localIsServer);
    }

    public static function allowsReceive(int $id, bool $localIsServer): bool
    {
        return self::isBidirectional($id) || !self::isLocallyInitiated($id, $localIsServer);
    }

    public static function next(int $id): int
    {
        self::validate($id);
        if ($id > self::MAX_ID - 4) {
            throw new OverflowException('QUIC stream ID space exhausted.');
        }
        return $id + 4;
    }
}
