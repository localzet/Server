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

namespace localzet\Server\Transport;

use localzet\Server\Connection\TcpConnection;
use LogicException;

/**
 * Однонаправленная передача сырых байтов с ограниченной очередью записи.
 *
 * Устанавливает только callbacks передачи данных и backpressure.
 * Владение соединениями, failover и onClose остаются у вызывающей стороны.
 */
final class RawStreamRelay
{
    public static function attach(TcpConnection $source, TcpConnection $destination): void
    {
        if ($source === $destination || $source->protocol !== null || $destination->protocol !== null) {
            throw new LogicException('RawStreamRelay requires two distinct raw byte streams.');
        }

        // Не считываем больше, чем получатель может принять в send buffer,
        // даже если следующий fwrite() не сможет записать ни одного байта.
        // Нулевой лимит сохраняет режим прямой записи без очереди.
        $source->setRawReadBudget(static fn (): int => max(
            0,
            max(1, $destination->maxSendBufferSize) - $destination->getSendBufferQueueSize(),
        ));
        $source->onMessage = static function (TcpConnection $connection, string $data) use ($destination): void {
            if ($destination->send($data, true) === false) {
                // Частичная передача не допускает повторной отправки блока.
                $destination->destroy();
                $connection->destroy();
            }
        };
        $destination->onBufferFull = static fn () => $source->pauseRecv();
        $destination->onBufferDrain = static fn () => $source->resumeRecv();

        if ($destination->getSendBufferQueueSize() >= max(1, $destination->maxSendBufferSize)) {
            $source->pauseRecv();
        }
    }
}
