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

use Closure;
use LogicException;

/** Исходящая попытка QUIC на одном UDP пути; повторное подключение требует нового движка. */
final class QuicClientEngine extends QuicEngine
{
    private ?int $connectionId = null;
    private bool $started = false;
    private ?string $pendingLocalAddress = null;
    /** @var (Closure(QuicConnection,string,bool):void)|null */
    public ?Closure $onLocalPathResult = null;
    /** @var (Closure(string,?QuicConnection):void)|null */
    public ?Closure $onAttemptClosed = null;

    /** @param array<string,int|string> $options */
    public function __construct(array $options)
    {
        if (!class_exists(\Localzet\Server\Native\QuicEndpoint::class)
            || !method_exists(\Localzet\Server\Native\QuicEndpoint::class, 'connect')) {
            throw new LogicException('The native QUIC client extension is required.');
        }
        parent::__construct(array_replace($options, ['max_connections' => 1, 'max_half_open_connections' => 1]), false);
    }

    public function connect(string $remoteAddress, string $localAddress, string $serverName): int
    {
        if ($this->started) {
            throw new LogicException('QUIC client engine is single-use.');
        }
        $this->started = true;
        $this->localAddress = $localAddress;
        $this->connectionId = $this->native()->connect($remoteAddress, $localAddress, $serverName);
        return $this->connectionId;
    }

    protected function allowsLocalAddress(string $address): bool
    {
        return parent::allowsLocalAddress($address) || $this->pendingLocalAddress === $address;
    }

    public function migrate(string $address): bool
    {
        if ($this->connectionId === null || $this->pendingLocalAddress !== null
            || !isset($this->getConnections()[$this->connectionId])) {
            return false;
        }
        if (!$this->native()->migrateLocalAddress($this->connectionId, $address)) {
            return false;
        }
        $this->pendingLocalAddress = $address;
        return true;
    }

    protected function onNativeEvent(QuicConnection $connection, array $event): bool
    {
        if ($event['type'] !== 'local_path_validated' && $event['type'] !== 'local_path_failed') {
            return false;
        }
        $address = $event['local_address'];
        if ($address !== $this->pendingLocalAddress) {
            throw new LogicException('Unexpected local migration event.');
        }
        $this->pendingLocalAddress = null;
        $success = $event['type'] === 'local_path_validated';
        if ($success) {
            $this->localAddress = $address;
            $connection->nativeLocalAddressChanged($address);
        }
        if ($this->onLocalPathResult !== null) {
            ($this->onLocalPathResult)($connection, $address, $success);
        }
        return true;
    }

    public function cancel(int $applicationErrorCode = 0): void
    {
        if ($this->connectionId === null) {
            return;
        }
        $id = $this->connectionId;
        $connection = $this->getConnections()[$id] ?? null;
        if ($connection !== null) {
            $connection->abort($applicationErrorCode);
        } else {
            $this->abortConnection($id, $applicationErrorCode);
            $this->changed();
        }
    }

    protected function onNativeClose(int $id, string $reason, ?QuicConnection $connection): void
    {
        if ($id === $this->connectionId) {
            $this->connectionId = null;
            $this->pendingLocalAddress = null;
            if ($this->onAttemptClosed !== null) {
                ($this->onAttemptClosed)($reason, $connection);
            }
        }
    }
}
