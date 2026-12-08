<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

namespace localzet\Server\Transport;

use RuntimeException;

/**
 * Неблокирующие операции над UDP-сокетом PHP.
 *
 * Не владеет ресурсом, не управляет watchers и не интерпретирует протокол.
 * null означает отсутствие готовой датаграммы либо временную недоступность
 * записи; пустая датаграмма является корректным результатом длины 0.
 */
final class DatagramSocketIo
{
    private const MAX_DATAGRAM_BYTES = 65535;

    /**
     * @param resource $socket
     * @return array{address:string,datagram:string}|null
     */
    public static function receive($socket): ?array
    {
        $remote = '';
        $warning = null;
        $datagram = self::captureWarning(
            static function () use ($socket, &$remote) {
                return stream_socket_recvfrom($socket, self::MAX_DATAGRAM_BYTES, 0, $remote);
            },
            $warning,
        );
        if (!is_string($datagram) || $remote === '') {
            if ($warning !== null && !self::isWouldBlock($warning)) {
                throw new RuntimeException('Unable to receive a UDP datagram: ' . $warning);
            }
            return null;
        }
        return ['address' => $remote, 'datagram' => $datagram];
    }

    /**
     * @param resource $socket
     * @return int|null Число записанных байтов или null при would-block.
     */
    public static function send($socket, string $address, string $datagram): ?int
    {
        $warning = null;
        $sent = self::captureWarning(
            static fn () => stream_socket_sendto($socket, $datagram, 0, $address),
            $warning,
        );
        if ($sent === false && ($warning === null || self::isWouldBlock($warning))) {
            return null;
        }
        if (!is_int($sent) || $sent !== strlen($datagram)) {
            throw new RuntimeException('Unable to send a UDP datagram: ' . ($warning ?? 'partial datagram write.'));
        }
        return $sent;
    }

    /**
     * Сохраняет границы датаграмм и оставляет первый неотправленный пакет
     * в очереди. Счётчик учитывает только полные успешные записи.
     *
     * @param resource $socket
     * @param callable(int):void $onSent
     * @param null|callable(resource,string,string):(int|false|null) $sender Специализированная отправка: false означает явный drop.
     * @param null|callable(int):void $onDropped Учёт отброшенных байтов.
     * @param null|callable(array{address:string,datagram:string,local_address?:string}):(?resource) $resolveSocket
     * @param null|callable(resource,array{address:string,datagram:string,local_address?:string}):(int|false|null) $packetSender
     * @return bool Очередь полностью обработана.
     */
    public static function flush($socket, DatagramOutputQueue $queue, callable $onSent, ?callable $sender = null, ?callable $onDropped = null, ?callable $resolveSocket = null, ?callable $packetSender = null): bool
    {
        while (($packet = $queue->peek()) !== null) {
            $target = $resolveSocket === null ? $socket : $resolveSocket($packet);
            // Устаревший путь не должен блокировать FIFO или использовать другой сокет.
            $sent = $target === null ? false : ($packetSender !== null
                ? $packetSender($target, $packet)
                : ($sender === null
                    ? self::send($target, $packet['address'], $packet['datagram'])
                    : $sender($target, $packet['address'], $packet['datagram'])));
            if ($sent === false) {
                $queue->discard();
                if ($onDropped !== null) {
                    $onDropped(strlen($packet['datagram']));
                }
                continue;
            }
            if ($sent === null) {
                return false;
            }
            $queue->acknowledge($sent);
            $onSent($sent);
        }
        return true;
    }

    /** @param callable():mixed $operation */
    private static function captureWarning(callable $operation, ?string &$warning): mixed
    {
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            if ($severity !== E_WARNING) {
                return false;
            }
            $warning = $message;
            return true;
        });
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    private static function isWouldBlock(string $warning): bool
    {
        $warning = strtolower($warning);
        foreach ([
            'temporarily unavailable',
            'operation would block',
            'would block',
            'try again',
            'eagain',
            'ewouldblock',
        ] as $pattern) {
            if (str_contains($warning, $pattern)) {
                return true;
            }
        }
        return false;
    }
}
