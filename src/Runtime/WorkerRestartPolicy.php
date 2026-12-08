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

namespace localzet\Server\Runtime;

/**
 * Политика аварийного перезапуска логических worker-слотов.
 *
 * Не создаёт процессы, не отправляет сигналы и не обращается к часам ОС:
 * supervisor передаёт текущее время и исполняет сформированный план.
 * Формат записей соответствует существующему status --json.
 *
 * @internal
 */
final class WorkerRestartPolicy
{
    /**
     * @param array{failures:int,last_crash:float}|null $previous
     * @return array{failures:int,last_crash:float,delay:float}
     */
    public static function afterCrash(?array $previous, float $runtime, float $stableTime, float $baseDelay, float $maxDelay, float $now): array
    {
        $failures = $runtime >= $stableTime ? 1 : min(30, ($previous['failures'] ?? 0) + 1);
        $base = max(0.0, $baseDelay);
        $cap = max($base, $maxDelay);
        $delay = $base <= 0.0 ? 0.0 : min($cap, $base * (2 ** min(20, $failures - 1)));

        return ['failures' => $failures, 'last_crash' => $now, 'delay' => $delay];
    }

    /**
     * Один логический слот не должен иметь несколько отложенных запусков.
     * При повторном планировании сохраняем только актуальный план слота.
     *
     * @param list<array{server_id:int,logical_id:int,due_at:float,delay:float,failures:int}> $pending
     * @param array{server_id:int,logical_id:int,due_at:float,delay:float,failures:int} $restart
     * @return list<array{server_id:int,logical_id:int,due_at:float,delay:float,failures:int}>
     */
    public static function enqueue(array $pending, array $restart): array
    {
        $pending = self::removeSlot($pending, $restart['server_id'], $restart['logical_id']);
        $pending[] = $restart;
        return $pending;
    }

    /**
     * @param list<array{server_id:int,logical_id:int,due_at:float,delay:float,failures:int}> $pending
     * @return list<array{server_id:int,logical_id:int,due_at:float,delay:float,failures:int}>
     */
    public static function removeSlot(array $pending, int $serverId, int $logicalId): array
    {
        return array_values(array_filter(
            $pending,
            static fn (array $item): bool => $item['server_id'] !== $serverId || $item['logical_id'] !== $logicalId,
        ));
    }

    /**
     * Делит очередь на готовые и будущие запуски, сохраняя порядок.
     * Просроченный план для исчезнувшего сервера или занятого слота
     * окончательно отбрасывается самим supervisor-ом.
     *
     * @param list<array{server_id:int,logical_id:int,due_at:float,delay:float,failures:int}> $pending
     * @return array{due:list<array{server_id:int,logical_id:int,due_at:float,delay:float,failures:int}>,remaining:list<array{server_id:int,logical_id:int,due_at:float,delay:float,failures:int}>}
     */
    public static function partition(array $pending, float $now): array
    {
        $due = [];
        $remaining = [];
        foreach ($pending as $restart) {
            if ($restart['due_at'] <= $now) {
                $due[] = $restart;
            } else {
                $remaining[] = $restart;
            }
        }
        return ['due' => $due, 'remaining' => $remaining];
    }
}
