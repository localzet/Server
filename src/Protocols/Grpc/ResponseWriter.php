<?php

declare(strict_types=1);

/*
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace localzet\Server\Protocols\Grpc;

use localzet\Server\Protocols\HttpResponseStreamInterface;

/** Frames gRPC responses while respecting the HTTP transport's write budget. */
final class ResponseWriter
{
    private string $pending = '';
    private bool $finishRequested = false;
    private bool $finished = false;
    private Status $status = Status::OK;
    private string $message = '';
    private ?\Closure $writableHandler = null;

    public function __construct(
        private readonly HttpResponseStreamInterface $response,
        private readonly int $maxMessageBytes,
        private readonly int $maxQueuedBytes,
        private readonly ?\Closure $onComplete = null,
    ) {
        $this->response->onWritable(fn () => $this->pump());
    }

    public function writeMessage(string $message): bool
    {
        if ($this->finishRequested || $this->finished) {
            return false;
        }
        if (strlen($message) > $this->maxMessageBytes) {
            $this->finish(Status::RESOURCE_EXHAUSTED, 'Response message exceeds limit');
            return false;
        }
        $frame = Message::encode($message);
        if (strlen($this->pending) + strlen($frame) > $this->maxQueuedBytes) {
            return false;
        }
        $this->pending .= $frame;
        $this->pump();
        return true;
    }

    public function finish(Status $status = Status::OK, string $message = ''): bool
    {
        if ($this->finished || $this->finishRequested) {
            return false;
        }
        $this->finishRequested = true;
        $this->status = $status;
        $this->message = $message;
        $this->pump();
        return true;
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }
    public function isClosed(): bool
    {
        return $this->response->isComplete();
    }
    public function onWritable(?\Closure $handler): void
    {
        $this->writableHandler = $handler;
    }

    private function pump(): void
    {
        if ($this->finished || $this->response->isComplete()) {
            $this->finished = true;
            return;
        }
        while ($this->pending !== '') {
            $accepted = $this->response->write($this->pending);
            if ($accepted <= 0) {
                return;
            }
            $this->pending = (string)substr($this->pending, $accepted);
        }
        if (!$this->finishRequested && $this->writableHandler !== null) {
            $handler = $this->writableHandler;
            $this->writableHandler = null;
            $handler($this);
            if ($this->pending !== '') {
                return;
            }
        }
        if (!$this->finishRequested) {
            return;
        }
        $trailers = ['grpc-status' => (string)$this->status->value];
        if ($this->message !== '') {
            $trailers['grpc-message'] = rawurlencode(substr($this->message, 0, 1024));
        }
        $this->finished = $this->response->finish($trailers);
        if ($this->finished) {
            ($this->onComplete)?->__invoke();
        }
    }
}
