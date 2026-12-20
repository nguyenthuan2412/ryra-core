<?php

namespace Ryra\Core\Schedule\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class Schedule
{
    /**
     * @param string $cron Cron expression with 5 fields (minute hour day-of-month month day-of-week)
     * @param string|null $name Unique name; defaults to "ClassName::methodName"
     * @param string|null $timezone Timezone used to evaluate the expression; defaults to the PHP default timezone
     * @param bool $withoutOverlapping Skip a run while the previous run of the same schedule is still running,
     *                                also in another process of the same machine (not on another server)
     */
    public function __construct(
        public readonly string $cron,
        public readonly ?string $name = null,
        public readonly ?string $timezone = null,
        public readonly bool $withoutOverlapping = false,
    ) {}
}
