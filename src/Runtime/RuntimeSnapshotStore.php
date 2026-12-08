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
 * Файловое хранилище runtime-снимков и атомарная публикация состояния.
 * Не отправляет сигналы и не управляет процессами.
 *
 * @internal
 */
final class RuntimeSnapshotStore
{
    /** Публикует готовый файл одним rename, не оставляя частично записанный снимок. */
    public static function writeAtomically(string $file, string $contents, int $mode): void
    {
        $directory = dirname($file);
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }

        $tmp = $directory . DIRECTORY_SEPARATOR . '.' . basename($file) . '.' . bin2hex(random_bytes(12)) . '.tmp';
        $handle = @fopen($tmp, 'x');
        if (!is_resource($handle)) {
            return;
        }

        try {
            // До публикации файл должен иметь ожидаемые права доступа.
            if (!@chmod($tmp, $mode)) {
                return;
            }
            $length = strlen($contents);
            $offset = 0;
            while ($offset < $length) {
                $written = @fwrite($handle, substr($contents, $offset));
                if ($written === false || $written === 0) {
                    return;
                }
                $offset += $written;
            }
            if (!@fflush($handle)) {
                return;
            }
            fclose($handle);
            $handle = null;
            @rename($tmp, $file);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            @unlink($tmp);
        }
    }

    /** @return array<mixed>|null */
    public static function readJson(string $file): ?array
    {
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /** Проверяет принадлежность снимка конкретному master-процессу. */
    public static function matchesMaster(?array $snapshot, int $masterPid): bool
    {
        return $masterPid > 0 && ($snapshot['master_pid'] ?? null) === $masterPid;
    }

    /**
     * Проверяет идентичность воркера и, при необходимости, свежесть снимка.
     * Heartbeat без деталей не удовлетворяет запросу connections.
     */
    public static function matchesWorker(?array $snapshot, int $masterPid, int $pid, bool $includeConnections = false, ?float $requestedAt = null): bool
    {
        return self::matchesMaster($snapshot, $masterPid)
            && ($snapshot['pid'] ?? null) === $pid
            && $pid > 0
            && (!$includeConnections || is_array($snapshot['connection_details'] ?? null))
            && ($requestedAt === null || (is_numeric($snapshot['updated_at'] ?? null) && (float)$snapshot['updated_at'] >= $requestedAt));
    }
}
