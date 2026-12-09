<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use localzet\Server;
use localzet\Server\Connection\Http3Connection;
use localzet\Server\Protocols\HttpRequestInterface;

Server::$pidFile = (string)getenv('LOCALZET_TEST_HTTP3_PID_FILE');
Server::$statusFile = (string)getenv('LOCALZET_TEST_HTTP3_STATUS_FILE');
Server::$logFile = (string)getenv('LOCALZET_TEST_HTTP3_LOG_FILE');
Server::$stopTimeout = 8;
// Проверяем, что supervisor дождался штатного выхода каждого worker-а.
Server::$onServerExit = static function (Server $server, int $status): void {
    file_put_contents(
        (string)getenv('LOCALZET_TEST_HTTP3_EXIT_FILE'),
        pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0 ? "clean\n" : "abnormal:$status\n",
        FILE_APPEND | LOCK_EX,
    );
};

$server = new Server('https://0.0.0.0:' . (int)getenv('LOCALZET_TEST_HTTP3_PORT'), [
    'ssl' => [
        'local_cert' => (string)getenv('LOCALZET_TEST_HTTP3_CERT'),
        'local_pk' => (string)getenv('LOCALZET_TEST_HTTP3_KEY'),
    ],
]);
$server->name = 'integration-http3';
$server->count = 2;
$server->onConnect = static function ($connection): void {
    if (!$connection instanceof Http3Connection) {
        return;
    }
    file_put_contents(
        (string)getenv('LOCALZET_TEST_HTTP3_HANDSHAKE_FILE'),
        "connected\n",
        FILE_APPEND | LOCK_EX,
    );
};
$handleRequest = static function (HttpRequestInterface $request, \localzet\Server\Connection\ConnectionInterface $connection): void {
    // Общий диспетчер обязан передать объект нужного транспорта, зарегистрированный
    // под его публичным идентификатором, а не под номером нативной QUIC-сессии.
    if (($connection->server->connections[$connection->id] ?? null) !== $connection
        || ($request->getProtocolVersion() === '3') !== ($connection instanceof Http3Connection)) {
        throw new RuntimeException('Request connection registry mismatch.');
    }
    if ($request->getPath() === '/drain-stalled') {
        // Намеренно оставляем один принятый запрос без ответа до общего deadline.
        file_put_contents((string)getenv('LOCALZET_TEST_HTTP3_STALLED_FILE'), "accepted\n");
        return;
    }
    if ($request->getPath() === '/drain-response') {
        // Ответ сознательно откладывается до начала остановки worker-а.
        \localzet\Timer::delay(1.0, static function () use ($request, $connection): void {
            $stopping = (int)($connection->server?->stopping ?? false);
            $accepted = (int)$request->respond(200, ['content-type' => 'application/octet-stream'], str_repeat('d', 1024 * 1024));
            file_put_contents(
                (string)getenv('LOCALZET_TEST_HTTP3_DRAIN_FILE'),
                "response=$accepted;stopping=$stopping\n",
                FILE_APPEND | LOCK_EX,
            );
        });
        // Проверяем остановку после pauseAccept: worker должен вновь читать
        // QUIC ACK, не возобновляя приём TCP-соединений.
        $connection->server->pauseAccept();
        file_put_contents((string)getenv('LOCALZET_TEST_HTTP3_DRAIN_FILE'), "accepted\n");
        return;
    }
    if ($request->getPath() === '/slow-response') {
        $request->respond(200, ['content-type' => 'application/octet-stream'], str_repeat('x', 1024 * 1024));
        return;
    }
    if ($request->getPath() === '/invalid-authority') {
        file_put_contents(
            (string)getenv('LOCALZET_TEST_HTTP3_AUTHORITY_FILE'),
            $request->getAuthority() . "\n",
            FILE_APPEND | LOCK_EX,
        );
        $request->respond(200, ['content-type' => 'text/plain'], 'unexpected dispatch');
        return;
    }
    if ($request->getPath() === '/invalid-response-header') {
        $accepted = $request->respond(200, ['x-invalid' => "bad\r\nvalue"], '');
        file_put_contents(
            (string)getenv('LOCALZET_TEST_HTTP3_NEGATIVE_FILE'),
            '/invalid-response-header=' . (int)$accepted . "\n",
            FILE_APPEND | LOCK_EX,
        );
        return;
    }
    if ($request->getPath() === '/response-headers') {
        $request->respond(200, [
            'X-Trace-Alpha' => 'alpha',
            'X-Trace-Bravo' => 'bravo',
            'X-Trace-Empty' => [],
            'X-Trace-Repeat' => ['first', 'second'],
        ], 'headers-ok');
        return;
    }
    if ($request->getPath() === '/invalid-header-name') {
        $accepted = $request->respond(200, ["x-invalid\0name" => 'value'], '');
        file_put_contents(
            (string)getenv('LOCALZET_TEST_HTTP3_NEGATIVE_FILE'),
            '/invalid-header-name=' . (int)$accepted . "\n",
            FILE_APPEND | LOCK_EX,
        );
        return;
    }
    if ($request->getPath() === '/invalid-content-length') {
        $accepted = $request->respond(200, ['content-length' => '2'], 'x');
        file_put_contents(
            (string)getenv('LOCALZET_TEST_HTTP3_NEGATIVE_FILE'),
            '/invalid-content-length=' . (int)$accepted . "\n",
            FILE_APPEND | LOCK_EX,
        );
        return;
    }

    $protocolPrefix = match ($request->getProtocolVersion()) {
        '1.1' => 'HTTP/1.1:' . $request->getPath(),
        '2' => 'HTTP/2:' . $request->getPath(),
        default => $request->getMethod() . ':' . $request->getPath() . ':' . $request->getBody(),
    };
    $request->respond(
        200,
        ['content-type' => 'text/plain'],
        $protocolPrefix,
    );
};
$server->onHttpRequest = $handleRequest;

$plainServer = new Server('http://127.0.0.1:' . (int)getenv('LOCALZET_TEST_HTTP_PORT'));
$plainServer->name = 'integration-http';
$plainServer->onHttpRequest = $handleRequest;

// Отдельный concrete HTTPS listener сохраняет исходный wildcard сценарий.
$migrationServer = new Server('https://127.0.0.1:' . (int)getenv('LOCALZET_TEST_HTTP3_MIGRATION_PORT'), [
    'ssl' => [
        'local_cert' => (string)getenv('LOCALZET_TEST_HTTP3_CERT'),
        'local_pk' => (string)getenv('LOCALZET_TEST_HTTP3_KEY'),
    ],
]);
$migrationServer->name = 'integration-http3-migration';
$migrationServer->count = 2;
$migrationServer->http3Options = ['allow_rebinding' => 1, 'allow_ip_migration' => 1];
$migrationServer->onConnect = static function ($connection): void {
    if ($connection instanceof Http3Connection) {
        $connection->context->initialAddress = $connection->getRemoteAddress();
        $connection->context->initialId = $connection->id;
    }
};
$migrationServer->onHttp3PathValidated = static function (Http3Connection $connection, string $previous): void {
    if ($connection->context->initialAddress !== $previous || $connection->context->initialId !== $connection->id
        || ($connection->server->connections[$connection->id] ?? null) !== $connection
        || $connection->getRemoteAddress() === $previous) {
        throw new RuntimeException('HTTP/3 migration changed connection identity or missed path validation.');
    }
    $connection->context->validatedAddress = $connection->getRemoteAddress();
};
$migrationServer->onHttpRequest = static function (HttpRequestInterface $request, $connection): void {
    if (!$connection instanceof Http3Connection || $request->getPath() !== '/migration'
        || $connection->context->initialId !== $connection->id
        || ($connection->context->validatedAddress ?? $connection->context->initialAddress) !== $connection->getRemoteAddress()) {
        throw new RuntimeException('HTTP/3 application observed an unvalidated peer address or changed identity.');
    }
    // Клиентский PATH_RESPONSE не доказывает, что сервер уже проверил
    // обратный путь. До своего path_validated сервер публикует старый адрес.
    $request->respond(200, [
        'x-peer-address' => $connection->getRemoteAddress(),
        'x-validated-address' => $connection->context->validatedAddress ?? 'none',
    ], hash('sha256', $request->getBody()));
};

Server::runAll();
