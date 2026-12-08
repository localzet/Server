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
 * Упорядоченный поток байтов: TCP, TLS поверх TCP или Unix stream.
 * Границы вызовов send() не являются границами сообщений на принимающей стороне.
 */
interface ByteStreamInterface extends EndpointInterface
{
    /**
     * При raw=true данные передаются без прикладного кодека.
     * true — весь блок записан в сокет, null — принят без гарантии немедленной
     * записи (или кодек не произвёл байтов), false — отказ отправки.
     * После false поток может быть уже закрыт; повтор всей операции небезопасен.
     */
    public function send(mixed $data, bool $raw = false): ?bool;

    /** Запрещает дальнейший приём до возобновления чтения. */
    public function pauseRecv(): void;

    public function resumeRecv(): void;

    /** Число байтов в очереди пользовательского пространства, без очереди ядра ОС. */
    public function getSendBufferQueueSize(): int;

    public function getRecvBufferQueueSize(): int;

    /** Завершает запись после отправки очереди; точный lifecycle зависит от транспорта. */
    public function end(mixed $data = null, bool $raw = false): void;

    /** Немедленно освобождает транспорт, не дожидаясь отправки очереди. */
    public function destroy(): void;
}
