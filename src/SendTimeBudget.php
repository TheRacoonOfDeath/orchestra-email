<?php

declare(strict_types=1);

namespace Orchestra\Email;

use Closure;

/**
 * How long one request may spend sending emails, in total over all its batches: a cron run that
 * sends reminders for several projects, or the request in which a user clicks Send.
 *
 * PHP's `max_execution_time` does not count the time spent waiting for the mail server, so without
 * this, sending could keep a PHP process busy for minutes. What is left stays queued for the next
 * batch.
 */
final class SendTimeBudget
{
    public const SECONDS = 20;

    /** @var Closure(): float */
    private readonly Closure $now;

    private ?float $startedAt = null;

    /**
     * @param (Closure(): float)|null $now The current time in seconds
     */
    public function __construct(?Closure $now = null, private readonly float $seconds = self::SECONDS)
    {
        $this->now = $now ?? static fn (): float => \microtime(true);
    }

    /**
     * Starts the budget at the first batch of the request; later calls keep that start.
     */
    public function start(): void
    {
        $this->startedAt ??= ($this->now)();
    }

    public function exhausted(): bool
    {
        return $this->startedAt !== null && ($this->now)() - $this->startedAt >= $this->seconds;
    }
}
