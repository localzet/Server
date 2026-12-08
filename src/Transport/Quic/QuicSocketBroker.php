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

use Closure;
use InvalidArgumentException;
use localzet\Server\Events\EventInterface;
use localzet\Server\Transport\DatagramSocketIo;
use Localzet\Server\Native\QuicEndpoint;
use Throwable;
use UnexpectedValueException;

/**
 * Единственный читатель UDP listener-а. Вход распределяется по CID,
 * выход всех worker-ов отправляется с исходного listener socket.
 * Нет состояния QUIC/TLS и неограниченных очередей в broker-е.
 *
 * @internal
 */
final class QuicSocketBroker
{
    private bool $started = false;
    private bool $closed = false;
    private readonly int $ownerPid;
    private ?int $errorTimer = null;
    private bool $pollingErrors = false;
    private float $nextErrorPoll = 0.0;
    public int $udpErrors = 0;
    public int $packetTooBig = 0;
    /** @var list<QuicIpcChannel|null> */
    private array $channels;
    private string $acceptingWorkers;
    private bool $admissionsStopped = false;
    public int $forwarded = 0;
    public int $sent = 0;
    public int $dropped = 0;
    public int $malformed = 0;

    /**
     * @param resource $socket
     * @param list<QuicIpcChannel|null> $channels Фиксированные worker IDs 0..N-1.
     * @param Closure(Throwable):void $onError
     * @param null|Closure(array<string,mixed>):void $onUdpError
     */
    public function __construct(
        private $socket,
        private readonly EventInterface $loop,
        array $channels,
        private readonly string $routingKey,
        private readonly Closure $onError,
        bool $pmtuSocket = false,
        private readonly ?Closure $onUdpError = null,
        private readonly bool $packetInfo = false,
        private readonly bool $allowScoped = false,
    ) {
        $this->ownerPid = (int)getmypid();
        if (!is_resource($socket) || !array_is_list($channels) || count($channels) < 1
            || count($channels) > 65536 || strlen($routingKey) !== 32
            || !method_exists(QuicEndpoint::class, 'routePacket')
            || (new \ReflectionMethod(QuicEndpoint::class, 'routePacket'))->getNumberOfParameters() < 4) {
            throw new InvalidArgumentException('Invalid QUIC broker configuration.');
        }
        $this->channels = $channels;
        $this->acceptingWorkers = implode('', array_map(static fn (?QuicIpcChannel $channel): string => $channel === null ? "\0" : "\1", $channels));
        // Wildcard допускается только с явным source-aware UDP transport.
        $local = stream_socket_get_name($socket, false);
        if (!is_string($local)) {
            throw new InvalidArgumentException('QUIC broker requires a bound UDP socket.');
        }
        QuicIpcChannel::encode($local, '');
        $host = trim(substr($local, 0, (int)strrpos($local, ':')), '[]');
        $packed = inet_pton($host);
        if ($packed === false || (!$this->packetInfo && $packed === str_repeat("\0", strlen($packed)))
            || $packed === inet_pton('::ffff:0.0.0.0') || !stream_set_blocking($socket, false)) {
            throw new InvalidArgumentException('QUIC broker requires a concrete nonblocking UDP address.');
        }
        if ($this->allowScoped && (!$this->packetInfo || $packed !== inet_pton('::')
            || (new \ReflectionMethod(QuicEndpoint::class, 'receiveUdpPacketInfo'))->getNumberOfParameters() < 2)) {
            throw new InvalidArgumentException('Scoped QUIC broker requires IPv6 wildcard PKTINFO.');
        }
        if ($this->packetInfo) {
            QuicEndpoint::configureUdpPacketInfo($socket, true);
        }
        if ($pmtuSocket) {
            QuicUdpSocket::requireSupport();
            QuicEndpoint::configurePmtuSocket($socket);
        }
        if ($this->onUdpError !== null) {
            QuicUdpSocket::requireErrorQueueSupport();
            QuicEndpoint::configureUdpErrorQueue($socket, true);
        }
    }

    /**
     * Ограниченный опрос error queue на UDP descriptor master-а.
     * Запись диагностическая, не привязана к CID или IPC worker-у.
     * Резервный опрос не чаще 50 мс, readable событие позволяет читать сразу.
     */
    public function pollUdpErrors(bool $readable = false): void
    {
        if ($this->closed || $this->ownerPid !== (int)getmypid()
            || $this->onUdpError === null || $this->pollingErrors) {
            return;
        }
        $now = microtime(true);
        if (!$readable && $now < $this->nextErrorPoll) {
            return;
        }
        $this->nextErrorPoll = $now + 0.05;
        $this->pollingErrors = true;
        try {
            foreach (QuicEndpoint::pollUdpErrors($this->socket, 32) as $record) {
                if ($this->closed) {
                    break;
                }
                ++$this->udpErrors;
                if ($record['packet_too_big']) {
                    ++$this->packetTooBig;
                }
                ($this->onUdpError)($record);
            }
        } catch (Throwable $error) {
            ($this->onError)($error);
        } finally {
            $this->pollingErrors = false;
        }
    }

    /** @return array{forwarded:int,sent:int,dropped:int,malformed:int,udp_errors:int,packet_too_big:int} */
    public function statistics(): array
    {
        return [
            'forwarded' => $this->forwarded,
            'sent' => $this->sent,
            'dropped' => $this->dropped,
            'malformed' => $this->malformed,
            'udp_errors' => $this->udpErrors,
            'packet_too_big' => $this->packetTooBig,
        ];
    }

    public function start(): void
    {
        if ($this->started || $this->closed) {
            throw new InvalidArgumentException('QUIC broker is single-use.');
        }
        $this->started = true;
        try {
            if ($this->onUdpError !== null) {
                $this->errorTimer = $this->loop->repeat(0.05, $this->pollUdpErrors(...));
            }
            $this->loop->onReadable($this->socket, $this->readUdp(...));
            foreach ($this->channels as $channel) {
                if ($channel !== null) {
                    $this->loop->onReadable($channel->socket(), fn () => $this->readWorker($channel));
                }
            }
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    /**
     * В master нет event loop: supervisor собирает descriptors всех broker-ов
     * в один stream_select. Список обновляется после reap/fork.
     * @return list<resource>
     */
    public function readableSockets(): array
    {
        if ($this->closed || $this->started) {
            return [];
        }
        $sockets = [$this->socket];
        foreach ($this->channels as $channel) {
            if ($channel !== null) {
                $sockets[] = $channel->socket();
            }
        }
        return $sockets;
    }

    /** @param resource $socket */
    public function dispatchReadable($socket): void
    {
        if ($this->closed || $this->started) {
            return;
        }
        if ($socket === $this->socket) {
            $this->readUdp();
            return;
        }
        foreach ($this->channels as $channel) {
            if ($channel !== null && $channel->socket() === $socket) {
                $this->readWorker($channel);
                return;
            }
        }
    }

    /** Меняем только слот, а не число worker-ов или routing key поколения. */
    public function setChannel(int $worker, ?QuicIpcChannel $channel): void
    {
        if ($this->closed || $this->started || !array_key_exists($worker, $this->channels)) {
            throw new InvalidArgumentException('Cannot replace QUIC broker slot.');
        }
        $this->channels[$worker] = $channel;
        $this->acceptingWorkers[$worker] = $channel !== null && !$this->admissionsStopped ? "\1" : "\0";
    }

    /** Прекращаем только admission; CID существующих соединений остаются привязаны к слоту. */
    public function drainWorker(int $worker): void
    {
        if (array_key_exists($worker, $this->channels)) {
            $this->acceptingWorkers[$worker] = "\0";
        }
    }

    public function stopAdmissions(): void
    {
        $this->admissionsStopped = true;
        $this->acceptingWorkers = str_repeat("\0", count($this->channels));
    }

    private function readUdp(): void
    {
        try {
            $this->pollUdpErrors(true);
            for ($i = 0; $i < 32 && !$this->closed; ++$i) {
                $packet = $this->packetInfo
                    ? ($this->allowScoped ? QuicEndpoint::receiveUdpPacketInfo($this->socket, true) : QuicEndpoint::receiveUdpPacketInfo($this->socket))
                    : ($this->onUdpError !== null
                        ? QuicEndpoint::receiveUdpPacket($this->socket)
                        : DatagramSocketIo::receive($this->socket));
                if ($packet === null) {
                    break;
                }
                $worker = QuicEndpoint::routePacket($packet['datagram'], $this->routingKey, count($this->channels), $this->acceptingWorkers);
                if ($worker === null || $this->channels[$worker] === null
                    || !$this->channels[$worker]->send($packet['address'], $packet['datagram'], $packet['local_address'] ?? null)) {
                    ++$this->dropped;
                } else {
                    ++$this->forwarded;
                }
            }
        } catch (Throwable $error) {
            ($this->onError)($error);
        }
    }

    private function readWorker(QuicIpcChannel $channel): void
    {
        try {
            for ($i = 0; $i < 32 && !$this->closed; ++$i) {
                try {
                    $packet = $channel->receive();
                } catch (UnexpectedValueException) {
                    ++$this->malformed;
                    continue;
                }
                if ($packet === null) {
                    break;
                }
                // При EAGAIN/EMSGSIZE теряем отдельную датаграмму, а не весь worker.
                if ($this->packetInfo !== isset($packet['local_address'])
                    || (!$this->allowScoped && (str_contains($packet['address'], '%')
                        || str_contains($packet['local_address'] ?? '', '%')))) {
                    ++$this->malformed;
                    continue;
                }
                try {
                    $written = $this->packetInfo
                        ? QuicEndpoint::sendUdpPacketFrom($this->socket, $packet['address'], $packet['datagram'], $packet['local_address'], 0, true)
                        : QuicEndpoint::sendUdpPacket($this->socket, $packet['address'], $packet['datagram'], true);
                } catch (\ValueError) {
                    // Неверный source/port из IPC не блокирует обработку следующих кадров.
                    ++$this->malformed;
                    continue;
                }
                if ($written === null || $written === false) {
                    ++$this->dropped;
                } else {
                    ++$this->sent;
                }
            }
        } catch (Throwable $error) {
            ($this->onError)($error);
        }
    }

    /** Снимаем watchers; descriptor закрывает владелец. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        // После fork это тот же open-file description. Child закрывает лишь
        // свою ссылку, не меняет socket options и не снимает master watchers.
        if ($this->ownerPid !== (int)getmypid()) {
            return;
        }
        if ($this->errorTimer !== null) {
            $this->loop->offRepeat($this->errorTimer);
            $this->errorTimer = null;
        }
        if ($this->onUdpError !== null && is_resource($this->socket)) {
            try {
                QuicEndpoint::configureUdpErrorQueue($this->socket, false);
            } catch (Throwable $error) {
                ($this->onError)($error);
            }
        }
        if ($this->packetInfo && is_resource($this->socket)) {
            try {
                QuicEndpoint::configureUdpPacketInfo($this->socket, false);
            } catch (Throwable $error) {
                ($this->onError)($error);
            }
        }
        if ($this->started) {
            $this->loop->offReadable($this->socket);
            foreach ($this->channels as $channel) {
                if ($channel !== null) {
                    $this->loop->offReadable($channel->socket());
                }
            }
        }
    }
}
