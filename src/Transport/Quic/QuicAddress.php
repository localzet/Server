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

/** Числовой UDP endpoint; IPv6 link-local хранит scope отдельно от IP. */
final class QuicAddress
{
    private function __construct(
        public readonly string $ip,
        public readonly int $port,
        public readonly int $scopeId,
        public readonly string $packed,
    ) {
    }

    public static function parse(string $address): self
    {
        if (!preg_match('/^(?:\[([0-9a-fA-F:.]+)(?:%([1-9][0-9]{0,9}))?\]|([0-9.]+)):([0-9]{1,5})$/D', $address, $parts)) {
            throw new InvalidArgumentException('Invalid numeric QUIC address.');
        }
        $host = $parts[1] !== '' ? $parts[1] : $parts[3];
        if (strlen($parts[2]) === 10 && strcmp($parts[2], '2147483647') > 0) {
            throw new InvalidArgumentException('QUIC scope ID exceeds INT_MAX.');
        }
        $scope = $parts[2] === '' ? 0 : (int)$parts[2];
        $port = (int)$parts[4];
        $packed = inet_pton($host);
        if ($packed === false || (strlen($packed) === 16) !== ($parts[1] !== '')) {
            throw new InvalidArgumentException('Invalid QUIC address family.');
        }
        return self::fromPacked($packed, $port, $scope);
    }

    public static function fromPacked(string $packed, int $port, int $scopeId = 0): self
    {
        $length = strlen($packed);
        if (($length !== 4 && $length !== 16) || $port < 1 || $port > 65535
            || $scopeId < 0 || $scopeId > 2147483647) {
            throw new InvalidArgumentException('Invalid QUIC address fields.');
        }
        $linkLocal = $length === 16 && ord($packed[0]) === 0xfe && (ord($packed[1]) & 0xc0) === 0x80;
        if ($linkLocal !== ($scopeId !== 0)) {
            throw new InvalidArgumentException('QUIC scope ID is required only for IPv6 link-local.');
        }
        $ip = inet_ntop($packed);
        if ($ip === false) {
            throw new InvalidArgumentException('Invalid QUIC packed IP.');
        }
        return new self($ip, $port, $scopeId, $packed);
    }

    public function family(): int
    {
        return strlen($this->packed) === 4 ? 4 : 6;
    }

    public function __toString(): string
    {
        return $this->family() === 4 ? $this->ip . ':' . $this->port
            : '[' . $this->ip . ($this->scopeId ? '%' . $this->scopeId : '') . ']:' . $this->port;
    }
}
