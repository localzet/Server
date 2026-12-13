<?php

declare(strict_types=1);

/*
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace localzet\Server\Protocols\Grpc;

use InvalidArgumentException;

/** Incremental parser for gRPC's 1-byte flag and 4-byte big-endian length envelope. */
final class StreamDecoder
{
    private string $buffer = '';
    /** @var list<string> */
    private array $messages = [];
    private int $queuedBytes = 0;
    private int $queuedStorageBytes = 0;
    private bool $finished = false;

    public function __construct(private readonly int $maxMessageBytes, private readonly int $maxBufferedBytes)
    {
        if ($maxMessageBytes < 0 || $maxBufferedBytes < 5 || $maxBufferedBytes < $maxMessageBytes + 5) {
            throw new InvalidArgumentException('Invalid gRPC decoder limits.');
        }
    }

    public function push(string $bytes): void
    {
        if ($this->finished) {
            throw new RpcException(Status::INVALID_ARGUMENT, 'Bytes received after end of gRPC body');
        }
        if ($bytes === '') {
            return;
        }
        if ($this->queuedStorageBytes + strlen($this->buffer) + strlen($bytes) > $this->maxBufferedBytes) {
            throw new RpcException(Status::RESOURCE_EXHAUSTED, 'Buffered gRPC data exceeds limit');
        }
        $this->buffer .= $bytes;
        while (strlen($this->buffer) >= 5) {
            $flag = ord($this->buffer[0]);
            if ($flag === 1) {
                throw new RpcException(Status::UNIMPLEMENTED, 'Compressed messages are unsupported');
            }
            if ($flag !== 0) {
                throw new RpcException(Status::INVALID_ARGUMENT, 'Invalid message flag');
            }
            $length = unpack('Nlength', substr($this->buffer, 1, 4))['length'];
            if ($length > $this->maxMessageBytes) {
                throw new RpcException(Status::RESOURCE_EXHAUSTED, 'Request message exceeds limit');
            }
            $frameLength = 5 + $length;
            if (strlen($this->buffer) < $frameLength) {
                break;
            }
            $this->messages[] = substr($this->buffer, 5, $length);
            $this->queuedBytes += $length;
            $this->queuedStorageBytes += $frameLength;
            if ($this->queuedStorageBytes > $this->maxBufferedBytes) {
                throw new RpcException(Status::RESOURCE_EXHAUSTED, 'Queued gRPC messages exceed limit');
            }
            $this->buffer = (string)substr($this->buffer, $frameLength);
        }
    }

    public function nextMessage(): ?string
    {
        if ($this->messages === []) {
            return null;
        }
        $message = array_shift($this->messages);
        $this->queuedBytes -= strlen($message);
        $this->queuedStorageBytes -= strlen($message) + 5;
        return $message;
    }

    public function finish(): void
    {
        $this->finished = true;
        if ($this->buffer !== '') {
            throw new RpcException(Status::INVALID_ARGUMENT, 'Incomplete gRPC message frame');
        }
    }
}
