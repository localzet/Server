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

namespace localzet\Server\Runtime;

use localzet\Server\Events\EventInterface;
use RuntimeException;

/**
 * Операции над listening stream resources без владения состоянием supervisor-а.
 *
 * Server сохраняет дескрипторы для fork и hot upgrade; этот компонент отвечает
 * только за привязку, неблокирующий режим и снятие watchers перед закрытием.
 *
 * @internal
 */
final class ListenerSocket
{
    /** @param resource|null $context @return resource */
    public static function bind(string $uri, string $displayName, bool $datagram, $context, int $backlog, bool $reusePort)
    {
        $flags = STREAM_SERVER_BIND | ($datagram ? 0 : STREAM_SERVER_LISTEN);
        if (!is_resource($context)) {
            $context = stream_context_create(['socket' => ['backlog' => $backlog]]);
        }
        if ($reusePort) {
            stream_context_set_option($context, 'socket', 'so_reuseport', true);
        }
        $errno = 0;
        $error = '';
        $socket = @stream_socket_server($uri, $errno, $error, $flags, $context);
        if (!is_resource($socket)) {
            throw new RuntimeException("Unable to listen on {$displayName}: [{$errno}] {$error}");
        }
        stream_set_blocking($socket, false);
        return $socket;
    }

    /**
     * Привязывает UDP к фактическому адресу TCP listener-а, включая порт,
     * выбранный ОС при bind на :0. UDP не наследует TCP/TLS context.
     *
     * @param resource $tcp
     * @return resource
     */
    public static function bindCompanionUdp($tcp, string $displayName)
    {
        $address = stream_socket_get_name($tcp, false);
        if (!is_string($address) || $address === '') {
            throw new RuntimeException('Unable to determine the bound HTTPS address for the HTTP/3 socket.');
        }
        $errno = 0;
        $error = '';
        $socket = @stream_socket_server('udp://' . $address, $errno, $error, STREAM_SERVER_BIND, stream_context_create(['socket' => []]));
        if (!is_resource($socket)) {
            throw new RuntimeException("Unable to bind the HTTP/3 UDP socket for {$displayName}: [{$errno}] {$error}");
        }
        stream_set_blocking($socket, false);
        return $socket;
    }

    /** @param resource|null $socket */
    public static function pause($socket, ?EventInterface $loop): void
    {
        if (is_resource($socket)) {
            $loop?->offReadable($socket);
        }
    }

    /** @param resource|null $socket */
    public static function resume($socket, ?EventInterface $loop, callable $callback): void
    {
        if (is_resource($socket)) {
            $loop?->onReadable($socket, $callback);
        }
    }

    /** @param resource|null $socket */
    public static function close(&$socket, ?EventInterface $loop): void
    {
        if (is_resource($socket)) {
            // Сначала убираем watchers: номер дескриптора может быть переиспользован.
            $loop?->offReadable($socket);
            $loop?->offWritable($socket);
            fclose($socket);
        }
        $socket = null;
    }
}
