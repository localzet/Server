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

use Closure;

/**
 * Отдельный упорядоченный поток байтов внутри мультиплексированного соединения.
 *
 * Не наследует EndpointInterface: адреса и транспортный handshake принадлежат
 * соединению, а не потоку. Направления приёма и отправки закрываются независимо.
 */
interface MultiplexedStreamInterface
{
    public function getId(): int;

    public function getConnection(): MultiplexedConnectionInterface;

    public function isBidirectional(): bool;

    public function isLocallyInitiated(): bool;

    /** Направление доступно и ещё не завершено. */
    public function canSend(): bool;

    public function canReceive(): bool;

    /**
     * Принимает префикс данных длиной от 0 до strlen($data).
     * Ноль при непустых данных означает backpressure, а не потерю байтов.
     * Вызывающий сохраняет непринятый хвост до уведомления о готовности.
     * Закрытое или недоступное направление должно отвергать операцию исключением.
     */
    public function write(string $data): int;

    /** Читает не более $maxBytes; null означает EOF после всех принятых байтов. */
    public function read(int $maxBytes): ?string;

    /** Число принятых, но ещё не прочитанных байтов. */
    public function getReadableBytes(): int;

    /** Текущая доступная ёмкость локальной очереди записи. */
    public function getWritableBytes(): int;

    /**
     * Callback получает поток. null снимает подписку.
     * Событие readable означает доступные байты, EOF или ошибку направления.
     * Уведомления не должны повторяться бесконечно без изменения состояния.
     *
     * @param (Closure(MultiplexedStreamInterface):void)|null $callback
     */
    public function onReadable(?Closure $callback): void;

    /** @param (Closure(MultiplexedStreamInterface):void)|null $callback */
    public function onWritable(?Closure $callback): void;

    /** Завершает только запись после всех ранее принятых байтов (FIN). */
    public function finish(): void;

    /** Прерывает направление записи с кодом ошибки приложения (RESET_STREAM). */
    public function reset(int $applicationErrorCode = 0): void;

    /** Прекращает приём и запрашивает остановку удалённой записи (STOP_SENDING). */
    public function stopReceiving(int $applicationErrorCode = 0): void;
}
