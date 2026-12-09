<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

namespace localzet\Server\Connection;

use JsonSerializable;
use localzet\Server;
use localzet\Server\Protocols\Http3;
use localzet\Server\Protocols\Http3Response;
use stdClass;
use Throwable;

final class Http3Connection extends ConnectionInterface implements JsonSerializable
{
    public int $id;
    public string $transport = 'quic';
    public ?Server $server = null;
    public stdClass $context;
    private bool $closed = false;

    /**
     * Create a connection wrapper for a native QUIC connection.
     *
     * @param int $connectionId Native QUIC connection identifier.
     * @param string $remoteAddress Peer address including its UDP port.
     * @param string $localAddress Listener address including its UDP port.
     * @param Server $server Listener that owns this connection.
     * @return void
     */
    public function __construct(
        private readonly int $connectionId,
        private string $remoteAddress,
        private readonly string $localAddress,
        Server $server,
    ) {
        // Нативный идентификатор действует только внутри одного QUIC endpoint-а.
        $this->id = self::nextConnectionId();
        $this->server = $server;
        $this->eventLoop = Server::$globalEvent;
        $this->protocol = Http3::class;
        $this->context = new stdClass();
        $this->onClose = $server->onClose;
        $this->onError = $server->onError;
        self::$statistics['connection_count']++;
        self::$statistics['connection_total']++;
        $server->connections[$this->id] = $this;
    }

    /**
     * Возвращает идентификатор соединения внутри нативного QUIC endpoint-а.
     * Публичный id принадлежит общему пространству идентификаторов Server.
     *
     * @internal
     */
    public function getNativeConnectionId(): int
    {
        return $this->connectionId;
    }

    /**
     * Submit a buffered HTTP/3 response.
     *
     * @param mixed $sendBuffer Response object to send.
     * @param bool $raw Raw byte mode is unsupported by HTTP/3.
     * @return bool|null Whether the response was accepted.
     */
    public function send(mixed $sendBuffer, bool $raw = false): bool|null
    {
        if ($this->closed || !$sendBuffer instanceof Http3Response || $raw) {
            return false;
        }
        try {
            Http3::submitResponse($this->server, $this->connectionId, $sendBuffer);
            return true;
        } catch (Throwable $e) {
            self::$statistics['throw_exception']++;
            $this->emitError(self::SEND_FAIL, $e->getMessage());
            return false;
        }
    }

    /**
     * Close the QUIC connection and release its PHP-side state.
     *
     * @param mixed $data Optional final response.
     * @param bool $raw Raw byte mode is unsupported by HTTP/3.
     * @return void
     */
    public function close(mixed $data = null, bool $raw = false): void
    {
        if ($this->closed) {
            return;
        }
        if ($data !== null) {
            $this->send($data, $raw);
        }
        try {
            Http3::closeConnection($this->server, $this->connectionId);
        } catch (Throwable $e) {
            $this->error($e);
        } finally {
            $this->finishClose();
        }
    }

    /**
     * Immediately close the QUIC connection.
     *
     * @return void
     */
    public function destroy(): void
    {
        $this->close();
    }

    /**
     * Mark the connection closed after a native endpoint event.
     *
     * @return void
     */
    public function nativeClosed(): void
    {
        $this->finishClose();
    }

    /**
     * Remove the connection and notify its close callback exactly once.
     *
     * @return void
     */
    private function finishClose(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->server !== null) {
            unset($this->server->connections[$this->id]);
        }
        self::$statistics['connection_count'] = max(0, self::$statistics['connection_count'] - 1);
        if ($this->onClose !== null) {
            try {
                ($this->onClose)($this);
            } catch (Throwable $e) {
                self::$statistics['throw_exception']++;
                Server::log($e);
            }
        }
        $this->server = null;
    }

    /** @internal Только после проверки PATH_RESPONSE нативным endpoint-ом. */
    public function nativePathValidated(string $remoteAddress): void
    {
        if (!$this->closed) {
            $this->remoteAddress = $remoteAddress;
        }
    }

    /**
     * Return the remote IP address without its port.
     *
     * @return string Remote IP address.
     */
    public function getRemoteIp(): string
    {
        return self::splitAddress($this->remoteAddress)[0];
    }

    /**
     * Return the remote UDP port.
     *
     * @return int Remote UDP port.
     */
    public function getRemotePort(): int
    {
        return self::splitAddress($this->remoteAddress)[1];
    }

    /**
     * Return the peer address as reported by the UDP transport.
     *
     * @return string Peer address including its UDP port.
     */
    public function getRemoteAddress(): string
    {
        return $this->remoteAddress;
    }

    /**
     * Return the local IP address without its port.
     *
     * @return string Local IP address.
     */
    public function getLocalIp(): string
    {
        return self::splitAddress($this->localAddress)[0];
    }

    /**
     * Return the local UDP port.
     *
     * @return int Local UDP port.
     */
    public function getLocalPort(): int
    {
        return self::splitAddress($this->localAddress)[1];
    }

    /**
     * Return the local listener address.
     *
     * @return string Local address including its UDP port.
     */
    public function getLocalAddress(): string
    {
        return $this->localAddress;
    }

    /**
     * Check whether the peer address is IPv4.
     *
     * @return bool Whether the peer address is IPv4.
     */
    public function isIpV4(): bool
    {
        return filter_var($this->getRemoteIp(), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    /**
     * Check whether the peer address is IPv6.
     *
     * @return bool Whether the peer address is IPv6.
     */
    public function isIpV6(): bool
    {
        return filter_var($this->getRemoteIp(), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    /**
     * Serialize connection identity and lifecycle state.
     *
     * @return array<string,int|string> Public connection status fields.
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'transport' => $this->transport,
            'remoteAddress' => $this->remoteAddress,
            'remoteIp' => $this->getRemoteIp(),
            'remotePort' => $this->getRemotePort(),
            'localAddress' => $this->localAddress,
            'localIp' => $this->getLocalIp(),
            'localPort' => $this->getLocalPort(),
            'status' => $this->closed ? 'closed' : 'established',
        ];
    }

    /**
     * Separate an IPv4 or bracketed IPv6 address from its port.
     *
     * @param string $address Socket address to split.
     * @return array{string,int} IP address and port.
     */
    private static function splitAddress(string $address): array
    {
        if (str_starts_with($address, '[')) {
            $end = strpos($address, ']');
            if ($end !== false) {
                return [substr($address, 1, $end - 1), (int)substr($address, $end + 2)];
            }
        }
        $separator = strrpos($address, ':');
        return $separator === false
            ? [$address, 0]
            : [substr($address, 0, $separator), (int)substr($address, $separator + 1)];
    }

    /**
     * Notify the configured error callback or write the error to the server log.
     *
     * @param int $code Connection error code.
     * @param string $message Error description.
     * @return void
     */
    private function emitError(int $code, string $message): void
    {
        self::$statistics['send_fail']++;
        if ($this->onError !== null) {
            try {
                ($this->onError)($this, $code, $message);
                return;
            } catch (Throwable $e) {
                Server::log($e);
            }
        }
        Server::log($message);
    }
}
