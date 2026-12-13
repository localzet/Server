<?php

declare(strict_types=1);

/*
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace localzet\Server\Protocols\Grpc;

use Closure;
use localzet\Server\Protocols\HttpBodyStreamInterface;
use Throwable;

/** Reads complete gRPC messages from an asynchronously arriving HTTP body. */
final class RequestStream
{
    private StreamDecoder $decoder;
    private ?Closure $messageHandler = null;
    private ?Closure $endHandler = null;
    private ?Closure $errorHandler = null;
    private ?Closure $cancelHandler = null;
    private bool $started = false;
    private bool $pumping = false;
    private bool $pending = false;
    private bool $ended = false;
    private bool $cancelled = false;

    public function __construct(
        private readonly HttpBodyStreamInterface $body,
        int $maxMessageBytes,
        int $maxBufferedBytes,
    ) {
        $this->decoder = new StreamDecoder($maxMessageBytes, $maxBufferedBytes);
    }

    /** @param Closure(string):void $handler */
    public function onMessage(Closure $handler): void
    {
        $this->messageHandler = $handler;
    }
    /** @param Closure():void $handler */
    public function onEnd(Closure $handler): void
    {
        $this->endHandler = $handler;
    }
    /** @param Closure(RpcException):void $handler */
    public function onError(Closure $handler): void
    {
        $this->errorHandler = $handler;
    }
    /** @param Closure():void $handler */
    public function onCancelled(Closure $handler): void
    {
        $this->cancelHandler = $handler;
    }

    public function start(): void
    {
        if ($this->started || $this->ended || $this->cancelled) {
            return;
        }
        $this->started = true;
        $this->pump();
    }

    public function cancel(): void
    {
        if ($this->cancelled || $this->ended) {
            return;
        }
        $this->cancelled = true;
        $this->body->onReadable(null);
        $this->body->cancel();
    }

    public function isEnded(): bool
    {
        return $this->ended;
    }
    public function isCancelled(): bool
    {
        return $this->cancelled || $this->body->isCancelled();
    }

    private function pump(): void
    {
        if ($this->pumping) {
            $this->pending = true;
            return;
        }
        if ($this->ended || $this->cancelled) {
            return;
        }
        $this->pumping = true;
        try {
            do {
                $this->pending = false;
                if ($this->body->isCancelled()) {
                    $this->dispatchCancellation();
                    return;
                }
                while (($chunk = $this->body->read(16 * 1024)) !== null) {
                    if ($this->body->isCancelled()) {
                        $this->cancelled = true;
                        $this->body->onReadable(null);
                        if ($this->cancelHandler !== null) {
                            ($this->cancelHandler)();
                        }
                        return;
                    }
                    if ($chunk === '') {
                        $this->body->onReadable(fn () => $this->pump());
                        break;
                    }
                    $this->decoder->push($chunk);
                    while (($message = $this->decoder->nextMessage()) !== null) {
                        if ($this->messageHandler !== null) {
                            ($this->messageHandler)($message);
                        }
                    }
                }
                if ($chunk === null) {
                    if ($this->body->isCancelled()) {
                        $this->dispatchCancellation();
                        return;
                    }
                    $this->decoder->finish();
                    $this->ended = true;
                    $this->body->onReadable(null);
                    if ($this->endHandler !== null) {
                        ($this->endHandler)();
                    }
                }
            } while ($this->pending && !$this->ended && !$this->cancelled);
        } catch (RpcException $e) {
            $this->ended = true;
            $this->body->onReadable(null);
            $this->body->cancel();
            if ($this->errorHandler !== null) {
                ($this->errorHandler)($e);
            }
        } catch (Throwable) {
            $error = new RpcException(Status::INTERNAL, 'Internal server error');
            $this->ended = true;
            $this->body->onReadable(null);
            $this->body->cancel();
            if ($this->errorHandler !== null) {
                ($this->errorHandler)($error);
            }
        } finally {
            $this->pumping = false;
        }
    }

    private function dispatchCancellation(): void
    {
        if ($this->cancelled || $this->ended) {
            return;
        }
        $this->cancelled = true;
        $this->body->onReadable(null);
        if ($this->cancelHandler !== null) {
            ($this->cancelHandler)();
        }
    }
}
