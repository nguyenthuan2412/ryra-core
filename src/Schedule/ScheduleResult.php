<?php

namespace Ryra\Core\Schedule;

use DateTimeImmutable;

final class ScheduleResult
{
    public function __construct(
        public readonly ScheduleEntry $entry,
        public readonly mixed $value = null,
        public readonly ?\Throwable $exception = null,
        public readonly float $durationMs = 0.0,
        public readonly ?DateTimeImmutable $startedAt = null,
    ) {}

    public function failed(): bool
    {
        return $this->exception !== null;
    }

    public function succeeded(): bool
    {
        return $this->exception === null;
    }
}
