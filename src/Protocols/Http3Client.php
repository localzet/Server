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
use InvalidArgumentException;
use localzet\Server\Events\EventInterface;
use localzet\Server\Transport\DatagramSocketIo;
use localzet\Server\Transport\DatagramTransportRuntime;
use localzet\Server\Transport\Quic\QuicAddress;
use Localzet\Server\Native\Http3Endpoint;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Асинхронный HTTP/3-клиент для одного проверенного TLS origin.
 * Владеет UDP-сокетом, watchers и таймерами; пакетная очередь общая с сервером.
 * DNS разрешает вызывающая сторона. Экземпляр одноразовый, без retry.
 */
final class Http3Client
{
    private readonly string $remoteAddress;
    private ?Http3Endpoint $endpoint;
    private ?DatagramTransportRuntime $runtime = null;
    /** @var array<string,resource> */
    private array $sockets = [];
    private ?string $localAddress = null;
    private ?string $candidateAddress = null;
    private readonly bool $migrationEnabled;
    private ?int $connectionId = null;
    private ?int $handshakeTimer = null;
    /** @var array<int,array{callback:Closure(?Http3ClientResponse,?Throwable):void,timer:int,headers:?Closure,data:?Closure,writable:?Closure,upload:bool}> */
    private array $pending = [];
    private bool $started = false;
    private bool $connected = false;
    private ?string $goawayBoundary = null;
    private readonly int $maxRequests;
    private int $submittedRequests = 0;
    private bool $closing = false;
    private bool $closed = false;
    private bool $errorReported = false;
    public int $bytesRead = 0;
    public int $bytesWritten = 0;

    /** @var (Closure(Http3Client):void)|null */
    public ?Closure $onConnect = null;
    /** @var (Closure(Http3Client,string):void)|null */
    public ?Closure $onClose = null;
    /** @var (Closure(Http3Client,string):void)|null */
    public ?Closure $onGoaway = null;
    /** @var (Closure(Http3Client):void)|null */
    public ?Closure $onIdle = null;
    /** @var (Closure(Http3Client,string,bool):void)|null */
    public ?Closure $onMigration = null;
    /** @var (Closure(Throwable):void)|null */
    public ?Closure $onError = null;

    /** @param array<string,int|string> $options */
    public function __construct(
        string $remoteAddress,
        private readonly string $serverName,
        array $options,
        private readonly EventInterface $loop,
        private readonly float $handshakeTimeout = 10.0,
    ) {
        $remote = QuicAddress::parse($remoteAddress);
        if ($remote->scopeId !== 0 || $remote->packed === str_repeat("\0", strlen($remote->packed))
            || $remote->packed === inet_pton('::ffff:0.0.0.0')
            || !is_finite($handshakeTimeout) || $handshakeTimeout <= 0) {
            throw new InvalidArgumentException('Invalid HTTP/3 client address or handshake timeout.');
        }
        $this->remoteAddress = (string)$remote;
        $allowed = ['ca_file', 'max_streams', 'max_header_bytes', 'max_header_count',
            'max_body_bytes', 'max_buffer_bytes', 'idle_timeout_ms', 'max_output_bytes', 'client_migration'];
        foreach (array_keys($options) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new InvalidArgumentException("Unknown HTTP/3 client option {$key}.");
            }
        }
        if (!class_exists(Http3Endpoint::class) || !method_exists(Http3Endpoint::class, 'connect')
            || !method_exists(Http3Endpoint::class, 'submitRequest')
            || !method_exists(Http3Endpoint::class, 'cancelRequest')
            || !method_exists(Http3Endpoint::class, 'consumeResponseBody')
            || !method_exists(Http3Endpoint::class, 'writeRequestBody')
            || !method_exists(Http3Endpoint::class, 'finishRequestBody')) {
            throw new LogicException('Native HTTP/3 client extension is unavailable or outdated.');
        }
        $migration = $options['client_migration'] ?? 0;
        if ($migration !== 0 && $migration !== 1) {
            throw new InvalidArgumentException('client_migration must be integer 0 or 1.');
        }
        $this->migrationEnabled = $migration === 1;
        if ($this->migrationEnabled && !method_exists(Http3Endpoint::class, 'migrateLocalAddress')) {
            throw new LogicException('Native HTTP/3 migration is unavailable.');
        }
        // Нельзя переключить роль, отключить проверку TLS или заменить ALPN.
        $this->endpoint = new Http3Endpoint([
            'client' => 1,
            'max_connections' => 1,
            'max_half_open_connections' => 1,
            'manual_response_credit' => 1,
        ] + $options);
        // Лимит native max_streams учитывает запросы за всю жизнь соединения.
        $this->maxRequests = (int)($options['max_streams'] ?? 100);
    }

    /** Запускает handshake, не дожидаясь ответа peer-а. */
    public function connect(): void
    {
        if ($this->started || $this->closed || $this->endpoint === null) {
            throw new LogicException('HTTP/3 client is single-use.');
        }
        $this->started = true;
        try {
            [$local, $socket] = $this->openPath();
            $this->localAddress = $local;
            $this->runtime = new DatagramTransportRuntime(
                new Http3PacketEngine($this->endpoint),
                $this->loop,
                $socket,
                $local,
                $this->dispatchEvents(...),
                function (int $bytes): void {
                    $this->bytesRead += $bytes;
                },
                function (int $bytes): void {
                    $this->bytesWritten += $bytes;
                },
                $this->fail(...),
                multiPath: $this->migrationEnabled,
            );
            $this->connectionId = $this->endpoint->connect($this->remoteAddress, $local, $this->serverName);
            $this->watchPath($local, $socket);
            $this->handshakeTimer = $this->loop->delay($this->handshakeTimeout, function (): void {
                $this->handshakeTimer = null;
                if (!$this->connected && !$this->closed) {
                    $this->shutdown('handshake_timeout');
                }
            });
            $this->progress();
        } catch (Throwable $error) {
            // До первого события connect ошибки запуска синхронны.
            $this->release();
            throw $error;
        }
    }

    /**
     * Возвращает stream ID либо null при исчерпании кредита peer-а.
     * При null запрос не принят, callback не регистрируется.
     * Таймаут отменяет только собственный HTTP/3 поток, не закрывая соединение.
     *
     * @param array<string,string|list<string>> $headers
     * @param Closure(?Http3ClientResponse,?Throwable):void $onComplete
     * @param null|Closure(int,int,array<string,list<string>>):void $onHeaders
     * @param null|Closure(int,string,string):void $onData Блок и десятичное смещение; credit после возврата callback.
     * @param null|Closure(int):void $onWritable Уведомление об ACK предыдущего блока.
     */
    public function request(
        string $method,
        string $authority,
        string $path,
        array $headers,
        string $body,
        Closure $onComplete,
        float $timeout = 30.0,
        ?Closure $onHeaders = null,
        ?Closure $onData = null,
        bool $streamUpload = false,
        ?Closure $onWritable = null,
    ): ?int {
        if (!$this->isAcceptingRequests() || $this->endpoint === null || $this->connectionId === null) {
            throw new LogicException('HTTP/3 client is not accepting new requests.');
        }
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new InvalidArgumentException('Invalid HTTP/3 request timeout.');
        }
        if (($onHeaders !== null && $onData === null)
            || ($onWritable !== null && !$streamUpload) || ($streamUpload && $body !== '')) {
            throw new InvalidArgumentException('Invalid HTTP/3 streaming callbacks or initial body.');
        }
        try {
            $id = $this->endpoint->submitRequest(
                $this->connectionId,
                $method,
                $authority,
                $path,
                $headers,
                $body,
                $streamUpload,
                $onData !== null
            );
        } catch (RuntimeException $error) {
            // Ошибка после открытия native stream может закрыть соединение.
            $this->fail($error);
            throw $error;
        }
        if ($id === null) {
            return null;
        }
        ++$this->submittedRequests;
        try {
            $timer = $this->loop->delay($timeout, function () use ($id): void {
                if (isset($this->pending[$id])) {
                    $this->cancelPending($id, 'request_timeout');
                }
            });
            $this->pending[$id] = [
                'callback' => $onComplete,
                'timer' => $timer,
                'headers' => $onHeaders,
                'data' => $onData,
                'writable' => $onWritable,
                'upload' => $streamUpload,
            ];
            $this->progress();
        } catch (Throwable $error) {
            // Если регистрация таймера не удалась, принятый native запрос
            // не должен остаться без владельца: закрываем соединение.
            $this->fail($error);
            throw $error;
        }
        return $id;
    }

    /** Принимает префикс блока; непринятый хвост хранит приложение. */
    public function writeRequestBody(int $streamId, string $data): int
    {
        $endpoint = $this->uploadEndpoint($streamId);
        try {
            $accepted = $endpoint->writeRequestBody($this->connectionId, $streamId, $data);
            $this->progress();
            return $accepted;
        } catch (RuntimeException $error) {
            $this->fail($error);
            throw $error;
        }
    }

    /** Запрашивает FIN после последнего принятого байта. */
    public function finishRequestBody(int $streamId): void
    {
        $endpoint = $this->uploadEndpoint($streamId);
        try {
            $endpoint->finishRequestBody($this->connectionId, $streamId);
            $this->progress();
        } catch (RuntimeException $error) {
            $this->fail($error);
            throw $error;
        }
    }

    private function uploadEndpoint(int $streamId): Http3Endpoint
    {
        if (!$this->isConnected() || $this->endpoint === null || $this->connectionId === null
            || !($this->pending[$streamId]['upload'] ?? false)) {
            throw new LogicException('HTTP/3 streaming upload is unavailable.');
        }
        return $this->endpoint;
    }

    /** Отмена локального запроса. true означает вызванный completion callback с ошибкой. */
    public function cancelRequest(int $streamId): bool
    {
        return $this->cancelPending($streamId, 'request_cancelled');
    }

    private function cancelPending(int $id, string $reason): bool
    {
        if (!$this->isConnected() || !isset($this->pending[$id])
            || $this->endpoint === null || $this->connectionId === null) {
            return false;
        }
        try {
            // false: native terminal event уже поставлен в очередь или поток
            // отсутствует. Не подменяем готовый ответ ошибкой отмены.
            if (!$this->endpoint->cancelRequest($this->connectionId, $id)) {
                return false;
            }
            $this->progress();
            $this->complete($id, null, new RuntimeException('HTTP/3 request ended: ' . $reason));
            return true;
        } catch (Throwable $error) {
            $this->fail($error);
            throw $error;
        }
    }

    public function isConnected(): bool
    {
        return $this->connected && !$this->closing && !$this->closed;
    }

    /** GOAWAY прекращает приём новых запросов, но не закрывает транспорт. */
    public function isAcceptingRequests(): bool
    {
        return $this->isConnected() && $this->goawayBoundary === null
            && $this->getRemainingRequestBudget() > 0;
    }

    /** Остаток локального lifetime limit, не транспортный stream credit. */
    public function getRemainingRequestBudget(): int
    {
        return $this->maxRequests - $this->submittedRequests;
    }

    /** Десятичная граница stream ID, включая специальный shutdown notice. */
    public function getGoawayBoundary(): ?string
    {
        return $this->goawayBoundary;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function getPendingRequestCount(): int
    {
        return count($this->pending);
    }

    public function close(): void
    {
        $this->shutdown('local_close');
    }

    private function progress(): void
    {
        $this->runtime?->flushOutput();
        $this->runtime?->refreshTimeout();
    }

    /** @return array{string,resource} */
    private function openPath(?string $bind = null): array
    {
        $context = stream_context_create($bind === null ? [] : ['socket' => ['bindto' => $bind]]);
        $socket = @stream_socket_client('udp://' . $this->remoteAddress, $errno, $error, 0, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($socket)) {
            throw new RuntimeException('Unable to open HTTP/3 UDP socket: ' . $error, $errno);
        }
        try {
            if (!stream_set_blocking($socket, false)) {
                throw new RuntimeException('Unable to configure nonblocking HTTP/3 UDP socket.');
            }
            $local = stream_socket_get_name($socket, false);
            if (!is_string($local) || $local === '') {
                throw new RuntimeException('Unable to determine local HTTP/3 address.');
            }
            $local = (string)QuicAddress::parse($local);
            if (isset($this->sockets[$local])) {
                throw new RuntimeException('HTTP/3 UDP path already exists.');
            }
            $this->sockets[$local] = $socket;
            return [$local, $socket];
        } catch (Throwable $error) {
            fclose($socket);
            throw $error;
        }
    }

    /** @param resource $socket */
    private function watchPath(string $local, $socket): void
    {
        $this->loop->onReadable($socket, function () use ($local, $socket): void {
            if (($this->sockets[$local] ?? null) === $socket) {
                $this->readDatagrams($local);
            }
        });
    }

    private function retirePath(string $local): void
    {
        $this->runtime?->removePath($local);
        $socket = $this->sockets[$local] ?? null;
        unset($this->sockets[$local]);
        if (is_resource($socket)) {
            $this->loop->offReadable($socket);
            fclose($socket);
        }
    }

    public function getLocalAddress(): ?string
    {
        return $this->localAddress;
    }

    /** true означает запуск проверки, а не завершённую миграцию. */
    public function migrate(string $localIp, int $port = 0): bool
    {
        if (!$this->migrationEnabled) {
            throw new LogicException('HTTP/3 client migration is disabled.');
        }
        if (!$this->isConnected() || $this->endpoint === null || $this->runtime === null
            || $this->connectionId === null || $this->candidateAddress !== null) {
            return false;
        }
        $packed = filter_var($localIp, FILTER_VALIDATE_IP) !== false ? inet_pton($localIp) : false;
        if ($packed === false || $port < 0 || $port > 65535
            || $packed === str_repeat("\0", strlen($packed)) || $packed === inet_pton('::ffff:0.0.0.0')
            || (strlen($packed) === 16) !== str_starts_with($this->remoteAddress, '[')) {
            throw new InvalidArgumentException('Migration requires a concrete same-family local IP and valid port.');
        }
        // QuicAddress также отвергает unscoped link-local.
        $address = QuicAddress::fromPacked($packed, $port ?: 1);
        $bind = ($address->family() === 6 ? '[' . $address->ip . ']' : $address->ip) . ':' . $port;
        [$local, $socket] = $this->openPath($bind);
        try {
            $actual = QuicAddress::parse($local);
            if ($actual->packed !== $packed || ($port !== 0 && $actual->port !== $port)) {
                throw new RuntimeException('UDP bind did not select the requested migration address.');
            }
            $this->runtime->addPath($local, $socket);
            $this->candidateAddress = $local;
            $this->watchPath($local, $socket);
            if (!$this->endpoint->migrateLocalAddress($this->connectionId, $local)) {
                $this->candidateAddress = null;
                $this->retirePath($local);
                return false;
            }
        } catch (Throwable $error) {
            $this->candidateAddress = null;
            $this->retirePath($local);
            // Фатальное native событие closed может быть уже в очереди.
            $this->dispatchEvents();
            throw $error;
        }
        try {
            $this->progress();
        } catch (Throwable $error) {
            $this->fail($error);
            throw $error;
        }
        return true;
    }

    private function handleMigration(string $address, bool $success): void
    {
        if ($this->candidateAddress !== $address || $this->localAddress === null) {
            throw new LogicException('Unexpected HTTP/3 migration result.');
        }
        $this->candidateAddress = null;
        if ($success) {
            $previous = $this->localAddress;
            $this->localAddress = $address;
            $this->retirePath($previous);
        } else {
            $this->retirePath($address);
        }
        if ($this->onMigration !== null) {
            ($this->onMigration)($this, $address, $success);
        }
    }

    private function readDatagrams(string $local): void
    {
        try {
            // Ограничиваем обработку за tick для каждого активного сокета.
            for ($i = 0; $i < 32 && !$this->closed; ++$i) {
                $socket = $this->sockets[$local] ?? null;
                if (!is_resource($socket)) {
                    break;
                }
                $packet = DatagramSocketIo::receive($socket);
                if ($packet === null) {
                    break;
                }
                if ($packet['datagram'] !== '') {
                    // Сокет connected: ядро ОС фильтрует чужие UDP tuple.
                    $this->runtime?->receive($packet['datagram'], $this->remoteAddress, $local);
                }
            }
        } catch (Throwable $error) {
            $this->fail($error);
        }
    }

    private function dispatchEvents(): void
    {
        if ($this->endpoint === null) {
            return;
        }
        foreach ($this->endpoint->pollEvents() as $event) {
            if ($this->closed || $this->closing) {
                break;
            }
            if ($event['connection_id'] !== $this->connectionId) {
                throw new LogicException('Unexpected HTTP/3 client connection ID.');
            }
            switch ($event['type']) {
                case 'connected':
                    if ($this->connected) {
                        throw new LogicException('Duplicate HTTP/3 client handshake.');
                    }
                    $this->connected = true;
                    $this->cancelHandshakeTimer();
                    if ($this->onConnect !== null) {
                        ($this->onConnect)($this);
                    }
                    break;
                case 'local_path_validated':
                case 'local_path_failed':
                    $this->handleMigration($event['local_address'], $event['type'] === 'local_path_validated');
                    break;
                case 'goaway':
                    $this->handleGoaway($event['first_rejected_stream_id']);
                    break;
                case 'request_writable':
                    // ACK может быть уже в извлечённом batch при локальной отмене.
                    $callback = $this->pending[$event['stream_id']]['writable'] ?? null;
                    if ($callback !== null) {
                        $callback($event['stream_id']);
                    }
                    break;
                case 'response_headers':
                    $callback = $this->pending[$event['stream_id']]['headers'] ?? null;
                    if ($callback !== null) {
                        $callback($event['stream_id'], $event['status'], $event['headers']);
                    }
                    break;
                case 'response_data':
                    $this->dispatchResponseData($event['stream_id'], $event['data'], $event['offset']);
                    break;
                case 'response':
                    $this->complete($event['stream_id'], new Http3ClientResponse(
                        $event['stream_id'],
                        $event['status'],
                        $event['headers'],
                        $event['trailers'],
                        $event['body'],
                        $event['body_bytes'] ?? null,
                    ), null);
                    break;
                case 'request_failed':
                    $this->complete($event['stream_id'], null, new RuntimeException(
                        'HTTP/3 request stream closed without a response: ' . $event['error_code'],
                    ));
                    break;
                case 'closed':
                    $this->closing = true;
                    $this->finish($event['reason']);
                    return;
                default:
                    throw new LogicException('Unknown HTTP/3 client event.');
            }
        }
    }

    private function handleGoaway(string $boundary): void
    {
        $this->goawayBoundary = $boundary;
        // Приложение может открыть другое соединение, пока принятые запросы
        // продолжают работу. Автоматического replay не выполняем.
        if ($this->onGoaway !== null) {
            ($this->onGoaway)($this, $boundary);
        }
        foreach (array_keys($this->pending) as $id) {
            // Реальные локальные ID ограничены max_streams; сравнение с
            // десятичной QUIC varint не требует приведения границы к int.
            if ($id >= $boundary) {
                $this->cancelPending($id, 'request_rejected_goaway');
            }
        }
    }

    private function dispatchResponseData(int $id, string $data, string $offset): void
    {
        // При отмене из callback последующие DATA текущего batch отбрасываем,
        // но возвращаем их кредит, пока соединение существует.
        $callback = $this->pending[$id]['data'] ?? null;
        if ($callback !== null) {
            $callback($id, $data, $offset);
        }
        if (!$this->closed && !$this->closing && $this->endpoint !== null
            && $this->connectionId !== null && $this->endpoint->getRoutingStats()['connections'] > 0) {
            $this->endpoint->consumeResponseBody($this->connectionId, $id, strlen($data));
        }
    }

    private function complete(int $id, ?Http3ClientResponse $response, ?Throwable $error): void
    {
        if (!isset($this->pending[$id])) {
            throw new LogicException('Unexpected terminal HTTP/3 request event.');
        }
        $request = $this->pending[$id];
        // Удаляем до callback: приложение вправе вызвать request() или close().
        unset($this->pending[$id]);
        $this->loop->offDelay($request['timer']);
        ($request['callback'])($response, $error);
        if ($this->isConnected() && $this->pending === [] && $this->onIdle !== null) {
            ($this->onIdle)($this);
        }
    }

    private function shutdown(string $reason): void
    {
        if ($this->closed || $this->closing) {
            return;
        }
        $this->closing = true;
        try {
            if ($this->endpoint !== null && $this->connectionId !== null
                && $this->endpoint->getRoutingStats()['connections'] > 0) {
                $this->endpoint->closeConnection($this->connectionId);
            }
        } finally {
            $this->finish($reason);
        }
    }

    private function finish(string $reason): void
    {
        if ($this->closed) {
            return;
        }
        $pending = $this->pending;
        $firstError = null;
        try {
            // CONNECTION_CLOSE — best effort, не удерживаем loop ради отправки.
            $this->runtime?->flushOutput();
        } catch (Throwable $error) {
            $firstError = $error;
        } finally {
            $this->release();
        }
        // Даже исключение одного callback не должно лишить остальные
        // принятые запросы терминального уведомления.
        foreach ($pending as $request) {
            try {
                ($request['callback'])(null, new RuntimeException('HTTP/3 connection closed: ' . $reason));
            } catch (Throwable $error) {
                $firstError ??= $error;
            }
        }
        try {
            if ($this->onClose !== null) {
                ($this->onClose)($this, $reason);
            }
        } catch (Throwable $error) {
            $firstError ??= $error;
        }
        if ($firstError !== null) {
            throw $firstError;
        }
    }

    private function fail(Throwable $error): void
    {
        if ($this->errorReported) {
            throw $error;
        }
        $this->errorReported = true;
        try {
            $this->shutdown('runtime_error');
        } finally {
            if ($this->onError !== null) {
                ($this->onError)($error);
            } else {
                throw $error;
            }
        }
    }

    private function cancelHandshakeTimer(): void
    {
        if ($this->handshakeTimer !== null) {
            $timer = $this->handshakeTimer;
            $this->handshakeTimer = null;
            $this->loop->offDelay($timer);
        }
    }

    private function release(): void
    {
        $this->closed = true;
        $this->connected = false;
        $this->connectionId = null;
        $this->cancelHandshakeTimer();
        foreach ($this->pending as $request) {
            $this->loop->offDelay($request['timer']);
        }
        $this->pending = [];
        $this->runtime?->close();
        $this->runtime = null;
        foreach (array_keys($this->sockets) as $local) {
            $this->retirePath($local);
        }
        $this->localAddress = null;
        $this->candidateAddress = null;
        $this->endpoint = null;
    }
}
