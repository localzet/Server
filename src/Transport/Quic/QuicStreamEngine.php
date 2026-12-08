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

/**
 * Операции над потоками установленного QUIC-соединения.
 * PHP-объекты не зависят от реализации native endpoint-а и роли узла.
 *
 * @internal
 */
interface QuicStreamEngine
{
    /** Открывает локальный поток; null означает отсутствие кредита peer-а. */
    public function openStream(int $connectionId, bool $bidirectional): ?int;

    public function getWritableBytes(int $connectionId, int $streamId): int;

    /** Принимает префикс переданных данных в ограниченную очередь отправки. */
    public function writeStream(int $connectionId, int $streamId, string $data): int;

    public function finishStream(int $connectionId, int $streamId): void;

    public function resetStream(int $connectionId, int $streamId, int $applicationErrorCode): void;

    public function stopReceiving(int $connectionId, int $streamId, int $applicationErrorCode): void;

    /** Возвращает receive credit за фактически прочитанные байты. */
    public function consumeStream(int $connectionId, int $streamId, int $bytes): void;

    public function abortConnection(int $connectionId, int $applicationErrorCode): void;

    /** Уведомляет runtime об изменении состояния или готовности вывода. */
    public function changed(): void;
}
