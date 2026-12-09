<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

namespace localzet\Server\Protocols;

use Closure;
use InvalidArgumentException;
use localzet\Server\Events\EventInterface;
use LogicException;
use Throwable;

/**
 * Ограниченный пул HTTP/3 для одного UDP endpoint и проверенного TLS имени.
 * Не хранит тела или очередь запросов, не выполняет автоматический replay.
 * Пул владеет lifecycle callbacks клиентов; приложение владеет request callbacks.
 */
final class Http3ClientPool
{
    /** @var array<int,Http3Client> */
    private array $clients = [];
    private bool $closed = false;
    /** @var (Closure(Http3ClientPool):void)|null */
    public ?Closure $onAvailable = null;
    /** @var (Closure(Http3ClientPool,string):void)|null */
    public ?Closure $onConnectionClosed = null;
    /** @var (Closure(Throwable):void)|null */
    public ?Closure $onError = null;

    /** @param array<string,int|string> $options */
    public function __construct(
        private readonly string $remoteAddress,
        private readonly string $serverName,
        private readonly array $options,
        private readonly EventInterface $loop,
        private readonly int $maxConnections = 2,
        private readonly int $maxPendingPerConnection = 16,
        private readonly float $handshakeTimeout = 10.0,
    ) {
        if ($maxConnections < 1 || $maxConnections > 16
            || $maxPendingPerConnection < 1 || $maxPendingPerConnection > 10000
            || !is_finite($handshakeTimeout) || $handshakeTimeout <= 0) {
            throw new InvalidArgumentException('Invalid HTTP/3 connection pool limits.');
        }
    }

    /**
     * Выбирает наименее загруженный готовый клиент. Если свободных нет,
     * инициирует не более одного нового handshake и возвращает null.
     * Результат не резервирует stream credit: request() может вернуть null.
     */
    public function acquire(): ?Http3Client
    {
        if ($this->closed) {
            throw new LogicException('HTTP/3 connection pool is closed.');
        }
        // Сначала освобождаем исчерпанные или draining idle connections.
        // Snapshot позволяет onClose удалить клиент во время обхода.
        foreach ($this->clients as $client) {
            if ($client->isConnected() && !$client->isAcceptingRequests()
                && $client->getPendingRequestCount() === 0) {
                $client->close();
            }
        }
        if ($this->closed) {
            return null;
        }
        $selected = null;
        $connecting = false;
        foreach ($this->clients as $client) {
            if (!$client->isConnected()) {
                $connecting = $connecting || !$client->isClosed();
                continue;
            }
            if ($client->isAcceptingRequests()
                && $client->getPendingRequestCount() < $this->maxPendingPerConnection
                && ($selected === null || $client->getPendingRequestCount() < $selected->getPendingRequestCount())) {
                $selected = $client;
            }
        }
        if ($selected !== null) {
            return $selected;
        }
        if (!$connecting && count($this->clients) < $this->maxConnections) {
            $this->openConnection();
        }
        return null;
    }

    private function openConnection(): void
    {
        $client = new Http3Client($this->remoteAddress, $this->serverName, $this->options, $this->loop, $this->handshakeTimeout);
        $id = spl_object_id($client);
        $this->clients[$id] = $client;
        $client->onConnect = function (): void {
            $this->notifyAvailable();
        };
        $client->onGoaway = function (Http3Client $client): void {
            if ($client->getPendingRequestCount() === 0) {
                $client->close();
            }
        };
        $client->onIdle = function (Http3Client $client): void {
            if (!$client->isAcceptingRequests()) {
                $client->close();
            }
        };
        $client->onClose = function (Http3Client $client, string $reason) use ($id): void {
            unset($this->clients[$id]);
            if (!$this->closed && $this->onConnectionClosed !== null) {
                ($this->onConnectionClosed)($this, $reason);
            }
        };
        $client->onError = function (Throwable $error): void {
            if ($this->onError === null) {
                throw $error;
            }
            ($this->onError)($error);
        };
        try {
            $client->connect();
        } catch (Throwable $error) {
            unset($this->clients[$id]);
            throw $error;
        }
    }

    private function notifyAvailable(): void
    {
        if (!$this->closed && $this->onAvailable !== null) {
            ($this->onAvailable)($this);
        }
    }

    /** Число физических соединений, включая handshake и drain. */
    public function getConnectionCount(): int
    {
        return count($this->clients);
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** Закрывает все соединения, даже если callback одного из них бросит исключение. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $clients = $this->clients;
        $this->clients = [];
        $firstError = null;
        foreach ($clients as $client) {
            try {
                $client->close();
            } catch (Throwable $error) {
                $firstError ??= $error;
            }
        }
        if ($firstError !== null) {
            throw $firstError;
        }
    }
}
