<?php

declare(strict_types=1);

/*
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use localzet\Server;
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Events\Select;
use localzet\Server\Protocols\Http;
use localzet\Server\Protocols\Http\Http1BodyStream;
use localzet\Server\Protocols\HttpBodyStreamInterface;
use localzet\Server\Protocols\HttpStreamRequestInterface;

function httpStreamCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "OK: $message\n";
}

$cancelStream = null;
$cancelCount = 0;
$cancelReadEvents = [];
$cancelStream = new Http1BodyStream(
    static function (): void {
    },
    static function () use (&$cancelCount, &$cancelStream): void {
        $cancelCount++;
        $cancelStream->cancel();
    },
);
$cancelStream->onReadable(static function (HttpBodyStreamInterface $stream) use (&$cancelReadEvents): void {
    if ($stream->read(8) === 'data') {
        $stream->cancel();
    }
    $cancelReadEvents[] = [$stream->read(8), $stream->isComplete()];
});
$cancelStream->append('data');
httpStreamCheck($cancelStream->read(1) === null && $cancelStream->isComplete(), 'cancelled body stream exposes terminal EOF');
httpStreamCheck($cancelCount === 1 && count($cancelReadEvents) === 2, 'cancellation callbacks are idempotent under reentrancy');

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
    throw new RuntimeException('Unable to create buffered HTTP trailer fixture.');
}
[$socket, $peer] = $pair;
$bufferedConnection = new TcpConnection(new Select(), $socket);
$bufferedConnection->protocol = Http::class;
$tabTrailer = "POST /trailers HTTP/1.1\r\nHost: localhost\r\nTransfer-Encoding: chunked\r\n\r\n0\r\nX-Trace: ok\tvalue\r\n\r\n";
$tabLength = Http::input($tabTrailer, $bufferedConnection);
$tabRequest = Http::decode(substr($tabTrailer, 0, $tabLength), $bufferedConnection);
httpStreamCheck($tabRequest->trailer('x-trace') === "ok\tvalue", 'buffered trailer values allow HTAB');
$bufferedConnection->destroy();
fclose($peer);

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
    throw new RuntimeException('Unable to create invalid buffered HTTP trailer fixture.');
}
[$socket, $peer] = $pair;
stream_set_blocking($peer, false);
$bufferedConnection = new TcpConnection(new Select(), $socket);
$bufferedConnection->protocol = Http::class;
$invalidTrailer = "POST /trailers HTTP/1.1\r\nHost: localhost\r\nTransfer-Encoding: chunked\r\n\r\n0\r\nX-Trace: ok\x01bad\r\n\r\n";
httpStreamCheck(Http::input($invalidTrailer, $bufferedConnection) === 0, 'buffered parser rejects forbidden trailer control octets');
httpStreamCheck(str_contains((string)fread($peer, 1024), '400 Bad Request'), 'buffered invalid trailer receives 400 response');
$bufferedConnection->destroy();
fclose($peer);

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
    throw new RuntimeException('Unable to create HTTP stream socket pair.');
}
[$socket, $peer] = $pair;
stream_set_blocking($peer, false);
$loop = new Select();
$server = new Server();
$server->onHttpStreamRequest = null;
$connection = new TcpConnection($loop, $socket);
$connection->server = $server;
$connection->protocol = Http::class;
$connection->onMessage = static fn (TcpConnection $connection, mixed $message) => $server->dispatchMessage($connection, $message);

$received = '';
$eof = false;
$streamRequests = 0;
$response = null;
$server->onHttpStreamRequest = static function (HttpStreamRequestInterface $request) use (&$received, &$eof, &$streamRequests, &$response): void {
    $streamRequests++;
    $body = $request->getBodyStream();
    $body->onReadable(static function (HttpBodyStreamInterface $body) use (&$received, &$eof, &$response, $request): void {
        while (($part = $body->read(128)) !== '') {
            if ($part === null) {
                $eof = true;
                $response = $request->respondStream(200, ['Content-Type' => 'text/plain']);
                $accepted = $response->write($received);
                if ($accepted !== strlen($received) || !$response->finish(['X-Body-Bytes' => (string)$accepted])) {
                    throw new RuntimeException('Unable to finish HTTP streaming response.');
                }
                break;
            }
            $received .= $part;
        }
        if ($body->isComplete() && !$eof) {
            $part = $body->read(1);
            if ($part === null) {
                $eof = true;
                $response = $request->respondStream(200, ['Content-Type' => 'text/plain']);
                $accepted = $response->write($received);
                if ($accepted !== strlen($received) || !$response->finish(['X-Body-Bytes' => (string)$accepted])) {
                    throw new RuntimeException('Unable to finish HTTP streaming response.');
                }
            }
        }
    });
};

fwrite($peer, "POST /stream HTTP/1.1\r\nHost: localhost\r\nContent-Length: 5\r\n\r\n");
$connection->baseRead($socket);
httpStreamCheck($streamRequests === 1, 'dispatches request after headers, before body');
httpStreamCheck($received === '', 'does not invent body bytes before they arrive');

fwrite($peer, 'he');
$connection->baseRead($socket);
httpStreamCheck($received === 'he', 'delivers fragmented fixed-length body');

fwrite($peer, "lloGET /next HTTP/1.1\r\nHost: localhost\r\n\r\n");
$connection->baseRead($socket);
httpStreamCheck($received === 'hello' && $eof, 'finishes fixed-length body before preserving pipelined bytes');
httpStreamCheck($streamRequests === 2, 'dispatches the next pipelined request after response completion');
httpStreamCheck($response?->isComplete() === true, 'finishes stream response');
$wire = stream_get_contents($peer);
httpStreamCheck(str_contains($wire, "Transfer-Encoding: chunked\r\n"), 'frames unknown-length response as chunked');
httpStreamCheck(str_contains($wire, "5\r\nhello\r\n0\r\nX-Body-Bytes: 5\r\n\r\n"), 'writes response data and validated trailers');
$connection->destroy();
fclose($peer);

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
    throw new RuntimeException('Unable to create invalid streaming trailer fixture.');
}
[$socket, $peer] = $pair;
stream_set_blocking($peer, false);
$loop = new Select();
$server = new Server();
$connection = new TcpConnection($loop, $socket);
$connection->server = $server;
$connection->protocol = Http::class;
$connection->onMessage = static fn (TcpConnection $connection, mixed $message) => $server->dispatchMessage($connection, $message);
$server->onHttpStreamRequest = static function (HttpStreamRequestInterface $request): void {
    $request->respondStream(200, ['Content-Length' => '0'])->finish();
};
fwrite($peer, "POST /bad-trailer HTTP/1.1\r\nHost: localhost\r\nTransfer-Encoding: chunked\r\n\r\n0\r\nX-Test: ok\x01bad\r\n\r\n");
$connection->baseRead($socket);
$wire = stream_get_contents($peer);
preg_match_all('/HTTP\\/1\\.1 [0-9]{3} /', $wire, $statusLines);
httpStreamCheck(count($statusLines[0]) === 1 && str_starts_with($wire, 'HTTP/1.1 200 '), 'closes malformed streaming trailers without injecting a second status line');
httpStreamCheck(feof($peer), 'closes the connection after malformed framing follows a started response');
fclose($peer);

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
    throw new RuntimeException('Unable to create backpressure HTTP stream socket pair.');
}
[$socket, $peer] = $pair;
stream_set_blocking($socket, false);
stream_set_blocking($peer, false);
$prefilled = 0;
while (true) {
    $written = fwrite($socket, str_repeat('p', 8192));
    if ($written === false || $written === 0) {
        break;
    }
    $prefilled += $written;
}
$connection = new TcpConnection(new Select(), $socket);
$server = new Server();
$server->onHttpStreamRequest = static function (): void {
};
$connection->server = $server;
$connection->protocol = Http::class;
$head = "POST /out HTTP/1.1\r\nHost: localhost\r\nContent-Length: 0\r\n\r\n";
$headerLength = Http::input($head, $connection);
$request = Http::decode(substr($head, 0, $headerLength), $connection);
$stream = $request->respondStream(200);
$payload = str_repeat('w', 65536);
httpStreamCheck($stream->write($payload) === 0, 'reports response backpressure while headers are queued');
$writableCalled = false;
$acceptedAfterDrain = 0;
$stream->onWritable(static function ($stream) use (&$writableCalled, &$acceptedAfterDrain, $payload): void {
    $writableCalled = true;
    $acceptedAfterDrain = $stream->write($payload);
});
$drained = 0;
while ($drained < $prefilled) {
    $part = fread($peer, 65536);
    if ($part === false || $part === '') {
        break;
    }
    $drained += strlen($part);
}
$connection->baseWrite($socket);
httpStreamCheck($writableCalled && $acceptedAfterDrain === strlen($payload), 'notifies the response producer after queued headers drain');
$connection->destroy();
fclose($peer);

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
    throw new RuntimeException('Unable to create cancellation HTTP stream socket pair.');
}
[$socket, $peer] = $pair;
stream_set_blocking($peer, false);
$loop = new Select();
$server = new Server();
$connection = new TcpConnection($loop, $socket);
$connection->server = $server;
$connection->protocol = Http::class;
$connection->onMessage = static fn (TcpConnection $connection, mixed $message) => $server->dispatchMessage($connection, $message);
$cancelledRequests = [];
$server->onHttpStreamRequest = static function (HttpStreamRequestInterface $request) use (&$cancelledRequests): void {
    $cancelledRequests[] = $request->getPath();
    if ($request->getPath() === '/cancel') {
        $request->getBodyStream()->cancel();
        $response = $request->respondStream(204);
        $response->finish();
        return;
    }
    $request->respondStream(204)->finish();
};
fwrite($peer, "POST /cancel HTTP/1.1\r\nHost: localhost\r\nContent-Length: 4\r\n\r\ndataGET /after HTTP/1.1\r\nHost: localhost\r\n\r\n");
$connection->baseRead($socket);
httpStreamCheck($cancelledRequests === ['/cancel', '/after'], 'cancellation drains the framed body before dispatching the next request');
$connection->destroy();
fclose($peer);

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
    throw new RuntimeException('Unable to create malformed HTTP stream socket pair.');
}
[$socket, $peer] = $pair;
stream_set_blocking($peer, false);
$loop = new Select();
$server = new Server();
$connection = new TcpConnection($loop, $socket);
$connection->server = $server;
$connection->protocol = Http::class;
$connection->onMessage = static fn (TcpConnection $connection, mixed $message) => $server->dispatchMessage($connection, $message);
$dispatched = false;
$server->onHttpStreamRequest = static function () use (&$dispatched): void {
    $dispatched = true;
};
fwrite($peer, "POST /invalid HTTP/1.1\r\nHost: localhost\r\nTransfer-Encoding: chunked\r\n\r\nnot-hex\r\n");
$connection->baseRead($socket);
$wire = stream_get_contents($peer);
httpStreamCheck($dispatched && str_contains($wire, '400 Bad Request'), 'rejects malformed chunk framing after bounded header dispatch');
$connection->destroy();
fclose($peer);

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
    throw new RuntimeException('Unable to create chunked HTTP stream socket pair.');
}
[$socket, $peer] = $pair;
stream_set_blocking($peer, false);
$loop = new Select();
$server = new Server();
$connection = new TcpConnection($loop, $socket);
$connection->server = $server;
$connection->protocol = Http::class;
$connection->onMessage = static fn (TcpConnection $connection, mixed $message) => $server->dispatchMessage($connection, $message);
$chunkedBody = '';
$chunkedTrailers = [];
$server->onHttpStreamRequest = static function (HttpStreamRequestInterface $request) use (&$chunkedBody, &$chunkedTrailers): void {
    $body = $request->getBodyStream();
    $body->onReadable(static function (HttpBodyStreamInterface $body) use (&$chunkedBody, &$chunkedTrailers, $request): void {
        while (($part = $body->read(64)) !== '') {
            if ($part === null) {
                $chunkedTrailers = $request->getTrailers();
                $response = $request->respondStream(200, ['Content-Length' => '5']);
                if ($response->write($chunkedBody) !== 5 || !$response->finish()) {
                    throw new RuntimeException('Unable to finish fixed-length response.');
                }
                break;
            }
            $chunkedBody .= $part;
        }
        if ($body->isComplete() && $chunkedTrailers === []) {
            $chunkedTrailers = $request->getTrailers();
            $response = $request->respondStream(200, ['Content-Length' => '5']);
            if ($response->write($chunkedBody) !== 5 || !$response->finish()) {
                throw new RuntimeException('Unable to finish fixed-length response.');
            }
        }
    });
};
fwrite($peer, "POST /chunked HTTP/1.1\r\nHost: localhost\r\nTransfer-Encoding: chunked\r\n\r\n2\r\nhe\r\n3\r\nllo\r\n0\r\nX-Test: ok\tvalue\r\n\r\n");
$connection->baseRead($socket);
httpStreamCheck($chunkedBody === 'hello', 'decodes fragmented HTTP chunk framing');
httpStreamCheck(($chunkedTrailers['x-test'] ?? null) === "ok\tvalue", 'exposes validated request trailers with legal HTAB');
$wire = stream_get_contents($peer);
httpStreamCheck(str_contains($wire, "Content-Length: 5\r\n") && str_ends_with($wire, "\r\n\r\nhello"), 'enforces declared response length framing');
$connection->destroy();
fclose($peer);

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
    throw new RuntimeException('Unable to create bounded HTTP stream socket pair.');
}
[$socket, $peer] = $pair;
$connection = new TcpConnection(new Select(), $socket);
$server = new Server();
$server->onHttpStreamRequest = static function (): void {
};
$connection->server = $server;
$connection->protocol = Http::class;
$head = "POST /large HTTP/1.1\r\nHost: localhost\r\nContent-Length: 300000\r\n\r\n";
$headerLength = Http::input($head, $connection);
$request = Http::decode(substr($head, 0, $headerLength), $connection);
$largeBody = $request->getBodyStream();
$bytes = str_repeat('x', 300000);
$offset = 0;
while ($offset < strlen($bytes)) {
    $accepted = Http::input(substr($bytes, $offset), $connection);
    if ($accepted === 0) {
        break;
    }
    Http::decode(substr($bytes, $offset, $accepted), $connection);
    $offset += $accepted;
}
httpStreamCheck($offset === 262144, 'caps queued request body at 256 KiB');
httpStreamCheck(Http::input(substr($bytes, $offset), $connection) === 0, 'pauses request parsing while the body queue is full');
httpStreamCheck(strlen($largeBody->read(131072) ?? '') === 131072, 'consumer releases body queue capacity');
$tail = substr($bytes, $offset);
while ($tail !== '') {
    $acceptedTail = Http::input($tail, $connection);
    if ($acceptedTail === 0) {
        break;
    }
    Http::decode(substr($tail, 0, $acceptedTail), $connection);
    $tail = substr($tail, $acceptedTail);
}
httpStreamCheck($tail === '', 'resumes parsing when the consumer drains the queue');
$connection->destroy();
fclose($peer);

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
    throw new RuntimeException('Unable to create disconnect HTTP stream socket pair.');
}
[$socket, $peer] = $pair;
$connection = new TcpConnection(new Select(), $socket);
$server = new Server();
$server->onHttpStreamRequest = static function (): void {
};
$connection->server = $server;
$connection->protocol = Http::class;
$head = "POST /disconnect HTTP/1.1\r\nHost: localhost\r\nContent-Length: 4\r\n\r\n";
$headerLength = Http::input($head, $connection);
$request = Http::decode(substr($head, 0, $headerLength), $connection);
$body = $request->getBodyStream();
$connection->destroy();
$closedBodyFailed = false;
try {
    $body->read(8);
} catch (RuntimeException) {
    $closedBodyFailed = true;
}
httpStreamCheck($closedBodyFailed, 'fails and releases an incomplete body stream when the connection closes');
fclose($peer);
