<?php

declare(strict_types=1);

/*
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace localzet\Server\Protocols\Grpc;

use Closure;
use localzet\Timer;

/** Deadline and cancellation state shared by one RPC's readers and writer. */
final class CallContext
{
    private bool $cancelled = false;
    private ?Status $cancellationStatus = null;
    private string $cancellationMessage = 'Cancelled';
    private ?Closure $cancelHandler = null;
    private ?int $timerId = null;

    /** @param array<string,mixed> $metadata */
    public function __construct(public readonly array $metadata, ?float $timeoutSeconds = null)
    {
        if ($timeoutSeconds !== null) {
            $this->timerId = Timer::delay($timeoutSeconds, fn () => $this->cancel(Status::DEADLINE_EXCEEDED, 'Deadline exceeded'));
        }
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }
    public function isDeadlineExceeded(): bool
    {
        return $this->cancellationStatus === Status::DEADLINE_EXCEEDED;
    }
    public function onCancel(Closure $handler): void
    {
        $this->cancelHandler = $handler;
        if ($this->cancelled) {
            $handler($this->cancellationStatus ?? Status::CANCELLED, $this->cancellationMessage);
        }
    }

    public function cancel(Status $status = Status::CANCELLED, string $message = 'Cancelled'): void
    {
        if ($this->cancelled) {
            return;
        }
        $this->cancelled = true;
        $this->cancellationStatus = $status;
        $this->cancellationMessage = $message;
        if ($this->timerId !== null) {
            Timer::del($this->timerId);
            $this->timerId = null;
        }
        if ($this->cancelHandler !== null) {
            ($this->cancelHandler)($status, $message);
        }
    }

    public function complete(): void
    {
        if ($this->timerId !== null) {
            Timer::del($this->timerId);
        }
        $this->timerId = null;
    }
}
