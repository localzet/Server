<?php

declare(strict_types=1);

/*
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace localzet\Server\Protocols\Grpc;

use InvalidArgumentException;
use RuntimeException;

final class RpcException extends RuntimeException
{
    public function __construct(public readonly Status $status, string $message = '')
    {
        if ($status === Status::OK) {
            throw new InvalidArgumentException('RPC error must have a non-OK status.');
        }
        parent::__construct($message, $status->value);
    }
}
