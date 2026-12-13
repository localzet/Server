<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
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
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use localzet\Server;
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Protocols\Grpc\RpcException;
use localzet\Server\Protocols\Grpc\Status;
use localzet\Server\Protocols\Grpc\RequestStream;
use localzet\Server\Protocols\Grpc\ResponseWriter;
use localzet\Server\Protocols\Grpc\Server as GrpcStreamingServer;
use localzet\Server\Protocols\Grpc\UnaryServer;
use localzet\Server\Protocols\Http2Request;
use localzet\Server\Protocols\HttpRequestInterface;
use localzet\Server\Protocols\HttpStreamRequestInterface;
use localzet\Timer;

Server::$pidFile = (string)getenv('LOCALZET_TEST_HTTP2_PID_FILE');
Server::$statusFile = (string)getenv('LOCALZET_TEST_HTTP2_STATUS_FILE');
Server::$logFile = (string)getenv('LOCALZET_TEST_HTTP2_LOG_FILE');

$server = new Server('https://127.0.0.1:' . (int)getenv('LOCALZET_TEST_HTTP2_PORT'));
$server->name = 'integration-http2';
$server->count = 1;
$grpc = new UnaryServer(1024);
$grpc->register('/localzet.test.Echo/Unary', static fn (string $message): string => $message);
$grpc->register('/localzet.test.Echo/Denied', static function (): string {
    throw new RpcException(Status::PERMISSION_DENIED, 'Access denied %');
});
$grpc->register('/localzet.test.Echo/Internal', static function (): string {
    throw new RuntimeException('private implementation detail');
});
$streamingMode = getenv('LOCALZET_TEST_HTTP2_STREAMING') === '1';
if ($streamingMode) {
    $streamingGrpc = new GrpcStreamingServer();
    $streamingGrpc->unary('/localzet.test.Echo/Unary', static fn (string $message): string => $message);
    $streamingGrpc->serverStreaming('/localzet.test.Echo/Expand', static function (string $message, ResponseWriter $writer): void {
        $writer->writeMessage($message . '-1');
        $writer->writeMessage($message . '-2');
        $writer->finish();
    });
    $streamingGrpc->serverStreaming('/localzet.test.Echo/Delayed', static function (string $message, ResponseWriter $writer): void {
        Timer::delay(0.2, static function () use ($message, $writer): void {
            $writer->writeMessage($message);
            $writer->finish();
        });
    });
    $streamingGrpc->clientStreaming('/localzet.test.Echo/Collect', static function (RequestStream $request, ResponseWriter $response): void {
        $messages = [];
        $request->onMessage(static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });
        $request->onEnd(static function () use (&$messages, $response): void {
            $response->writeMessage(implode(',', $messages));
            $response->finish();
        });
    });
    $streamingGrpc->bidiStreaming('/localzet.test.Echo/Chat', static function (RequestStream $request, ResponseWriter $response): void {
        $request->onMessage(static function (string $message) use ($response): void {
            $response->writeMessage($message);
        });
        $request->onEnd(static fn () => $response->finish());
    });
    $server->onHttpStreamRequest = static function (HttpStreamRequestInterface $request) use ($streamingGrpc): void {
        if ($request->getPath() !== '/stream') {
            if ($streamingGrpc->handle($request) !== null) {
                return;
            }
            if ($request instanceof \localzet\Server\Protocols\Http2Request) {
                $request->respond(404);
            }
            return;
        }
        $response = $request->respondStream(200, ['content-type' => 'text/plain', 'content-length' => '64']);
        $hash = hash_init('sha256');
        $consume = null;
        $consume = static function () use (&$consume, $request, $response, $hash): void {
            while (($chunk = $request->getBodyStream()->read(32768)) !== null) {
                if ($chunk === '') {
                    $request->getBodyStream()->onReadable(static fn () => $consume());
                    return;
                }
                hash_update($hash, $chunk);
            }
            $request->getBodyStream()->onReadable(null);
            $digest = hash_final($hash);
            $accepted = $response->write($digest);
            if ($accepted !== strlen($digest) || !$response->finish()) {
                throw new RuntimeException('HTTP/2 streaming response backpressure was not resumed.');
            }
        };
        $consume();
    };
}
$server->onHttpRequest = static function (HttpRequestInterface $request, TcpConnection $connection) use ($grpc): void {
    if ($request instanceof Http2Request && $grpc->handle($request) !== null) {
        return;
    }
    if ($request->getPath() === '/shutdown') {
        $request->respond(200, ['content-type' => 'text/plain'], 'draining');
        Server::requestShutdown(0, 'HTTP/2 integration drain');
        return;
    }

    if ($request->getPath() === '/hold') {
        Timer::add(0.25, static fn () => $request->respond(200, ['content-type' => 'text/plain'], 'accepted'), [], false);
        return;
    }

    if ($request->getPath() === '/close' || $request->getPath() === '/end') {
        $request->respond(200, ['content-type' => 'application/octet-stream'], str_repeat('z', 512 * 1024));
        if ($request->getPath() === '/close') {
            $connection->close();
        } else {
            $connection->end();
        }
        return;
    }

    $status = $request->getPath() === '/first' ? 201 : 202;
    $respond = static fn () => $request->respond($status, ['content-type' => 'text/plain'], $request->getPath());
    if ($request->getPath() === '/first') {
        Timer::add(0.1, $respond, [], false);
        return;
    }
    $respond();
};

Server::runAll();
