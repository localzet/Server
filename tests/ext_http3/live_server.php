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
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Protocols\Http\Request as HttpRequest;
use localzet\Server\Protocols\Http\Response as HttpResponse;
use localzet\Server\Protocols\Http2Request;
use localzet\Server\Protocols\Http3Request;

Server::$pidFile = (string)getenv('LOCALZET_TEST_HTTP3_PID_FILE');
Server::$statusFile = (string)getenv('LOCALZET_TEST_HTTP3_STATUS_FILE');
Server::$logFile = (string)getenv('LOCALZET_TEST_HTTP3_LOG_FILE');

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
$handleMessage = static function ($connection, $request): void {
    if ($request instanceof HttpRequest && $connection instanceof TcpConnection) {
        $connection->send(new HttpResponse(200, ['Content-Type' => 'text/plain'], 'HTTP/1.1:' . $request->path()));
        return;
    }
    if ($request instanceof Http2Request) {
        $request->respond(200, ['content-type' => 'text/plain'], 'HTTP/2:' . $request->path);
        return;
    }
    if (!$request instanceof Http3Request || !$connection instanceof Http3Connection) {
        throw new RuntimeException('Unexpected request type on the unified HTTPS listener.');
    }
    if ($request->path === '/slow-response') {
        $request->respond(200, ['content-type' => 'application/octet-stream'], str_repeat('x', 1024 * 1024));
        return;
    }
    if ($request->path === '/invalid-authority') {
        file_put_contents(
            (string)getenv('LOCALZET_TEST_HTTP3_AUTHORITY_FILE'),
            $request->authority . "\n",
            FILE_APPEND | LOCK_EX,
        );
        $request->respond(200, ['content-type' => 'text/plain'], 'unexpected dispatch');
        return;
    }
    if ($request->path === '/invalid-response-header') {
        $accepted = $request->respond(200, ['x-invalid' => "bad\r\nvalue"], '');
        file_put_contents(
            (string)getenv('LOCALZET_TEST_HTTP3_NEGATIVE_FILE'),
            '/invalid-response-header=' . (int)$accepted . "\n",
            FILE_APPEND | LOCK_EX,
        );
        return;
    }
    if ($request->path === '/invalid-content-length') {
        $accepted = $request->respond(200, ['content-length' => '2'], 'x');
        file_put_contents(
            (string)getenv('LOCALZET_TEST_HTTP3_NEGATIVE_FILE'),
            '/invalid-content-length=' . (int)$accepted . "\n",
            FILE_APPEND | LOCK_EX,
        );
        return;
    }

    $request->respond(
        200,
        ['content-type' => 'text/plain'],
        $request->method . ':' . $request->path . ':' . $request->body,
    );
};
$server->onMessage = $handleMessage;

$plainServer = new Server('http://127.0.0.1:' . (int)getenv('LOCALZET_TEST_HTTP_PORT'));
$plainServer->name = 'integration-http';
$plainServer->onMessage = $handleMessage;

Server::runAll();
