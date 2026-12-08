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
use localzet\Server;
use localzet\Server\Connection\ConnectionInterface;
use localzet\Server\Events\EventInterface;
use localzet\Server\Protocols\Http3;
use localzet\Server\Transport\DatagramSocketIo;
use localzet\Server\Transport\DatagramTransportRuntime;
use Localzet\Server\Native\QuicEndpoint;
use RuntimeException;
use Throwable;

/**
 * Связывает самостоятельный QUIC endpoint с UDP listener-ом Server.
 * В broker режиме получает только IPC descriptor, в обычном — UDP listener.
 *
 * @internal
 */
final class QuicListener
{
    private readonly QuicServerEngine $engine;
    private readonly DatagramTransportRuntime $runtime;
    private bool $closed = false;
    private readonly bool $udpErrorQueue;
    private readonly bool $packetInfo;
    private readonly bool $allowScoped;
    private ?QuicUdpErrorMonitor $errorMonitor = null;

    /** @param resource $socket @param array<string,mixed> $ssl */
    public function __construct(
        private readonly Server $server,
        EventInterface $loop,
        private $socket,
        array $ssl,
        private readonly ?QuicIpcChannel $channel = null,
        ?string $boundAddress = null,
        array $routingOptions = [],
    ) {
        $local = $boundAddress ?? stream_socket_get_name($socket, false);
        if (!is_string($local) || $local === '') {
            throw new RuntimeException('Unable to determine bound QUIC address.');
        }
        $options = self::options($server, $ssl);
        $this->packetInfo = ($options['udp_pktinfo'] ?? 0) === 1;
        $this->allowScoped = ($options['udp_ipv6_scope'] ?? 0) === 1;
        unset($options['udp_pktinfo'], $options['udp_dual_stack'], $options['udp_ipv6_scope']);
        if ($this->packetInfo) {
            if ($channel === null) {
                QuicEndpoint::configureUdpPacketInfo($socket, true);
            }
            $options['local_address_metadata'] = 1;
        }
        $pmtuSocket = $channel === null && ($options['pmtu_socket'] ?? 0) === 1;
        $this->udpErrorQueue = $channel === null && ($options['udp_error_queue'] ?? 0) === 1;
        unset($options['pmtu_socket'], $options['udp_error_queue'], $options['worker_broker']);
        $options = array_replace($options, $routingOptions);
        if ($pmtuSocket) {
            QuicEndpoint::configurePmtuSocket($socket);
        }
        $this->engine = new QuicServerEngine($options);
        $this->runtime = new DatagramTransportRuntime(
            $this->engine,
            $loop,
            $socket,
            $local,
            $this->engine->dispatchEvents(...),
            static function (int $bytes): void {
                ConnectionInterface::$statistics['bytes_read'] += $bytes;
            },
            static function (int $bytes): void {
                ConnectionInterface::$statistics['bytes_written'] += $bytes;
            },
            fn (Throwable $error) => $this->reportError($error),
            sender: $channel !== null
                ? static fn ($socket, string $address, string $data) => $channel->send($address, $data) ? strlen($data) : false
                : ($this->udpErrorQueue
                ? static fn ($socket, string $address, string $data) => QuicEndpoint::sendUdpPacket($socket, $address, $data, true)
                : ($pmtuSocket ? QuicEndpoint::sendUdpPacket(...) : null)),
            sharedSocketPaths: $this->packetInfo,
            packetSender: $this->packetInfo
                ? static function ($socket, array $packet) use ($channel): int|false|null {
                    if (!isset($packet['local_address'])) {
                        return false;
                    }
                    return $channel !== null
                        ? ($channel->send($packet['address'], $packet['datagram'], $packet['local_address']) ? strlen($packet['datagram']) : false)
                        : QuicEndpoint::sendUdpPacketFrom($socket, $packet['address'], $packet['datagram'], $packet['local_address'], 0, true);
                }
            : null,
        );
        $this->engine->onProgress = function (): void {
            $this->runtime->flushOutput();
            $this->runtime->refreshTimeout();
        };
        $this->engine->onError = fn (Throwable $error, ?QuicConnection $connection) => $this->reportError($error, $connection);
        $this->engine->onConnection = function (QuicConnection $connection): void {
            ConnectionInterface::$statistics['connection_count']++;
            ConnectionInterface::$statistics['connection_total']++;
            $connection->onStream = function (QuicStream $stream): void {
                if ($this->server->onQuicStream !== null) {
                    ($this->server->onQuicStream)($stream);
                }
            };
            $connection->onDatagram = function (QuicConnection $connection, string $data): void {
                if ($this->server->onQuicDatagram !== null) {
                    ($this->server->onQuicDatagram)($connection, $data);
                }
            };
            $connection->onDatagramStatus = function (QuicConnection $connection, int $id, bool $acknowledged): void {
                if ($this->server->onQuicDatagramStatus !== null) {
                    ($this->server->onQuicDatagramStatus)($connection, $id, $acknowledged);
                }
            };
            $connection->onPathValidated = function (QuicConnection $connection, string $previous): void {
                if ($this->server->onQuicPathValidated !== null) {
                    ($this->server->onQuicPathValidated)($connection, $previous);
                }
            };
            if ($this->server->onQuicConnection !== null) {
                ($this->server->onQuicConnection)($connection);
            }
        };
        $this->engine->onClose = function (QuicConnection $connection): void {
            ConnectionInterface::$statistics['connection_count'] = max(0, ConnectionInterface::$statistics['connection_count'] - 1);
            if ($this->server->onQuicClose !== null) {
                ($this->server->onQuicClose)($connection);
            }
        };
        $this->runtime->refreshTimeout();
        if ($this->udpErrorQueue) {
            $this->errorMonitor = new QuicUdpErrorMonitor($socket, $loop, function (array $record): void {
                if ($this->server->onQuicUdpError !== null) {
                    ($this->server->onQuicUdpError)($record);
                }
            }, fn (Throwable $error) => $this->reportError($error));
        }
    }

    /**
     * Проверяем конфигурацию до bind/fork. Native endpoint создаётся в worker-е.
     * @param array<string,mixed> $ssl
     * @return array<string,int|string>
     */
    public static function options(Server $server, array $ssl): array
    {
        if (!class_exists(QuicEndpoint::class) || !method_exists(QuicEndpoint::class, 'consumeStream')
            || !method_exists(QuicEndpoint::class, 'getWritableBytes')) {
            throw new RuntimeException('quic:// requires the native QUIC stream extension.');
        }
        $broker = $server->quicOptions['worker_broker'] ?? 0;
        if (!is_int($broker) || ($broker !== 0 && $broker !== 1)
            || $server->reusePort || $server->protocol !== null
            || ($broker === 0 && $server->count !== 1)
            || ($broker === 1 && ($server->count < 2 || $server->count > 64))) {
            throw new InvalidArgumentException('quic:// requires one worker or worker_broker=1 with 2..64 workers, no reusePort and no byte-stream codec.');
        }
        if ($broker === 1 && (DIRECTORY_SEPARATOR !== '/' || !function_exists('pcntl_fork')
            || !function_exists('posix_kill') || !method_exists(QuicEndpoint::class, 'routePacket')
            || (new \ReflectionMethod(QuicEndpoint::class, 'routePacket'))->getNumberOfParameters() < 4)) {
            throw new RuntimeException('QUIC worker_broker requires Unix supervisor and native CID routing.');
        }
        if ($server->maxRequests > 0) {
            throw new InvalidArgumentException('QUIC has no implicit message count for maxRequests; use application policy.');
        }
        $host = parse_url($server->getSocketName(), PHP_URL_HOST);
        $host = is_string($host) ? trim($host, '[]') : '';
        // Сравниваем бинарное представление: текстовые формы IPv6 могут
        // различаться, а адрес привязки при этом остаётся wildcard.
        $packedHost = filter_var($host, FILTER_VALIDATE_IP) !== false ? inet_pton($host) : false;
        $packetInfo = $server->quicOptions['udp_pktinfo'] ?? 0;
        if (!is_int($packetInfo) || ($packetInfo !== 0 && $packetInfo !== 1)) {
            throw new InvalidArgumentException('Invalid QUIC udp_pktinfo option.');
        }
        if ($packetInfo === 1 && (PHP_OS_FAMILY !== 'Linux'
            || !method_exists(QuicEndpoint::class, 'supportsLocalAddressMetadata')
            || !method_exists(QuicEndpoint::class, 'configureUdpPacketInfo')
            || !method_exists(QuicEndpoint::class, 'receiveUdpPacketInfo')
            || !method_exists(QuicEndpoint::class, 'sendUdpPacketFrom'))) {
            throw new RuntimeException('QUIC udp_pktinfo requires a compatible Linux native extension.');
        }
        $scoped = $server->quicOptions['udp_ipv6_scope'] ?? 0;
        if (!is_int($scoped) || ($scoped !== 0 && $scoped !== 1)) {
            throw new InvalidArgumentException('Invalid QUIC udp_ipv6_scope option.');
        }
        if ($scoped === 1 && ($packetInfo !== 1 || $packedHost !== inet_pton('::'))) {
            throw new InvalidArgumentException('QUIC udp_ipv6_scope requires IPv6 wildcard bind and udp_pktinfo=1.');
        }
        if ($scoped === 1 && (new \ReflectionMethod(QuicEndpoint::class, 'receiveUdpPacketInfo'))->getNumberOfParameters() < 2) {
            throw new RuntimeException('Native QUIC scoped UDP is unavailable.');
        }
        $dualStack = $server->quicOptions['udp_dual_stack'] ?? 0;
        if (!is_int($dualStack) || ($dualStack !== 0 && $dualStack !== 1)) {
            throw new InvalidArgumentException('Invalid QUIC udp_dual_stack option.');
        }
        if ($dualStack === 1) {
            if ($packetInfo !== 1 || $packedHost !== inet_pton('::')) {
                throw new InvalidArgumentException('QUIC udp_dual_stack requires an IPv6 wildcard bind and udp_pktinfo=1.');
            }
            if (!method_exists(QuicEndpoint::class, 'supportsUdpDualStack') || !QuicEndpoint::supportsUdpDualStack()) {
                throw new RuntimeException('Native QUIC dual-stack UDP is unavailable.');
            }
        }
        if ($packedHost === false || ($packetInfo === 0 && $packedHost === str_repeat("\0", strlen($packedHost)))
            || $packedHost === inet_pton('::ffff:0.0.0.0')) {
            throw new InvalidArgumentException('quic:// requires a concrete numeric local IP address.');
        }
        if ($packetInfo === 1 && ((strlen($packedHost) === 16
                && (substr($packedHost, 0, 12) === substr(inet_pton('::ffff:0.0.0.0'), 0, 12)
                    || ord($packedHost[0]) === 0xff
                    || (ord($packedHost[0]) === 0xfe && (ord($packedHost[1]) & 0xc0) === 0x80)))
            || (strlen($packedHost) === 4 && ((ord($packedHost[0]) & 0xf0) === 0xe0
                || $packedHost === "\xff\xff\xff\xff")))) {
            throw new InvalidArgumentException('QUIC udp_pktinfo requires a unicast IPv4 or IPv6 address.');
        }
        Http3::validateTlsOptions($ssl);
        $options = $server->quicOptions;
        $alpn = $options['alpn'] ?? null;
        if (!is_string($alpn) || $alpn === '' || strlen($alpn) > 255 || str_contains($alpn, "\0")
            || $alpn === 'h3' || str_starts_with($alpn, 'h3-')) {
            throw new InvalidArgumentException('quic:// requires a non-HTTP/3 quic.alpn.');
        }
        if (isset($ssl['alpn_protocols']) && $ssl['alpn_protocols'] !== $alpn) {
            throw new InvalidArgumentException('ssl.alpn_protocols must match quic.alpn for a raw QUIC listener.');
        }
        // Новые параметры не подставляем автоматически для старых ABI.
        if (array_key_exists('pmtu_socket', $options)) {
            $policy = $options['pmtu_socket'];
            if (!is_int($policy) || ($policy !== 0 && $policy !== 1)) {
                throw new InvalidArgumentException('Invalid QUIC pmtu_socket option.');
            }
            if ($policy === 1) {
                QuicUdpSocket::requireSupport();
            }
        }
        if (array_key_exists('udp_error_queue', $options)) {
            $policy = $options['udp_error_queue'];
            if (!is_int($policy) || ($policy !== 0 && $policy !== 1)) {
                throw new InvalidArgumentException('Invalid QUIC udp_error_queue option.');
            }
            if ($policy === 1) {
                QuicUdpSocket::requireErrorQueueSupport();
            }
        }
        $pathLimits = [
            'allow_rebinding' => [0, 1],
            'allow_ip_migration' => [0, 1],
            'max_tx_udp_payload_size' => [1200, 1452],
            'max_datagram_payload_size' => [1, 1388],
            'pmtud' => [0, 1],
        ];
        foreach ($pathLimits as $name => [$min, $max]) {
            if (array_key_exists($name, $options)) {
                if (!method_exists(QuicEndpoint::class, 'getPathMaxUdpPayloadSize')) {
                    throw new RuntimeException('quic:// path MTU options require a compatible native extension.');
                }
                $value = $options[$name];
                if ($name === 'allow_rebinding' && $value === 1 && !method_exists(QuicEndpoint::class, 'supportsRebinding')) {
                    throw new RuntimeException('quic:// rebinding requires a compatible native extension.');
                }
                if (!is_int($value) || $value < $min || $value > $max) {
                    throw new InvalidArgumentException("Invalid QUIC limit {$name}.");
                }
            }
        }
        if (($options['allow_ip_migration'] ?? 0) === 1) {
            if (($options['allow_rebinding'] ?? 0) !== 1) {
                throw new InvalidArgumentException('QUIC allow_ip_migration requires allow_rebinding.');
            }
            if (!method_exists(QuicEndpoint::class, 'supportsPeerIpMigration')) {
                throw new RuntimeException('quic:// IP migration requires a compatible native extension.');
            }
        }
        $limits = [
            'max_connections' => [1, 8192, $server->maxConnections > 0 ? $server->maxConnections : 1024],
            'max_streams' => [1, 10000, 100],
            'max_body_bytes' => [1, 64 * 1024 * 1024, 1024 * 1024],
            'max_buffer_bytes' => [1024, 128 * 1024 * 1024, 8 * 1024 * 1024],
            'idle_timeout_ms' => [1000, 86400000, $server->idleTimeout > 0 ? (int)($server->idleTimeout * 1000) : 30000],
            'max_output_bytes' => [1200, 1024 * 1024, 1024 * 1024],
            'max_datagram_frame_size' => [0, 1452, 0],
        ];
        foreach ($limits as $name => [$min, $max, $default]) {
            $value = $options[$name] ?? $default;
            if (!is_int($value) || $value < $min || $value > $max) {
                throw new InvalidArgumentException("Invalid QUIC limit {$name}.");
            }
            $options[$name] = $value;
        }
        if ($options['max_datagram_frame_size'] !== 0
            && (!method_exists(QuicEndpoint::class, 'sendDatagram')
                || !method_exists(QuicEndpoint::class, 'getMaxDatagramSize'))) {
            throw new RuntimeException('quic:// DATAGRAM requires a compatible native extension.');
        }
        if ($options['max_datagram_frame_size'] > 1200
            && !method_exists(QuicEndpoint::class, 'getPathMaxUdpPayloadSize')) {
            throw new RuntimeException('quic:// larger DATAGRAM frames require a compatible native extension.');
        }
        $halfOpen = $options['max_half_open_connections'] ?? min(128, $options['max_connections']);
        if (!is_int($halfOpen) || $halfOpen < 1 || $halfOpen > $options['max_connections']) {
            throw new InvalidArgumentException('Invalid QUIC max_half_open_connections.');
        }
        $options['max_half_open_connections'] = $halfOpen;
        foreach (array_keys($options) as $key) {
            if ($key !== 'alpn' && $key !== 'max_half_open_connections' && !isset($limits[$key]) && !isset($pathLimits[$key]) && $key !== 'pmtu_socket' && $key !== 'udp_error_queue' && $key !== 'worker_broker' && $key !== 'udp_pktinfo' && $key !== 'udp_dual_stack' && $key !== 'udp_ipv6_scope') {
                throw new InvalidArgumentException("Unknown QUIC option {$key}.");
            }
        }
        $options['certificate'] = $ssl['local_cert'];
        $options['private_key'] = $ssl['local_pk'] ?? $ssl['local_cert'];
        if (!empty($ssl['passphrase'])) {
            $options['private_key_password'] = $ssl['passphrase'];
        }
        return $options;
    }

    public function acceptDatagram(): bool
    {
        if ($this->closed) {
            return false;
        }
        try {
            $this->errorMonitor?->poll();
            if ($this->closed) {
                return false;
            }
            $packet = $this->channel !== null ? $this->channel->receive()
                : ($this->packetInfo ? ($this->allowScoped ? QuicEndpoint::receiveUdpPacketInfo($this->socket, true) : QuicEndpoint::receiveUdpPacketInfo($this->socket))
                    : ($this->udpErrorQueue ? QuicEndpoint::receiveUdpPacket($this->socket) : DatagramSocketIo::receive($this->socket)));
            if ($packet === null || $packet['datagram'] === '') {
                return false;
            }
            if ($this->packetInfo !== isset($packet['local_address'])) {
                throw new RuntimeException('Unexpected QUIC packet path metadata.');
            }
            if (!$this->allowScoped && (str_contains($packet['address'], '%')
                || str_contains($packet['local_address'] ?? '', '%'))) {
                throw new RuntimeException('Unexpected scoped QUIC path.');
            }
            $this->runtime->receive($packet['datagram'], $packet['address'], $packet['local_address'] ?? null);
            return true;
        } catch (Throwable $error) {
            $this->reportError($error);
            return false;
        }
    }

    /** @return array<int,QuicConnection> */
    public function getConnections(): array
    {
        return $this->engine->getConnections();
    }

    public function beginDrain(): void
    {
        if (!$this->closed) {
            $this->engine->beginDrain();
        }
    }

    public function hasPendingDrain(): bool
    {
        return !$this->closed && ($this->runtime->hasPendingOutput() || $this->engine->hasPendingDrain());
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->engine->onProgress = null;
        try {
            $this->engine->beginDrain();
            foreach ($this->engine->getConnections() as $connection) {
                try {
                    $connection->abort();
                } catch (Throwable $error) {
                    $this->reportError($error, $connection);
                }
            }
            $this->runtime->flushOutput();
        } catch (Throwable $error) {
            $this->reportError($error);
        } finally {
            $this->runtime->close();
            $this->errorMonitor?->close();
            $this->errorMonitor = null;
            $this->socket = null;
        }
    }

    private function reportError(Throwable $error, ?QuicConnection $connection = null): void
    {
        ConnectionInterface::$statistics['throw_exception']++;
        Server::log($error);
        if ($this->server->onQuicError !== null) {
            try {
                ($this->server->onQuicError)($error, $connection);
            } catch (Throwable $callbackError) {
                Server::log($callbackError);
            }
        }
    }
}
