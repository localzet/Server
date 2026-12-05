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

    public function __construct(
        private readonly int $connectionId,
        private readonly string $remoteAddress,
        private readonly string $localAddress,
        Server $server,
    ) {
        $this->id = $connectionId;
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

    public function destroy(): void
    {
        $this->close();
    }

    public function nativeClosed(): void
    {
        $this->finishClose();
    }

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

    public function getRemoteIp(): string
    {
        return self::splitAddress($this->remoteAddress)[0];
    }

    public function getRemotePort(): int
    {
        return self::splitAddress($this->remoteAddress)[1];
    }

    public function getRemoteAddress(): string
    {
        return $this->remoteAddress;
    }

    public function getLocalIp(): string
    {
        return self::splitAddress($this->localAddress)[0];
    }

    public function getLocalPort(): int
    {
        return self::splitAddress($this->localAddress)[1];
    }

    public function getLocalAddress(): string
    {
        return $this->localAddress;
    }

    public function isIpV4(): bool
    {
        return filter_var($this->getRemoteIp(), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    public function isIpV6(): bool
    {
        return filter_var($this->getRemoteIp(), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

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
