<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Support;

use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

/** An in-memory Sentry transport that keeps what it was asked to send. */
final class RecordingTransport implements TransportInterface
{
    /** @var list<Event> */
    public array $sent = [];

    /** @param bool $accepts false simulates an unreachable Sentry: the send is recorded but refused */
    public function __construct(private readonly bool $accepts = true)
    {
    }

    public function send(Event $event): Result
    {
        $this->sent[] = $event;

        return $this->accepts
            ? new Result(ResultStatus::success(), $event)
            : new Result(ResultStatus::failed());
    }

    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }
}
