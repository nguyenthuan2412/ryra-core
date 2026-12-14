<?php

namespace Ryra\Core\Schedule;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use Ryra\Core\Schedule\Attributes\Schedule;

class ScheduleEntry
{
    private ?DateTimeZone $timezone = null;

    public function __construct(
        public readonly string $key,
        public readonly string $class,
        public readonly string $method,
        public readonly Schedule $schedule,
        public readonly CronExpression $expression,
    ) {
        if ($schedule->timezone !== null && $schedule->timezone !== '') {
            try {
                $this->timezone = new DateTimeZone($schedule->timezone);
            } catch (\Throwable $e) {
                throw new InvalidArgumentException(
                    "Invalid timezone \"{$schedule->timezone}\" for schedule \"{$key}\".",
                    0,
                    $e,
                );
            }
        }
    }

    public function name(): string
    {
        return $this->schedule->name ?? $this->key;
    }

    public function cron(): string
    {
        return $this->schedule->cron;
    }

    public function withoutOverlapping(): bool
    {
        return $this->schedule->withoutOverlapping;
    }

    public function isDue(?DateTimeInterface $now = null): bool
    {
        $now ??= new DateTimeImmutable('now');

        if ($this->timezone !== null) {
            $now = DateTimeImmutable::createFromInterface($now)->setTimezone($this->timezone);
        }

        return $this->expression->matches($now);
    }
}
