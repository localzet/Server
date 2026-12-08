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

namespace localzet\Server\Protocols;

use InvalidArgumentException;
use RuntimeException;

/**
 * Реестр схем прикладных протоколов, общий для listener-ов и клиентов.
 *
 * Регистрация выполняется в bootstrap до создания Server и соединений.
 * Реестр не меняет уже разрешённые схемы и не создаёт сокеты.
 */
final class ProtocolRegistry
{
    /** @var array<string, array{class-string<ProtocolInterface>, string}> */
    private const LISTENER_ALIASES = [
        'http' => [Http::class, 'tcp'],
        'https' => [Http::class, 'ssl'],
        'h2' => [Http2::class, 'ssl'],
        'websocket' => [Websocket::class, 'tcp'],
        'ws' => [Websocket::class, 'tcp'],
        'wss' => [Websocket::class, 'ssl'],
        'text' => [Text::class, 'tcp'],
        'frame' => [Frame::class, 'tcp'],
        'redis' => [Redis::class, 'tcp'],
    ];

    /** Источник соответствий транспортных URI и PHP stream wrappers. */
    public const LISTENER_TRANSPORTS = [
        'tcp' => 'tcp',
        'udp' => 'udp',
        'unix' => 'unix',
        'ssl' => 'tcp',
    ];

    private const RESERVED_SCHEMES = ['tcp', 'udp', 'unix', 'ssl', 'tls', 'sslv2', 'sslv3', 'h3', 'quic'];

    /** @var array<string, array{transport: string, listener: ?class-string<ProtocolInterface>, client: ?class-string<ProtocolInterface>}> */
    private static array $registered = [];

    /**
     * Регистрирует внешний кодек в явно выбранных ролях.
     * Повторная идентичная регистрация допустима; подмена уже занятой схемы нет.
     *
     * @param string $scheme Имя URI-схемы без ://.
     * @param string $transport Один из tcp, ssl, unix, udp.
     * @param class-string<ProtocolInterface>|null $listener Кодек принимающей стороны.
     * @param class-string<ProtocolInterface>|null $client Кодек исходящей стороны.
     */
    public static function register(string $scheme, string $transport, ?string $listener = null, ?string $client = null): void
    {
        $scheme = strtolower($scheme);
        if (!preg_match('/^[a-z][a-z0-9+.-]*$/D', $scheme)) {
            throw new InvalidArgumentException("Invalid protocol scheme '{$scheme}'.");
        }
        if (isset(self::LISTENER_ALIASES[$scheme]) || in_array($scheme, self::RESERVED_SCHEMES, true)) {
            throw new InvalidArgumentException("Protocol scheme '{$scheme}' is reserved.");
        }
        if (!isset(self::LISTENER_TRANSPORTS[$transport])) {
            throw new InvalidArgumentException("Unsupported transport '{$transport}'.");
        }
        if ($transport === 'unix' && $client !== null) {
            throw new InvalidArgumentException('Registered Unix stream client schemes are not supported; use unix:// and assign the codec.');
        }
        if ($listener === null && $client === null) {
            throw new InvalidArgumentException('At least one protocol role is required.');
        }
        foreach ([$listener, $client] as $protocol) {
            if ($protocol !== null && (!class_exists($protocol) || !is_a($protocol, ProtocolInterface::class, true))) {
                throw new InvalidArgumentException("Protocol '{$protocol}' must implement ProtocolInterface.");
            }
        }
        $definition = ['transport' => $transport, 'listener' => $listener, 'client' => $client];
        if (isset(self::$registered[$scheme]) && self::$registered[$scheme] !== $definition) {
            throw new InvalidArgumentException("Protocol scheme '{$scheme}' is already registered.");
        }
        self::$registered[$scheme] = $definition;
    }

    /**
     * Разрешает URI listener-а в параметры, необходимые существующему Server.
     * Старые схемы, пользовательский namespace и сырые сокеты не меняются.
     *
     * @return array{scheme:string, transport:string, protocol:?class-string, socket:string}
     */
    public static function resolveListener(string $socketName): array
    {
        // Unix URI содержит путь файловой системы, а не authority.
        // parse_url() отвергает корректную форму unix:///absolute/path.
        $scheme = strncasecmp($socketName, 'unix://', 7) === 0 && strlen($socketName) > 7
            ? 'unix'
            : parse_url($socketName, PHP_URL_SCHEME);
        if (!is_string($scheme) || $scheme === '') {
            throw new InvalidArgumentException('Socket name must include a scheme, e.g. tcp://0.0.0.0:8080.');
        }
        $scheme = strtolower($scheme);
        $address = substr($socketName, strlen($scheme) + 3);
        $protocol = null;
        if (isset(self::LISTENER_ALIASES[$scheme])) {
            [$protocol, $transport] = self::LISTENER_ALIASES[$scheme];
        } elseif ($scheme === 'quic') {
            // QUIC использует UDP carrier, но не является ProtocolInterface codec.
            $transport = 'udp';
        } elseif (isset(self::LISTENER_TRANSPORTS[$scheme])) {
            $transport = $scheme;
        } elseif (isset(self::$registered[$scheme])) {
            $definition = self::$registered[$scheme];
            $protocol = $definition['listener'];
            if ($protocol === null) {
                throw new InvalidArgumentException("Protocol scheme '{$scheme}' has no listener role.");
            }
            $transport = $definition['transport'];
        } else {
            // Историческое автоматическое разрешение классов для Server.
            $protocol = __NAMESPACE__ . '\\' . ucfirst($scheme);
            if (!class_exists($protocol) || !is_a($protocol, ProtocolInterface::class, true)) {
                throw new InvalidArgumentException("Unknown socket protocol '{$scheme}'.");
            }
            $transport = 'tcp';
        }
        return [
            'scheme' => $scheme,
            'transport' => $transport,
            'protocol' => $protocol,
            'socket' => self::LISTENER_TRANSPORTS[$transport] . '://' . $address,
        ];
    }

    /**
     * Разрешает зарегистрированный клиентский кодек либо прежний namespace.
     * Для старых клиентов сохраняем исторический приоритет \Protocols и
     * совместимость кодеков, которые ещё не объявляют ProtocolInterface.
     *
     * @return array{protocol:class-string, transport:string}
     */
    public static function resolveClient(string $scheme, bool $datagram = false): array
    {
        $scheme = strtolower($scheme);
        if (isset(self::$registered[$scheme])) {
            $definition = self::$registered[$scheme];
            if ($definition['client'] === null) {
                throw new RuntimeException("Protocol scheme '{$scheme}' has no client role.");
            }
            if (($definition['transport'] === 'udp') !== $datagram) {
                throw new RuntimeException("Protocol scheme '{$scheme}' requires {$definition['transport']} transport.");
            }
            return ['protocol' => $definition['client'], 'transport' => $definition['transport']];
        }

        if (!preg_match('/^[a-z][a-z0-9]*$/D', $scheme)) {
            throw new RuntimeException($datagram ? "Invalid UDP protocol scheme: " . ucfirst($scheme) : "Invalid protocol scheme '{$scheme}'.");
        }
        $name = ucfirst($scheme);
        foreach (['\\Protocols\\' . $name, '\\' . __NAMESPACE__ . '\\' . $name] as $class) {
            if (class_exists($class)) {
                return ['protocol' => $class, 'transport' => $datagram ? 'udp' : 'tcp'];
            }
        }
        throw new RuntimeException($datagram ? "UDP protocol class for scheme '{$scheme}' not found." : "Application protocol for '{$scheme}' was not found.");
    }
}
