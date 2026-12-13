<?php

declare(strict_types=1);

/*
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace localzet\Server\Protocols\Grpc;

use Closure;
use InvalidArgumentException;
use localzet\Server\Protocols\Http2Request;
use localzet\Server\Protocols\HttpStreamRequestInterface;
use Throwable;

/** gRPC service dispatcher for unary and streaming RPCs over HTTP/2. */
final class Server
{
    /** @var array<string,array{mode:string,handler:Closure}> */
    private array $methods = [];

    public function __construct(
        private readonly int $maxMessageBytes = 1024 * 1024,
        private readonly int $maxQueuedBytes = 1024 * 1024 + 5,
    ) {
        if ($maxMessageBytes < 0 || $maxMessageBytes > 64 * 1024 * 1024 - 5
            || $maxQueuedBytes < $maxMessageBytes + 5 || $maxQueuedBytes > 64 * 1024 * 1024) {
            throw new InvalidArgumentException('Invalid gRPC server limits.');
        }
    }

    /** @param Closure(string,CallContext):string $handler */
    public function unary(string $path, Closure $handler): void
    {
        $this->register($path, 'unary', $handler);
    }
    /** @param Closure(string,ResponseWriter,CallContext):void $handler */
    public function serverStreaming(string $path, Closure $handler): void
    {
        $this->register($path, 'server', $handler);
    }
    /** @param Closure(RequestStream,ResponseWriter,CallContext):void $handler */
    public function clientStreaming(string $path, Closure $handler): void
    {
        $this->register($path, 'client', $handler);
    }
    /** @param Closure(RequestStream,ResponseWriter,CallContext):void $handler */
    public function bidiStreaming(string $path, Closure $handler): void
    {
        $this->register($path, 'bidi', $handler);
    }

    /** null means the request is ordinary HTTP; otherwise it was handled. */
    public function handle(HttpStreamRequestInterface $request): ?bool
    {
        if ($request->getProtocolVersion() !== '2' || !$request instanceof Http2Request) {
            return null;
        }
        $headers = $request->getHeaders();
        $contentTypes = $headers['content-type'] ?? [];
        if (!is_array($contentTypes)) {
            $contentTypes = [$contentTypes];
        }
        $contentType = strtolower(trim(explode(';', (string)($contentTypes[0] ?? ''))[0]));
        if (!str_starts_with($contentType, 'application/grpc')) {
            return null;
        }
        if (count($contentTypes) !== 1 || !in_array($contentType, ['application/grpc', 'application/grpc+proto'], true)) {
            return $request->respond(415);
        }
        if ($request->getMethod() !== 'POST') {
            return $request->respond(405, ['allow' => 'POST']);
        }

        $timeout = null;
        $timeoutError = null;
        try {
            $timeout = self::timeoutSeconds($headers);
        } catch (RpcException $e) {
            $timeoutError = $e;
        }
        $response = $request->respondStream(200, [
            'content-type' => 'application/grpc+proto',
        ]);
        $context = new CallContext($headers, $timeout);
        $writer = new ResponseWriter($response, $this->maxMessageBytes, $this->maxQueuedBytes, $context->complete(...));
        $inbound = new RequestStream($request->getBodyStream(), $this->maxMessageBytes, $this->maxQueuedBytes);
        if ($timeoutError !== null) {
            $writer->finish($timeoutError->status, $timeoutError->getMessage());
            $inbound->cancel();
            return true;
        }
        $context->onCancel(static function (Status $status, string $message) use ($inbound, $writer): void {
            $inbound->cancel();
            $writer->finish($status, $message);
        });
        $inbound->onCancelled(static fn () => $context->cancel());
        $inbound->onError(static fn (RpcException $e) => $writer->finish($e->status, $e->getMessage()));

        $method = $this->methods[$request->getPath()] ?? null;
        if ($method === null) {
            $writer->finish(Status::UNIMPLEMENTED, 'Unknown method');
            $inbound->cancel();
            return true;
        }
        $encodings = $headers['grpc-encoding'] ?? ['identity'];
        if (!is_array($encodings)) {
            $encodings = [$encodings];
        }
        if (count($encodings) !== 1 || strtolower((string)$encodings[0]) !== 'identity') {
            $writer->finish(Status::UNIMPLEMENTED, 'Unsupported message encoding');
            $inbound->cancel();
            return true;
        }

        if (in_array($method['mode'], ['client', 'bidi'], true)) {
            try {
                ($method['handler'])($inbound, $writer, $context);
            } catch (RpcException $e) {
                $writer->finish($e->status, $e->getMessage());
            } catch (Throwable) {
                $writer->finish(Status::INTERNAL, 'Internal server error');
            }
            $inbound->start();
            return true;
        }

        $count = 0;
        $message = '';
        $inbound->onMessage(static function (string $item) use (&$count, &$message, $inbound, $writer): void {
            if (++$count !== 1) {
                $inbound->cancel();
                $writer->finish(Status::INVALID_ARGUMENT, 'Unary call requires exactly one request message');
                return;
            }
            $message = $item;
        });
        $inbound->onEnd(function () use (&$count, &$message, $method, $writer, $context): void {
            if ($count !== 1) {
                $writer->finish(Status::INVALID_ARGUMENT, 'Unary call requires exactly one request message');
                return;
            }
            try {
                if ($method['mode'] === 'unary') {
                    $result = ($method['handler'])($message, $context);
                    if (!is_string($result)) {
                        throw new RpcException(Status::INTERNAL, 'RPC handler returned an invalid response');
                    }
                    if ($writer->writeMessage($result)) {
                        $writer->finish();
                    } else {
                        $writer->finish(Status::RESOURCE_EXHAUSTED, 'Response message exceeds limit');
                    }
                    return;
                }
                ($method['handler'])($message, $writer, $context);
            } catch (RpcException $e) {
                $writer->finish($e->status, $e->getMessage());
            } catch (Throwable) {
                $writer->finish(Status::INTERNAL, 'Internal server error');
            }
        });
        $inbound->start();
        return true;
    }

    private function register(string $path, string $mode, Closure $handler): void
    {
        if (preg_match('~^/[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*/[A-Za-z_][A-Za-z0-9_]*$~D', $path) !== 1
            || isset($this->methods[$path])) {
            throw new InvalidArgumentException('Invalid or duplicate gRPC method.');
        }
        $this->methods[$path] = ['mode' => $mode, 'handler' => $handler];
    }

    /** @param array<string,mixed> $headers */
    private static function timeoutSeconds(array $headers): ?float
    {
        $values = $headers['grpc-timeout'] ?? [];
        if (!is_array($values)) {
            $values = [$values];
        }
        if ($values === []) {
            return null;
        }
        if (count($values) !== 1 || preg_match('/^([0-9]{1,8})([HMSmun])$/D', (string)$values[0], $matches) !== 1) {
            throw new RpcException(Status::INVALID_ARGUMENT, 'Invalid timeout');
        }
        $unit = ['H' => 3600, 'M' => 60, 'S' => 1, 'm' => 0.001, 'u' => 0.000001, 'n' => 0.000000001][$matches[2]];
        return max(0.000001, (float)$matches[1] * $unit);
    }
}
