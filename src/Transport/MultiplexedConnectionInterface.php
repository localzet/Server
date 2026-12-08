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

/**
 * Соединение с независимыми логическими потоками и общим транспортом.
 * Закрытие отдельного потока не закрывает остальные потоки соединения.
 *
 * Реализации должны отдельно документировать поддержку направлений,
 * лимиты открытия потоков и момент готовности транспортного handshake.
 */
interface MultiplexedConnectionInterface extends EndpointInterface
{
    /** Открывает локальный поток; null означает временное исчерпание лимита потоков. */
    public function openStream(bool $bidirectional = true): ?MultiplexedStreamInterface;

    /** Возвращает существующий активный поток, не создавая новый. */
    public function getStream(int $streamId): ?MultiplexedStreamInterface;

    /** @return iterable<int,MultiplexedStreamInterface> Активные потоки соединения. */
    public function getStreams(): iterable;

    /** Немедленно завершает всё соединение с кодом ошибки приложения. */
    public function abort(int $applicationErrorCode = 0): void;
}
