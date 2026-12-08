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
 * Формирует последовательность замены воркеров из снимка PID-ов.
 *
 * Не выполняет fork, waitpid или отправку сигналов: supervisor управляет
 * процессами, а политика исключает устаревшие задачи и выбирает следующий слот.
 *
 * @internal
 */
final class RollingReloadPolicy
{
    /**
     * @param array<int,array<int,int>> $pidMap
     * @param array<int,bool> $reloadable
     * @return list<array{server_id:int,pid:int,graceful:bool}>
     */
    public static function plan(array $pidMap, array $reloadable, bool $graceful): array
    {
        $queue = [];
        foreach ($pidMap as $serverId => $pids) {
            if (!($reloadable[$serverId] ?? false)) {
                continue;
            }
            foreach ($pids as $pid) {
                $queue[] = ['server_id' => $serverId, 'pid' => $pid, 'graceful' => $graceful];
            }
        }
        return $queue;
    }

    /**
     * Выбирает ровно один ещё существующий процесс. PID, уже заменённые
     * после самостоятельного выхода или аварии, пропускаются.
     *
     * @param list<array{server_id:int,pid:int,graceful:bool}> $queue
     * @param array<int,array<int,int>> $pidMap
     * @return array{next:array{server_id:int,pid:int,graceful:bool}|null,remaining:list<array{server_id:int,pid:int,graceful:bool}>}
     */
    public static function takeNext(array $queue, array $pidMap): array
    {
        foreach ($queue as $index => $item) {
            if (isset($pidMap[$item['server_id']][$item['pid']])) {
                return ['next' => $item, 'remaining' => array_slice($queue, $index + 1)];
            }
        }
        return ['next' => null, 'remaining' => []];
    }

    /**
     * @param list<array{server_id:int,pid:int,graceful:bool}> $queue
     * @return list<array{server_id:int,pid:int,graceful:bool}>
     */
    public static function removeExited(array $queue, int $pid): array
    {
        return array_values(array_filter($queue, static fn (array $item): bool => $item['pid'] !== $pid));
    }

    /**
     * Не меняет публичный формат status --json. PHP_FLOAT_MAX отмечает
     * уже отправленный SIGKILL до получения waitpid для того же процесса.
     *
     * @param array{server_id:int,pid:int,graceful:bool,started_at:float}|null $current
     */
    public static function gracefulDeadlineExpired(?array $current, float $now, float $timeout): bool
    {
        return $current !== null
            && $current['graceful']
            && $current['started_at'] !== PHP_FLOAT_MAX
            && $now - $current['started_at'] >= $timeout;
    }
}
