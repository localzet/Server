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

use InvalidArgumentException;
use localzet\Server;
use localzet\Server\Connection\ConnectionInterface;
use localzet\Server\Connection\Http3Connection;
use localzet\Server\Transport\DatagramTransportRuntime;
use localzet\Server\Transport\DatagramSocketIo;
use Localzet\Server\Native\Http3Endpoint;
use RuntimeException;
use Throwable;

/** Coordinates HTTP/3 datagrams, endpoint events, and listener lifecycle. */
final class Http3
{
    private const MAX_OUTPUT_QUEUE_BYTES = 1024 * 1024;

    /** @var array<int,array{endpoint:Http3Endpoint,socket:resource,local_address:string,connections:array<int,Http3Connection>,requests:array<string,Http3Request>,responses:array<string,Http3ResponseStream>,runtime:DatagramTransportRuntime}> */
    private static array $states = [];

    /**
     * Ensure the optional native HTTP/3 extension is available.
     *
     * @return void
     */
    public static function assertAvailable(): void
    {
        if (!extension_loaded('localzet_http3') || !class_exists(Http3Endpoint::class)) {
            throw new RuntimeException('HTTPS HTTP/3 requires the optional localzet_http3 PHP extension.');
        }
    }

    /**
     * Проверяет, может ли нативный QUIC endpoint соблюдать заданную TLS-политику.
     * Пока перенос параметров OpenSSL в GnuTLS не реализован, неизвестные
     * параметры запрещают автоматическое включение HTTP/3. Отсутствие
     * проверки клиентского сертификата нельзя считать эквивалентом mTLS.
     *
     * @param array<string,mixed> $options Параметры TLS listener-а.
     */
    public static function supportsTlsOptions(array $options): bool
    {
        foreach ($options as $name => $value) {
            if (in_array($name, ['local_cert', 'local_pk', 'passphrase', 'alpn_protocols'], true)) {
                continue;
            }
            if (in_array($name, ['verify_peer', 'verify_peer_name', 'allow_self_signed', 'capture_peer_cert', 'capture_peer_cert_chain'], true)
                && $value === false) {
                continue;
            }
            if ($name === 'disable_compression' && $value === true) {
                continue;
            }
            if ($name === 'SNI_server_certs' && ($value === [] || $value === null)) {
                continue;
            }
            return false;
        }
        return true;
    }

    /**
     * Validate the TLS files required by an HTTP/3 listener.
     *
     * @param array<string,mixed> $options Stream context SSL options.
     * @return void
     */
    public static function validateTlsOptions(array $options): void
    {
        if (!self::supportsTlsOptions($options)) {
            throw new InvalidArgumentException('The native HTTP/3 endpoint cannot enforce the configured TLS policy.');
        }
        $certificate = $options['local_cert'] ?? null;
        $privateKey = $options['local_pk'] ?? $certificate;
        if (!is_string($certificate) || $certificate === '' || !is_file($certificate) || !is_readable($certificate)) {
            throw new InvalidArgumentException('HTTPS HTTP/3 requires a readable PEM ssl.local_cert file.');
        }
        if (!is_string($privateKey) || $privateKey === '' || !is_file($privateKey) || !is_readable($privateKey)) {
            throw new InvalidArgumentException('HTTPS HTTP/3 requires a readable PEM ssl.local_pk file.');
        }
        if (isset($options['passphrase']) && !is_string($options['passphrase'])) {
            throw new InvalidArgumentException('The HTTPS HTTP/3 private-key passphrase must be a string.');
        }
    }

    /**
     * Разрешаем только явный opt-in на конкретном unscoped listener IP.
     * Wildcard/dual-stack migration требует packet info и отдельной проверки.
     *
     * @return array<string,int>
     */
    public static function migrationOptions(Server $server): array
    {
        $options = $server->http3Options;
        foreach ($options as $name => $value) {
            if (!in_array($name, ['allow_rebinding', 'allow_ip_migration'], true)
                || ($value !== 0 && $value !== 1)) {
                throw new InvalidArgumentException('Invalid HTTP/3 listener migration option: ' . $name);
            }
        }
        if (($options['allow_ip_migration'] ?? 0) === 1 && ($options['allow_rebinding'] ?? 0) !== 1) {
            throw new InvalidArgumentException('HTTP/3 allow_ip_migration requires allow_rebinding.');
        }
        if (($options['allow_rebinding'] ?? 0) === 1) {
            self::assertAvailable();
            if (!method_exists(Http3Endpoint::class, 'migrateLocalAddress')) {
                throw new RuntimeException('Native HTTP/3 migration extension is outdated.');
            }
            $host = trim((string)parse_url($server->getSocketName(), PHP_URL_HOST), '[]');
            $packed = filter_var($host, FILTER_VALIDATE_IP) !== false ? inet_pton($host) : false;
            if ($packed === false || $packed === str_repeat("\0", strlen($packed))
                || (strlen($packed) === 16 && (substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff"
                    || (ord($packed[0]) === 0xfe && (ord($packed[1]) & 0xc0) === 0x80)))) {
                throw new InvalidArgumentException('HTTP/3 migration requires a concrete unscoped listener IP.');
            }
        }
        return $options;
    }

    /**
     * Create the native endpoint and initialize per-listener state.
     *
     * @param Server $server Listener that owns the endpoint.
     * @param resource $socket Bound UDP listener socket.
     * @param array<string,mixed> $sslOptions Stream context SSL options.
     * @return void
     */
    public static function initialize(Server $server, $socket, array $sslOptions): void
    {
        self::assertAvailable();
        self::validateTlsOptions($sslOptions);
        $id = spl_object_id($server);
        if (isset(self::$states[$id])) {
            return;
        }

        $certificate = (string)$sslOptions['local_cert'];
        $localAddress = self::localAddress($socket);
        $maxConnections = $server->maxConnections > 0 ? $server->maxConnections : 1024;
        $options = [
            'certificate' => $certificate,
            'private_key' => (string)($sslOptions['local_pk'] ?? $certificate),
            'max_connections' => $maxConnections,
            'max_half_open_connections' => min(128, $maxConnections),
            'max_streams' => 100,
            'max_header_bytes' => 16 * 1024,
            'max_header_count' => 100,
            'max_body_bytes' => 1024 * 1024,
            'max_buffer_bytes' => 8 * 1024 * 1024,
            'idle_timeout_ms' => $server->idleTimeout > 0 ? (int)($server->idleTimeout * 1000) : 30000,
            'max_output_bytes' => 1024 * 1024,
            'streaming_requests' => $server->onHttpStreamRequest !== null ? 1 : 0,
        ];
        if (isset($sslOptions['passphrase']) && $sslOptions['passphrase'] !== '') {
            if (!is_string($sslOptions['passphrase'])) {
                throw new InvalidArgumentException('The HTTPS HTTP/3 private-key passphrase must be a string.');
            }
            $options['private_key_password'] = $sslOptions['passphrase'];
        }
        $endpoint = new Http3Endpoint($options + self::migrationOptions($server));

        $runtime = new DatagramTransportRuntime(
            new Http3PacketEngine($endpoint),
            Server::getEventLoop(),
            $socket,
            $localAddress,
            static fn () => self::processEvents($server),
            static function (int $bytes): void {
                ConnectionInterface::$statistics['bytes_read'] += $bytes;
            },
            static function (int $bytes): void {
                ConnectionInterface::$statistics['bytes_written'] += $bytes;
            },
            static fn (Throwable $e) => Server::log($e),
            self::MAX_OUTPUT_QUEUE_BYTES,
        );

        self::$states[$id] = [
            'endpoint' => $endpoint,
            'socket' => $socket,
            'local_address' => $localAddress,
            // Сопоставление нативных идентификаторов с объектами только этого endpoint-а.
            'connections' => [],
            'requests' => [],
            'responses' => [],
            'runtime' => $runtime,
        ];
        try {
            $runtime->refreshTimeout();
        } catch (Throwable $e) {
            $runtime->close();
            unset(self::$states[$id]);
            throw $e;
        }
    }

    /**
     * Resolve and validate the listener's concrete local IP address.
     *
     * @param resource $socket Bound UDP listener socket.
     * @return string Local address including its port.
     */
    private static function localAddress($socket): string
    {
        $address = stream_socket_get_name($socket, false);
        if (!is_string($address) || $address === '') {
            throw new RuntimeException('Unable to determine the local address for the HTTPS HTTP/3 socket.');
        }
        if (str_starts_with($address, '[')) {
            $close = strpos($address, ']');
            $host = $close === false ? '' : substr($address, 1, $close - 1);
        } else {
            $separator = strrpos($address, ':');
            $host = $separator === false ? '' : substr($address, 0, $separator);
        }
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException(
                'The HTTPS listener requires a numeric local address for its HTTP/3 UDP socket.',
            );
        }
        return $address;
    }

    private static function hasHeader(array $headers, string $name): bool
    {
        foreach (array_keys($headers) as $header) {
            if (strcasecmp((string)$header, $name) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Receive, process, and respond to one ready UDP datagram.
     *
     * @param Server $server Listener that owns the endpoint.
     * @param resource $socket Bound UDP listener socket.
     * @param array<string,mixed> $sslOptions Stream context SSL options.
     * @return bool Whether a datagram was processed.
     */
    public static function acceptDatagram(Server $server, $socket, array $sslOptions): bool
    {
        $packet = DatagramSocketIo::receive($socket);
        // Пустая UDP-датаграмма корректна на транспортном уровне,
        // но не содержит QUIC packet и не передаётся нативному endpoint.
        if ($packet === null || $packet['datagram'] === '') {
            return false;
        }
        $datagram = $packet['datagram'];
        $remote = $packet['address'];

        try {
            self::initialize($server, $socket, $sslOptions);
            $state = & self::$states[spl_object_id($server)];
            $state['runtime']->receive($datagram, $remote);
        } catch (Throwable $e) {
            ConnectionInterface::$statistics['throw_exception']++;
            Server::log($e);
            if ($server->onError !== null) {
                try {
                    ($server->onError)(null, 0, $e->getMessage());
                } catch (Throwable $handlerException) {
                    Server::log($handlerException);
                }
            }
        }

        return true;
    }

    /**
     * Submit a buffered HTTP response to its native QUIC stream.
     *
     * @param Server|null $server Listener that owns the endpoint.
     * @param int $connectionId Native QUIC connection identifier.
     * @param Http3Response $response Complete buffered response.
     * @return void
     */
    public static function submitResponse(?Server $server, int $connectionId, Http3Response $response): void
    {
        if ($server === null || !isset(self::$states[spl_object_id($server)])) {
            throw new RuntimeException('The HTTP/3 endpoint is closed.');
        }
        $state = & self::$states[spl_object_id($server)];
        $headers = $response->headers;
        $altSvc = $server->getHttp3AltSvcHeader();
        if ($altSvc !== null && !self::hasHeader($headers, 'alt-svc')) {
            $headers['alt-svc'] = $altSvc;
        }
        $state['endpoint']->submitResponse(
            $connectionId,
            $response->streamId,
            $response->status,
            $headers,
            $response->body,
        );
        self::flushOutput($server);
        self::scheduleTimeout($server);
    }

    /** @internal Start one native HTTP/3 streaming response. */
    public static function respondStream(Http3Connection $connection, int $streamId, int $status, array $headers): HttpResponseStreamInterface
    {
        $server = $connection->server;
        $id = $server !== null ? spl_object_id($server) : 0;
        if ($server === null || !isset(self::$states[$id])) {
            throw new RuntimeException('The HTTP/3 endpoint is closed.');
        }
        $key = $connection->getNativeConnectionId() . ':' . $streamId;
        if (isset(self::$states[$id]['responses'][$key])) {
            throw new RuntimeException('A streaming response already exists.');
        }
        $stoppedRequestBody = self::$states[$id]['endpoint']->submitResponse(
            $connection->getNativeConnectionId(),
            $streamId,
            $status,
            $headers,
            '',
            true,
        ) === true;
        if ($stoppedRequestBody) {
            (self::$states[$id]['requests'][$key] ?? null)?->getBodyStream()->cancel();
        }
        $stream = new Http3ResponseStream(
            fn (string $data): int => self::writeResponseBody($server, $connection->getNativeConnectionId(), $streamId, $data),
            fn (array $trailers): bool => self::finishResponse($server, $connection->getNativeConnectionId(), $streamId, $trailers),
            static function () use ($server, $connection, $streamId): void {
                self::cancelResponse($server, $connection->getNativeConnectionId(), $streamId);
            },
        );
        self::$states[$id]['responses'][$key] = $stream;
        self::flushOutput($server);
        self::scheduleTimeout($server);
        return $stream;
    }

    private static function consumeRequestBody(Server $server, int $connectionId, int $streamId, int $bytes): void
    {
        $id = spl_object_id($server);
        if (!isset(self::$states[$id])) {
            return;
        }
        $state = &self::$states[$id];
        try {
            $state['endpoint']->consumeRequestBody($connectionId, $streamId, $bytes);
            self::flushOutput($server);
            self::scheduleTimeout($server);
        } catch (Throwable $e) {
            if (isset($state['connections'][$connectionId])
                && !($e instanceof \LogicException && $e->getMessage() === 'HTTP/3 connection is unavailable.')) {
                throw $e;
            }
        }
    }

    private static function writeResponseBody(Server $server, int $connectionId, int $streamId, string $data): int
    {
        $id = spl_object_id($server);
        if (!isset(self::$states[$id])) {
            return 0;
        }
        $accepted = self::$states[$id]['endpoint']->writeResponseBody($connectionId, $streamId, $data);
        self::flushOutput($server);
        self::scheduleTimeout($server);
        return $accepted;
    }

    private static function finishResponse(Server $server, int $connectionId, int $streamId, array $trailers): bool
    {
        $id = spl_object_id($server);
        if (!isset(self::$states[$id])) {
            return false;
        }
        $finished = self::$states[$id]['endpoint']->finishResponse($connectionId, $streamId, $trailers);
        self::flushOutput($server);
        self::scheduleTimeout($server);
        return $finished;
    }

    private static function cancelResponse(Server $server, int $connectionId, int $streamId): void
    {
        $id = spl_object_id($server);
        if (!isset(self::$states[$id])) {
            return;
        }
        self::$states[$id]['endpoint']->cancelResponse($connectionId, $streamId);
        self::flushOutput($server);
    }

    /**
     * Close the native QUIC connection when it is still active.
     *
     * @param Server|null $server Listener that owns the endpoint.
     * @param int $connectionId Native QUIC connection identifier.
     * @return void
     */
    public static function closeConnection(?Server $server, int $connectionId): void
    {
        if ($server === null || !isset(self::$states[spl_object_id($server)])) {
            return;
        }
        $state = & self::$states[spl_object_id($server)];
        // События запросов, уже находящиеся в очереди, не должны воскресить закрытое соединение.
        unset($state['connections'][$connectionId]);
        $state['endpoint']->closeConnection($connectionId);
        self::flushOutput($server);
    }

    /**
     * Запрещает новые QUIC-соединения и запускает GOAWAY, не снимая UDP watcher.
     * Старые сборки расширения не поддерживают эту операцию.
     */
    public static function beginDrain(Server $server): bool
    {
        $id = spl_object_id($server);
        if (!isset(self::$states[$id])) {
            return false;
        }
        $state = & self::$states[$id];
        if (!method_exists($state['endpoint'], 'beginDrain')) {
            return false;
        }
        $state['endpoint']->beginDrain();
        self::processEvents($server);
        self::flushOutput($server);
        self::scheduleTimeout($server);
        return true;
    }

    /** Проверяет также очередь датаграмм, оставшихся после закрытия последнего потока. */
    public static function hasPendingDrain(Server $server): bool
    {
        $state = self::$states[spl_object_id($server)] ?? null;
        return $state !== null && method_exists($state['endpoint'], 'hasPendingDrain')
            && ($state['runtime']->hasPendingOutput() || $state['endpoint']->hasPendingDrain());
    }

    /**
     * Release endpoint timers, writable watchers, and live connections.
     *
     * @param Server $server Listener whose endpoint is being stopped.
     * @return void
     */
    public static function shutdown(Server $server): void
    {
        $id = spl_object_id($server);
        foreach (array_values($server->connections) as $connection) {
            if ($connection instanceof Http3Connection) {
                try {
                    self::closeConnection($server, $connection->getNativeConnectionId());
                } catch (\ValueError) {
                    // The native endpoint may already have expired this connection.
                } catch (Throwable $e) {
                    Server::log($e);
                }
                $connection->nativeClosed();
            }
        }
        if (!isset(self::$states[$id])) {
            return;
        }
        self::$states[$id]['runtime']->close();
        unset(self::$states[$id]);
    }

    /**
     * Dispatch native endpoint events to the server callbacks.
     *
     * @param Server $server Listener that owns the endpoint.
     * @return void
     */
    private static function processEvents(Server $server): void
    {
        $id = spl_object_id($server);
        $state = & self::$states[$id];
        $runtime = $state['runtime'];
        foreach ($state['endpoint']->pollEvents() as $event) {
            // Не передаём старые события, если callback пересоздал endpoint.
            if ((self::$states[$id]['runtime'] ?? null) !== $runtime) {
                return;
            }
            $type = $event['type'] ?? '';
            $connectionId = (int)($event['connection_id'] ?? 0);
            if ($connectionId <= 0) {
                continue;
            }

            if ($type === 'connected') {
                if (!isset($state['connections'][$connectionId])) {
                    $connection = self::connection($server, $event, $connectionId);
                    if ($server->onConnect !== null) {
                        try {
                            ($server->onConnect)($connection);
                        } catch (Throwable $e) {
                            Server::log($e);
                            $connection->close();
                        }
                    }
                }
                continue;
            }

            if ($type === 'closed') {
                $connection = $state['connections'][$connectionId] ?? null;
                unset($state['connections'][$connectionId]);
                foreach ($state['requests'] as $key => $request) {
                    if (str_starts_with($key, $connectionId . ':')) {
                        if ($request->getBodyStream() instanceof Http3BodyStream) {
                            $request->getBodyStream()->nativeClosed();
                        }
                        ($state['responses'][$key] ?? null)?->nativeClosed();
                        unset($state['requests'][$key], $state['responses'][$key]);
                    }
                }
                if ($connection instanceof Http3Connection) {
                    $connection->nativeClosed();
                }
                continue;
            }

            if ($type === 'path_validated') {
                $connection = $state['connections'][$connectionId] ?? null;
                if ($connection !== null) {
                    $previous = $connection->getRemoteAddress();
                    $connection->nativePathValidated((string)$event['remote_address']);
                    if ($previous !== $connection->getRemoteAddress() && $server->onHttp3PathValidated !== null) {
                        try {
                            ($server->onHttp3PathValidated)($connection, $previous);
                        } catch (Throwable $e) {
                            Server::log($e);
                            $connection->close();
                        }
                    }
                }
                continue;
            }

            if (!in_array($type, ['request', 'request_headers', 'request_data', 'request_end', 'request_reset', 'request_closed', 'response_writable'], true)) {
                continue;
            }

            // Событие connected предшествует запросам. После закрытия старые
            // события запросов больше не передаются приложению.
            $connection = $state['connections'][$connectionId] ?? null;
            if ($connection === null) {
                continue;
            }
            $streamId = (int)($event['stream_id'] ?? 0);
            $streamKey = $connectionId . ':' . $streamId;
            if ($type === 'request_headers') {
                if ($server->onHttpStreamRequest === null) {
                    continue;
                }
                $bodyStream = Http3Request::createBodyStream(static function (int $bytes) use ($server, $connectionId, $streamId): void {
                    self::consumeRequestBody($server, $connectionId, $streamId, $bytes);
                });
                $request = new Http3Request(
                    $connection,
                    $streamId,
                    (string)($event['method'] ?? ''),
                    (string)($event['scheme'] ?? 'https'),
                    (string)($event['authority'] ?? ''),
                    (string)($event['path'] ?? ''),
                    (array)($event['headers'] ?? []),
                    [],
                    '',
                    $bodyStream,
                );
                $state['requests'][$streamKey] = $request;
                ConnectionInterface::$statistics['total_request']++;
                $server->dispatchMessage($connection, $request);
                continue;
            }
            if ($type === 'request_data') {
                ($state['requests'][$streamKey] ?? null)?->getBodyStream()->append((string)($event['data'] ?? ''));
                continue;
            }
            if ($type === 'request_end') {
                if (isset($state['requests'][$streamKey])) {
                    $state['requests'][$streamKey]->nativeTrailers((array)($event['trailers'] ?? []));
                    $state['requests'][$streamKey]->getBodyStream()->finish();
                }
                continue;
            }
            if ($type === 'request_reset') {
                $request = $state['requests'][$streamKey] ?? null;
                if ($request !== null) {
                    $request->getBodyStream()->cancel();
                }
                ($state['responses'][$streamKey] ?? null)?->cancel();
                unset($state['requests'][$streamKey], $state['responses'][$streamKey]);
                continue;
            }
            if ($type === 'request_closed') {
                $request = $state['requests'][$streamKey] ?? null;
                if ($request !== null) {
                    $request->getBodyStream()->cancel();
                }
                ($state['responses'][$streamKey] ?? null)?->nativeClosed();
                unset($state['requests'][$streamKey], $state['responses'][$streamKey]);
                continue;
            }
            if ($type === 'response_writable') {
                ($state['responses'][$streamKey] ?? null)?->nativeWritable();
                continue;
            }
            if ($type === 'request') {
                // Legacy buffered dispatch remains available when streaming is not enabled.
            }
            ConnectionInterface::$statistics['total_request']++;
            $server->dispatchMessage($connection, new Http3Request(
                $connection,
                (int)($event['stream_id'] ?? 0),
                (string)($event['method'] ?? ''),
                (string)($event['scheme'] ?? 'https'),
                (string)($event['authority'] ?? ''),
                (string)($event['path'] ?? ''),
                (array)($event['headers'] ?? []),
                (array)($event['trailers'] ?? []),
                (string)($event['body'] ?? ''),
            ));
        }
    }

    /**
     * Create and register a PHP connection wrapper for a native event.
     *
     * @param Server $server Listener that owns the endpoint.
     * @param array<string,mixed> $event Native connection event.
     * @param int $connectionId Native QUIC connection identifier.
     * @return Http3Connection Registered connection wrapper.
     */
    private static function connection(Server $server, array $event, int $connectionId): Http3Connection
    {
        $connection = new Http3Connection(
            $connectionId,
            (string)($event['remote_address'] ?? ''),
            self::$states[spl_object_id($server)]['local_address'],
            $server,
        );
        $connection->onError = $server->onError;
        self::$states[spl_object_id($server)]['connections'][$connectionId] = $connection;
        return $connection;
    }

    /** Передаёт исходящие датаграммы через общий transport runtime. */
    private static function flushOutput(Server $server): void
    {
        (self::$states[spl_object_id($server)]['runtime'] ?? null)?->flushOutput();
    }

    /** Обновляет deadline пакетного движка на его событийной петле. */
    private static function scheduleTimeout(Server $server): void
    {
        (self::$states[spl_object_id($server)]['runtime'] ?? null)?->refreshTimeout();
    }
}
