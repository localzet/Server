<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

namespace Localzet\Server\Native;

/** @phpstan-type Http3Event array<string, mixed> */
final class Http3Endpoint
{
    /** @param array<string, int|string> $options */
    public function __construct(array $options)
    {
    }

    /** Начинает исходящий HTTP/3 handshake при client=1; ALPN всегда h3. */
    public function connect(string $remoteAddress, string $localAddress, string $serverName): int
    {
    }

    public function receive(string $datagram, string $remoteAddress, string $localAddress): void
    {
    }

    /** @return list<array<string, mixed>> */
    public function pollEvents(): array
    {
    }

    /** Начинает проверку нового локального пути; true не означает успешную миграцию. */
    public function migrateLocalAddress(int $connectionId, string $localAddress): bool
    {
    }

    /** @param array<string, string|list<string>> $headers */
    public function submitRequest(int $connectionId, string $method, string $authority, string $path, array $headers, string $body, bool $streaming = false, bool $streamResponse = false): ?int
    {
    }

    /** Принимает не более одного ограниченного блока; 0 означает backpressure. */
    public function writeRequestBody(int $connectionId, int $streamId, string $data): int
    {
    }

    /** Запрашивает FIN после последнего принятого блока. */
    public function finishRequestBody(int $connectionId, int $streamId): void
    {
    }

    /** Возвращает receive credit фактически обработанных response_data. */
    public function consumeResponseBody(int $connectionId, int $streamId, int $bytes): void
    {
    }

    /** true означает отмену без последующего terminal event для этого запроса. */
    public function cancelRequest(int $connectionId, int $streamId): bool
    {
    }

    /** @param array<string, string|list<string>> $headers */
    public function submitResponse(int $connectionId, int $streamId, int $status, array $headers, string $body): void
    {
    }

    /** @return list<array{address: string, datagram: string, local_address?: string}> */
    public function drainOutput(): array
    {
    }

    /** @return array{connections:int,active_cids:int,initial_aliases:int} */
    public function getRoutingStats(): array
    {
    }

    public function beginDrain(): void
    {
    }

    public function hasPendingDrain(): bool
    {
    }

    public function nextTimeout(): ?float
    {
    }

    public function handleTimeout(): void
    {
    }

    public function closeConnection(int $connectionId): void
    {
    }
}


/** Экспериментальный raw QUIC endpoint с буферизацией потока до FIN. */
final class QuicEndpoint
{
    /** @param array<string,int|string> $options */
    public function __construct(array $options)
    {
    }

    public function receive(string $datagram, string $remoteAddress, string $localAddress): void
    {
    }

    /** @return list<array<string,mixed>> */
    public function pollEvents(): array
    {
    }

    /** @return list<array{address:string,datagram:string,local_address?:string}> */
    public function drainOutput(): array
    {
    }

    /** Начинает исходящий handshake; ready только после события connected. */
    public function connect(string $remoteAddress, string $localAddress, string $serverName): int
    {
    }

    /** Консервативный предел payload; 0 означает отсутствие поддержки. */
    /** @param resource $socket */
    public static function markBrokerSocketCloseOnExec($socket): void
    {
    }

    public static function configurePmtuSocket($socket): void
    {
    }

    /** @param resource $socket */
    public static function sendUdpPacket($socket, string $address, string $data, bool $toleratePathErrors = false): int|false|null
    {
    }

    /** @param resource $socket */
    public static function connectScopedUdpSocket($socket, string $address): string
    {
    }

    /** @param resource $socket @return array{address:string,datagram:string}|null */
    public static function receiveUdpPacket($socket): ?array
    {
    }

    public static function supportsUdpDualStack(): bool
    {
    }

    /** @param resource $socket */
    public static function configureUdpPacketInfo($socket, bool $enabled): void
    {
    }

    /**
     * @param resource $socket
     * @return array{address:string,datagram:string,local_address:string,interface_index:int}|null
     */
    public static function receiveUdpPacketInfo($socket, bool $allowScoped = false): ?array
    {
    }

    /** @param resource $socket */
    public static function sendUdpPacketFrom($socket, string $address, string $data, string $localAddress, int $interfaceIndex = 0, bool $toleratePathErrors = false): int|false|null
    {
    }

    /** @param resource $socket */
    public static function configureUdpErrorQueue($socket, bool $enabled): void
    {
    }

    /**
     * @param resource $socket
     * @return list<array{address:?string,errno:int,origin:int,type:int,code:int,packet_too_big:bool,mtu:?int}>
     */
    public static function pollUdpErrors($socket, int $maxEvents = 32): array
    {
    }

    /** Запускает проверку нового локального пути; true не означает завершение миграции. */
    public function migrateLocalAddress(int $connectionId, string $localAddress): bool
    {
    }

    /** Маршрут по серверному CID или первоначальному v1 Initial; null — отбросить пакет. */
    public static function routePacket(string $datagram, string $key, int $workerCount, ?string $acceptingWorkers = null): ?int
    {
    }

    public static function supportsLocalAddressMetadata(): bool
    {
    }

    public static function supportsPeerIpMigration(): bool
    {
    }

    public static function supportsRebinding(): bool
    {
    }

    public function getPathMaxUdpPayloadSize(int $connectionId): int
    {
    }

    public function getMaxDatagramSize(int $connectionId): int
    {
    }

    /** true означает принятие пакета encoder-ом, а не доставку peer-у. */
    public function sendDatagram(int $connectionId, string $data): bool
    {
    }

    /** Положительный ID возрастает после каждого принятого tracked DATAGRAM. */
    public function sendTrackedDatagram(int $connectionId, string $data, int $datagramId): bool
    {
    }

    public function openStream(int $connectionId, bool $bidirectional = true): ?int
    {
    }

    public function submitStream(int $connectionId, int $streamId, string $data): void
    {
    }

    /** Принимает префикс данных; 0 означает временное отсутствие ёмкости. */
    public function writeStream(int $connectionId, int $streamId, string $data): int
    {
    }

    public function finishStream(int $connectionId, int $streamId): void
    {
    }

    public function resetStream(int $connectionId, int $streamId, int $applicationErrorCode = 0): void
    {
    }

    public function stopReceiving(int $connectionId, int $streamId, int $applicationErrorCode = 0): void
    {
    }

    /** Возвращает кредит за фактически прочитанные байты в manual режиме. */
    public function consumeStream(int $connectionId, int $streamId, int $bytes): void
    {
    }

    public function getWritableBytes(int $connectionId, int $streamId): int
    {
    }

    public function abortConnection(int $connectionId, int $applicationErrorCode = 0): void
    {
    }

    /** @return array{connections:int,active_cids:int,initial_aliases:int} */
    public function getRoutingStats(): array
    {
    }

    public function beginDrain(): void
    {
    }

    public function hasPendingDrain(): bool
    {
    }

    public function nextTimeout(): ?float
    {
    }

    public function handleTimeout(): void
    {
    }

    public function closeConnection(int $connectionId): void
    {
    }
}
