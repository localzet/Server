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
use RuntimeException;
use UnexpectedValueException;

/**
 * Закрытый канал AF_UNIX/SOCK_DGRAM между broker и worker.
 * Один frame соответствует одной UDP датаграмме; при перегрузке не накапливаем
 * дополнительную очередь в PHP. Владение descriptor остаётся у supervisor.
 *
 * @internal
 */
final class QuicIpcChannel
{
    private const MAX_PAYLOAD = 65535;
    private const HEADER_BYTES = 23; // v1: magic/version, family, port, length, IP
    private const HEADER_BYTES_V2 = 42; // v2: v1 + family/port/IP локального адреса

    /** @param resource $socket */
    public function __construct(private $socket)
    {
        if (!is_resource($socket) || !stream_set_blocking($socket, false)) {
            throw new InvalidArgumentException('Invalid QUIC IPC socket.');
        }
    }

    /** @return array{resource,resource} */
    public static function pair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('Unable to create QUIC IPC socket pair.');
        }
        return $pair;
    }

    /** @return resource */
    public function socket()
    {
        return $this->socket;
    }

    /** Бинарный адрес: family, port, 16 байт IP с нулевым padding для IPv4. */
    private static function encodeAddress(string $address): string
    {
        if (!preg_match('/^(?:\[([0-9a-fA-F:.]+)\]|([0-9.]+)):([0-9]{1,5})$/D', $address, $parts)) {
            throw new InvalidArgumentException('Invalid QUIC IPC address.');
        }
        $host = $parts[1] !== '' ? $parts[1] : $parts[2];
        $ip = filter_var($host, FILTER_VALIDATE_IP) !== false ? inet_pton($host) : false;
        $port = (int)$parts[3];
        if ($ip === false || $port < 1 || $port > 65535 || (strlen($ip) === 16) !== ($parts[1] !== '')) {
            throw new InvalidArgumentException('Invalid QUIC IPC address.');
        }
        return pack('Cn', strlen($ip) === 4 ? 4 : 6, $port) . str_pad($ip, 16, "\0");
    }

    private static function decodeAddress(string $bytes): string
    {
        $header = unpack('Cfamily/nport', substr($bytes, 0, 3));
        if (strlen($bytes) !== 19 || $header === false || !in_array($header['family'], [4, 6], true)
            || $header['port'] === 0 || ($header['family'] === 4 && substr($bytes, 7) !== str_repeat("\0", 12))) {
            throw new UnexpectedValueException('Invalid QUIC IPC address.');
        }
        $ip = inet_ntop(substr($bytes, 3, $header['family'] === 4 ? 4 : 16));
        if ($ip === false) {
            throw new UnexpectedValueException('Invalid QUIC IPC IP address.');
        }
        return ($header['family'] === 6 ? '[' . $ip . ']' : $ip) . ':' . $header['port'];
    }

    public static function encode(string $address, string $datagram, ?string $localAddress = null): string
    {
        if (strlen($datagram) > self::MAX_PAYLOAD) {
            throw new InvalidArgumentException('Invalid QUIC IPC packet.');
        }
        $peer = self::encodeAddress($address);
        // v1 не меняем: старые worker-ы могут пережить exec master-а.
        $header = substr($peer, 0, 3) . pack('n', strlen($datagram)) . substr($peer, 3);
        if ($localAddress === null) {
            return "Q\x01" . $header . $datagram;
        }
        $local = self::encodeAddress($localAddress);
        if ($local[0] !== $peer[0]) {
            throw new InvalidArgumentException('QUIC IPC path address families differ.');
        }
        return "Q\x02" . $header . $local . $datagram;
    }

    /** @return array{address:string,datagram:string,local_address?:string} */
    public static function decode(string $frame): array
    {
        $length = strlen($frame);
        $version = substr($frame, 0, 2);
        $headerBytes = $version === "Q\x02" ? self::HEADER_BYTES_V2 : self::HEADER_BYTES;
        if ($length < $headerBytes || $length > $headerBytes + self::MAX_PAYLOAD
            || ($version !== "Q\x01" && $version !== "Q\x02")) {
            throw new UnexpectedValueException('Invalid QUIC IPC frame header.');
        }
        $size = unpack('nlength', substr($frame, 5, 2));
        if ($size === false || $length !== $headerBytes + $size['length']) {
            throw new UnexpectedValueException('Invalid QUIC IPC frame length.');
        }
        $packet = [
            'address' => self::decodeAddress(substr($frame, 2, 3) . substr($frame, 7, 16)),
            'datagram' => substr($frame, $headerBytes),
        ];
        if ($version === "Q\x02") {
            if ($frame[2] !== $frame[self::HEADER_BYTES]) {
                throw new UnexpectedValueException('QUIC IPC path address families differ.');
            }
            $packet['local_address'] = self::decodeAddress(substr($frame, self::HEADER_BYTES, 19));
        }
        return $packet;
    }

    /** false — пакет не принят IPC (перегрузка или закрытый peer). */
    public function send(string $address, string $datagram, ?string $localAddress = null): bool
    {
        $frame = self::encode($address, $datagram, $localAddress);
        $written = @stream_socket_sendto($this->socket, $frame);
        // stream_socket_sendto возвращает signed результат transport sendto:
        // -1 при EAGAIN, false при ошибке API. Непустой frame исключает успешный 0.
        if ($written === false || $written <= 0) {
            return false;
        }
        if ($written !== strlen($frame)) {
            throw new RuntimeException('Partial QUIC IPC datagram write.');
        }
        return true;
    }

    /** @return array{address:string,datagram:string,local_address?:string}|null */
    public function receive(): ?array
    {
        // Дополнительный байт позволяет обнаружить oversized/truncated frame.
        $frame = @stream_socket_recvfrom($this->socket, self::HEADER_BYTES_V2 + self::MAX_PAYLOAD + 1);
        return $frame === false ? null : self::decode($frame);
    }
}
