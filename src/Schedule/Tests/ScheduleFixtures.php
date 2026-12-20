<?php

declare(strict_types=1);

namespace Ryra\Core\Schedule\Tests;

use Ryra\Core\Schedule\Attributes\Schedule;
use Ryra\Core\Schedule\ScheduleManager;
use Ryra\Core\Schedule\ScheduleWorker;
use Swoole\Coroutine;

class CommandFixture
{
    /** @var list<string> */
    public static array $calls = [];

    #[Schedule('* * * * *', name: 'mail:send')]
    public function mail(): void
    {
        self::$calls[] = 'mail';
    }

    #[Schedule('* * * * *', name: 'report')]
    public function report(): void
    {
        self::$calls[] = 'report';
    }

    /** 31 February: never due. */
    #[Schedule('0 0 31 2 *', name: 'never')]
    public function never(): void
    {
        self::$calls[] = 'never';
    }
}

class FailingFixture
{
    #[Schedule('* * * * *', name: 'broken')]
    public function broken(): void
    {
        throw new \RuntimeException('disk is full');
    }
}

class SlowFixture
{
    public static int $calls = 0;

    #[Schedule('* * * * *', name: 'slow', withoutOverlapping: true)]
    public function slow(): void
    {
        self::$calls++;
        Coroutine::sleep(0.1);
    }
}

/**
 * Reaches the "next minute" at once and then ticks every 20 ms.
 */
class FastScheduleWorker extends ScheduleWorker
{
    public function __construct(ScheduleManager $schedules)
    {
        parent::__construct($schedules, 20);
    }

    public function realDelay(): int
    {
        return parent::millisecondsToNextMinute();
    }

    protected function millisecondsToNextMinute(): int
    {
        return 1;
    }
}
