<?php

declare(strict_types=1);

/*
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace localzet\Server\Protocols\Grpc;

final class Message
{
    public static function encode(string $protobuf): string
    {
        $length = strlen($protobuf);
        if ($length > 0xffffffff) {
            throw new RpcException(Status::RESOURCE_EXHAUSTED, 'Message exceeds uint32 framing limit');
        }
        return "\x00" . pack('N', $length) . $protobuf;
    }

    public static function decodeUnary(string $body, int $maxBytes): string
    {
        if (strlen($body) < 5) {
            throw new RpcException(Status::INVALID_ARGUMENT, 'Incomplete message prefix');
        }
        $flag = ord($body[0]);
        if ($flag === 1) {
            throw new RpcException(Status::UNIMPLEMENTED, 'Compressed messages are unsupported');
        }
        if ($flag !== 0) {
            throw new RpcException(Status::INVALID_ARGUMENT, 'Invalid message flag');
        }
        // Сравниваем объявленный uint32 до выделения или копирования payload.
        $length = unpack('Nlength', substr($body, 1, 4))['length'];
        if ($length < 0 || $length > $maxBytes) {
            throw new RpcException(Status::RESOURCE_EXHAUSTED, 'Request message exceeds limit');
        }
        if ($length !== strlen($body) - 5) {
            throw new RpcException(Status::INVALID_ARGUMENT, 'Unary call requires exactly one complete message');
        }
        return substr($body, 5);
    }
}
