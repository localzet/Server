<?php

declare(strict_types=1);

use localzet\Server\Protocols\Grpc\Message;
use localzet\Server\Protocols\Grpc\RpcException;
use localzet\Server\Protocols\Grpc\Status;
use localzet\Server\Protocols\Grpc\UnaryServer;

require dirname(__DIR__) . '/vendor/autoload.php';

foreach (['', "\x00\xff", str_repeat('x', 1024)] as $payload) {
    $encoded = Message::encode($payload);
    if (strlen($encoded) !== 5 + strlen($payload)
        || Message::decodeUnary($encoded, strlen($payload)) !== $payload) {
        throw new RuntimeException('gRPC message round trip failed.');
    }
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
echo "GRPC_FRAMING_AND_REGISTRATION=ok\n";
