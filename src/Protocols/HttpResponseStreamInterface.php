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

/** Неблокирующая запись HTTP-ответа; write принимает только помещающийся префикс. */
interface HttpResponseStreamInterface
{
    /** Возвращает число принятых байтов; ноль означает backpressure. */
    public function write(string $data): int;

    /** Вызывается, когда транспорт снова принимает данные. */
    public function onWritable(?Closure $callback): void;

    /** Завершает тело и при поддержке протокола добавляет trailers. */
    public function finish(array $trailers = []): bool;

    /** Прекращает передачу, например после reset/close удалённой стороны. */
    public function cancel(): void;

    public function isComplete(): bool;
}
