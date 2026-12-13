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

/** Неблокирующее чтение тела HTTP-запроса с управлением backpressure. */
interface HttpBodyStreamInterface
{
    /**
     * Возвращает доступный префикс, пустую строку при временном отсутствии данных и null после EOF.
     */
    public function read(int $maxBytes): ?string;

    /** Вызывается, когда доступны новые данные, EOF или ошибка потока. */
    public function onReadable(?Closure $callback): void;

    /** Отменяет приём тела и освобождает его очередь. */
    public function cancel(): void;

    public function isComplete(): bool;

    public function isCancelled(): bool;
}
