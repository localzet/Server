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
use Throwable;

/**
 * Буферизованный unary gRPC поверх HTTP/2. Обработчик получает сериализованный
 * protobuf, а не произвольный PHP-объект: сериализацию выбирает приложение.
 */
final class UnaryServer
{
    /** @var array<string, Closure(string,Http2Request):string> */
    private array $methods = [];

    public function __construct(private readonly int $maxMessageBytes = 4 * 1024 * 1024)
    {
        if ($maxMessageBytes < 0 || $maxMessageBytes > 64 * 1024 * 1024 - 5) {
            throw new InvalidArgumentException('Invalid gRPC message limit.');
        }
    }

    /** @param Closure(string,Http2Request):string $handler */
    public function register(string $path, Closure $handler): void
    {
        if (preg_match('~^/[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*/[A-Za-z_][A-Za-z0-9_]*$~D', $path) !== 1
            || isset($this->methods[$path])) {
            throw new InvalidArgumentException('Invalid or duplicate gRPC method.');
        }
        $this->methods[$path] = $handler;
    }

    /** null: обычный HTTP-запрос; bool: результат передачи gRPC-ответа. */
    public function handle(Http2Request $request): ?bool
    {
        $headers = $request->getHeaders();
        $types = $headers['content-type'] ?? [];
        $type = strtolower(trim(explode(';', $types[0] ?? '')[0]));
        if (!str_starts_with($type, 'application/grpc')) {
            return null;
        }
        if (count($types) !== 1 || !in_array($type, ['application/grpc', 'application/grpc+proto'], true)) {
            return $request->respond(415);
        }
        if ($request->getMethod() !== 'POST') {
            return $request->respond(405, ['allow' => 'POST']);
        }
        $handler = $this->methods[$request->getPath()] ?? null;
        if ($handler === null) {
            return $this->error($request, Status::UNIMPLEMENTED, 'Unknown method');
        }
        $encodings = $headers['grpc-encoding'] ?? ['identity'];
        if ($encodings !== ['identity']) {
            return $this->error($request, Status::UNIMPLEMENTED, 'Unsupported message encoding');
        }
        $timeout = $headers['grpc-timeout'] ?? [];
        $deadline = null;
        if ($timeout !== []) {
            if (count($timeout) !== 1 || preg_match('/^([0-9]{1,8})([HMSmun])$/D', $timeout[0], $matches) !== 1) {
                return $this->error($request, Status::INVALID_ARGUMENT, 'Invalid timeout');
            }
            $unit = ['H' => 3600, 'M' => 60, 'S' => 1, 'm' => 0.001, 'u' => 0.000001, 'n' => 0.000000001][$matches[2]];
            $deadline = hrtime(true) + (float)$matches[1] * $unit * 1e9;
        }
        try {
            $input = Message::decodeUnary($request->getBody(), $this->maxMessageBytes);
            if ($deadline !== null && hrtime(true) >= $deadline) {
                return $this->error($request, Status::DEADLINE_EXCEEDED, 'Deadline exceeded');
            }
            $output = $handler($input, $request);
            if ($deadline !== null && hrtime(true) >= $deadline) {
                return $this->error($request, Status::DEADLINE_EXCEEDED, 'Deadline exceeded');
            }
            if (strlen($output) > $this->maxMessageBytes) {
                return $this->error($request, Status::RESOURCE_EXHAUSTED, 'Response message exceeds limit');
            }
            $body = Message::encode($output);
        } catch (RpcException $e) {
            return $this->error($request, $e->status, $e->getMessage());
        } catch (Throwable) {
            // Внутренние исключения не раскрывают стек, секреты и детали приложения.
            return $this->error($request, Status::INTERNAL, 'Internal server error');
        }

        return $request->respond(200, ['content-type' => 'application/grpc+proto'], $body, ['grpc-status' => '0']);
    }

    private function error(Http2Request $request, Status $status, string $message): bool
    {
        // Trailers-only: один HEADERS блок с END_STREAM, без DATA.
        // Ограничиваем сообщение ошибки до кодирования (максимум 3x).
        return $request->respond(200, [
            'content-type' => 'application/grpc+proto',
            'grpc-status' => (string)$status->value,
            'grpc-message' => rawurlencode(substr($message, 0, 1024)),
            'grpc-accept-encoding' => 'identity',
        ]);
    }
}
