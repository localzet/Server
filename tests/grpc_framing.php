<?php

declare(strict_types=1);

/*
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use localzet\Server\Protocols\Grpc\CallContext;
use localzet\Server\Protocols\Grpc\Message;
use localzet\Server\Protocols\Grpc\RpcException;
use localzet\Server\Protocols\Grpc\RequestStream;
use localzet\Server\Protocols\Grpc\Status;
use localzet\Server\Protocols\Grpc\StreamDecoder;
use localzet\Server\Protocols\Grpc\UnaryServer;
use localzet\Server\Protocols\HttpBodyStreamInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

foreach (['', "\x00\xff", str_repeat('x', 1024)] as $payload) {
    $encoded = Message::encode($payload);
    if (strlen($encoded) !== 5 + strlen($payload)
        || Message::decodeUnary($encoded, strlen($payload)) !== $payload) {
        throw new RuntimeException('gRPC message round trip failed.');
    }
}
$decoder = new StreamDecoder(1024, 1029);
$wire = Message::encode('first') . Message::encode('') . Message::encode('third');
foreach (str_split($wire, 2) as $part) {
    $decoder->push($part);
}
$decoder->finish();
if ($decoder->nextMessage() !== 'first' || $decoder->nextMessage() !== '' || $decoder->nextMessage() !== 'third'
    || $decoder->nextMessage() !== null) {
    throw new RuntimeException('Incremental gRPC framing lost or reordered messages.');
}
foreach ([
    ['', Status::INVALID_ARGUMENT],
    ["\x00\x00", Status::INVALID_ARGUMENT],
    ["\x02" . pack('N', 0), Status::INVALID_ARGUMENT],
    ["\x01" . pack('N', 0), Status::UNIMPLEMENTED],
    ["\x00" . pack('N', 10) . 'abc', Status::INVALID_ARGUMENT],
    ["\x00" . pack('N', 0) . 'x', Status::INVALID_ARGUMENT],
    [Message::encode('a') . Message::encode('b'), Status::INVALID_ARGUMENT],
    ["\x00\xff\xff\xff\xff", Status::RESOURCE_EXHAUSTED],
    [Message::encode(str_repeat('x', 1025)), Status::RESOURCE_EXHAUSTED],
] as [$wire, $expected]) {
    try {
        Message::decodeUnary($wire, 1024);
        throw new RuntimeException('Malformed gRPC frame accepted.');
    } catch (RpcException $e) {
        if ($e->status !== $expected) {
            throw new RuntimeException('Incorrect framing error status.', 0, $e);
        }
    }
}
$server = new UnaryServer();
$server->register('/example.Echo/Unary', static fn (string $x): string => $x);
foreach (['/example.Echo/Unary', '/missing-method', '/bad?query/x'] as $path) {
    try {
        $server->register($path, static fn (string $x): string => $x);
        throw new RuntimeException('Invalid or duplicate gRPC method accepted.');
    } catch (InvalidArgumentException) {
    }
}
$context = new CallContext([]);
$context->cancel(Status::DEADLINE_EXCEEDED, 'Deadline exceeded');
$cancellation = null;
$context->onCancel(static function (Status $status, string $message) use (&$cancellation): void {
    $cancellation = [$status, $message];
});
if ($cancellation !== [Status::DEADLINE_EXCEEDED, 'Deadline exceeded']) {
    throw new RuntimeException('Late cancellation handler lost the original deadline state.');
}
$context->complete();
$cancelledBody = new class () implements HttpBodyStreamInterface {
    public function read(int $maxBytes): ?string
    {
        return null;
    }
    public function onReadable(?\Closure $callback): void
    {
    }
    public function cancel(): void
    {
    }
    public function isComplete(): bool
    {
        return false;
    }
    public function isCancelled(): bool
    {
        return true;
    }
};
$requestStream = new RequestStream($cancelledBody, 1024, 2048);
$requestEnded = false;
$requestCancelled = false;
$requestStream->onEnd(static function () use (&$requestEnded): void {
    $requestEnded = true;
});
$requestStream->onCancelled(static function () use (&$requestCancelled): void {
    $requestCancelled = true;
});
$requestStream->start();
if ($requestEnded || !$requestCancelled || !$requestStream->isCancelled()) {
    throw new RuntimeException('Cancelled gRPC request was dispatched as a clean end.');
}
echo "GRPC_FRAMING_AND_REGISTRATION=ok\n";
