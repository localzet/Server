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
use localzet\Timer;
use localzet\Server\Connection\ConnectionInterface;
use localzet\Server\Connection\Http3Connection;
use Localzet\Server\Native\Http3Endpoint;
use RuntimeException;
use Throwable;

/** Coordinates HTTP/3 datagrams, endpoint events, and listener lifecycle. */
final class Http3
{
    private const MAX_DATAGRAM_BYTES = 65535;
    private const MAX_OUTPUT_QUEUE_BYTES = 1024 * 1024;

    /** @var array<int,array{endpoint:Http3Endpoint,socket:resource,local_address:string,connections:array<int,Http3Connection>,timer:int,queue:list<array{address:string,datagram:string}>,queue_bytes:int,writable:bool}> */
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
        ];
        if (isset($sslOptions['passphrase']) && $sslOptions['passphrase'] !== '') {
            if (!is_string($sslOptions['passphrase'])) {
                throw new InvalidArgumentException('The HTTPS HTTP/3 private-key passphrase must be a string.');
            }
            $options['private_key_password'] = $sslOptions['passphrase'];
        }
        $endpoint = new Http3Endpoint($options);

        self::$states[$id] = [
            'endpoint' => $endpoint,
            'socket' => $socket,
            'local_address' => $localAddress,
            // Сопоставление нативных идентификаторов с объектами только этого endpoint-а.
            'connections' => [],
            'timer' => 0,
            'queue' => [],
            'queue_bytes' => 0,
            'writable' => false,
        ];
        self::scheduleTimeout($server);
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
        $remote = '';
        $warning = null;
        $datagram = self::captureStreamWarning(
            static function () use ($socket, &$remote) {
                return stream_socket_recvfrom($socket, self::MAX_DATAGRAM_BYTES, 0, $remote);
            },
            $warning,
        );
        if (!is_string($datagram) || $datagram === '' || $remote === '') {
            if ($warning !== null && !self::isWouldBlock($warning)) {
                throw new RuntimeException('Unable to receive an HTTP/3 datagram: ' . $warning);
            }
            return false;
        }

        try {
            self::initialize($server, $socket, $sslOptions);
            $state = & self::$states[spl_object_id($server)];
            $state['endpoint']->receive($datagram, $remote, $state['local_address']);
            ConnectionInterface::$statistics['bytes_read'] += strlen($datagram);
            self::processEvents($server);
            self::flushOutput($server);
            self::scheduleTimeout($server);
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
            && ($state['queue_bytes'] > 0 || $state['endpoint']->hasPendingDrain());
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
        $state = self::$states[$id];
        if ($state['timer'] !== 0) {
            Timer::del($state['timer']);
        }
        if ($state['writable'] && is_resource($state['socket'])) {
            Server::$globalEvent?->offWritable($state['socket']);
        }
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
        foreach ($state['endpoint']->pollEvents() as $event) {
            // Пользовательский обработчик может остановить listener во время обработки пакета.
            if (!isset(self::$states[$id])) {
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
                if ($connection instanceof Http3Connection) {
                    $connection->nativeClosed();
                }
                continue;
            }

            if ($type !== 'request') {
                continue;
            }

            // Событие connected предшествует запросам. После закрытия старые
            // события запросов больше не передаются приложению.
            $connection = $state['connections'][$connectionId] ?? null;
            if ($connection === null) {
                continue;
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

    /**
     * Send queued datagrams and retain unsent packets until the socket is writable.
     *
     * @param Server $server Listener that owns the endpoint.
     * @return void
     */
    private static function flushOutput(Server $server): void
    {
        if (!isset(self::$states[spl_object_id($server)])) {
            return;
        }
        $state = & self::$states[spl_object_id($server)];
        $socket = $state['socket'];
        if (!is_resource($socket)) {
            return;
        }
        if (!self::sendQueuedDatagrams($server, $socket, $state)) {
            return;
        }

        if ($state['writable']) {
            Server::$globalEvent?->offWritable($socket);
            $state['writable'] = false;
        }

        // Drain only with an empty socket queue so a bounded native batch is never truncated.
        $packets = $state['endpoint']->drainOutput();
        $batchBytes = 0;
        foreach ($packets as $packet) {
            $batchBytes += strlen($packet['datagram']);
        }
        if ($batchBytes > self::MAX_OUTPUT_QUEUE_BYTES) {
            throw new RuntimeException('The HTTP/3 native output batch exceeded its configured byte limit.');
        }
        $state['queue'] = $packets;
        $state['queue_bytes'] = $batchBytes;

        self::sendQueuedDatagrams($server, $socket, $state);
    }

    /**
     * Send queued UDP packets until the socket would block.
     *
     * @param Server $server Listener that owns the endpoint.
     * @param resource $socket Bound UDP listener socket.
     * @param array{endpoint:Http3Endpoint,socket:resource,local_address:string,connections:array<int,Http3Connection>,timer:int,queue:list<array{address:string,datagram:string}>,queue_bytes:int,writable:bool} $state Mutable endpoint state.
     * @return bool Whether the entire queue was sent.
     */
    private static function sendQueuedDatagrams(Server $server, $socket, array &$state): bool
    {
        while ($state['queue'] !== []) {
            $packet = $state['queue'][0];
            $warning = null;
            $sent = self::captureStreamWarning(
                static fn () => stream_socket_sendto($socket, $packet['datagram'], 0, $packet['address']),
                $warning,
            );
            if ($sent === false && ($warning === null || self::isWouldBlock($warning))) {
                self::watchWritable($server, $socket, $state);
                return false;
            }
            if (!is_int($sent) || $sent !== strlen($packet['datagram'])) {
                throw new RuntimeException('Unable to send an HTTP/3 datagram: ' . ($warning ?? 'partial datagram write.'));
            }
            ConnectionInterface::$statistics['bytes_written'] += $sent;
            array_shift($state['queue']);
            $state['queue_bytes'] -= $sent;
        }

        return true;
    }

    /**
     * Register one writable callback for a listener with pending output.
     *
     * @param Server $server Listener that owns the endpoint.
     * @param resource $socket Bound UDP listener socket.
     * @param array{endpoint:Http3Endpoint,socket:resource,local_address:string,connections:array<int,Http3Connection>,timer:int,queue:list<array{address:string,datagram:string}>,queue_bytes:int,writable:bool} $state Mutable endpoint state.
     * @return void
     */
    private static function watchWritable(Server $server, $socket, array &$state): void
    {
        if ($state['writable'] || Server::$globalEvent === null) {
            return;
        }
        $state['writable'] = true;
        Server::$globalEvent->onWritable($socket, static function () use ($server): void {
            self::flushOutput($server);
        });
    }

    /**
     * Execute a stream operation and retain its warning for explicit handling.
     *
     * @param callable():mixed $operation Stream operation to invoke.
     * @param string|null $warning Captured PHP warning, if one was raised.
     * @return mixed Operation result.
     */
    private static function captureStreamWarning(callable $operation, ?string &$warning): mixed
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

    /**
     * Check whether a non-blocking stream operation only needs another readiness notification.
     *
     * @param string $warning Captured warning text.
     * @return bool Whether the operation should be retried after readiness notification.
     */
    private static function isWouldBlock(string $warning): bool
    {
        $warning = strtolower($warning);
        foreach ([
            'temporarily unavailable',
            'resource temporarily unavailable',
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

    /**
     * Schedule the next native QUIC timeout with the event loop timer.
     *
     * @param Server $server Listener that owns the endpoint.
     * @return void
     */
    private static function scheduleTimeout(Server $server): void
    {
        if (!isset(self::$states[spl_object_id($server)])) {
            return;
        }
        $state = & self::$states[spl_object_id($server)];
        if ($state['timer'] !== 0) {
            Timer::del($state['timer']);
            $state['timer'] = 0;
        }
        $timeout = $state['endpoint']->nextTimeout();
        if ($timeout === null) {
            return;
        }
        $state['timer'] = Timer::delay(max(0.001, (float)$timeout), static function () use ($server): void {
            if (!isset(self::$states[spl_object_id($server)])) {
                return;
            }
            $state = & self::$states[spl_object_id($server)];
            $state['timer'] = 0;
            try {
                $state['endpoint']->handleTimeout();
                self::processEvents($server);
                self::flushOutput($server);
                self::scheduleTimeout($server);
            } catch (Throwable $e) {
                Server::log($e);
            }
        });
    }
}
