<?php

namespace Ryra\Core\Schedule;

use DateTimeImmutable;
use DateTimeInterface;
use Ryra\Core\Coroutine\Coroutine;
use Swoole\Coroutine as SwooleCo;
use Swoole\Process;
use Swoole\Timer;

class ScheduleWorker
{
    /** @var array<string, true> */
    protected array $running = [];

    protected bool $stopping = false;

    public function __construct(
        protected ScheduleManager $schedules,
        protected int $intervalMs = 60000,
    ) {}

    /**
     * Run every due schedule once, synchronously, then return the results.
     *
     * @return array<string, ScheduleResult>
     */
    public function runOnce(?DateTimeInterface $now = null, ?callable $onResult = null): array
    {
        $now ??= new DateTimeImmutable('now');

        return $this->runEntries($this->schedules->due($now), $onResult);
    }

    /**
     * Run the given schedule entries once in order.
     *
     * @param iterable<string, ScheduleEntry> $entries
     * @return array<string, ScheduleResult>
     */
    public function runEntries(iterable $entries, ?callable $onResult = null): array
    {
        $results = [];

        foreach ($entries as $key => $entry) {
            $result = $this->schedules->execute($entry);
            $results[$key] = $result;

            if ($onResult !== null) {
                $onResult($result);
            }
        }

        return $results;
    }

    /**
     * Keep the process alive and check for due schedules every $intervalMs
     * (default 60 seconds), aligned to the start of each minute.
     *
     * Callbacks:
     *  - $onTick(DateTimeImmutable $now, array<string, ScheduleEntry> $due)
     *  - $onResult(ScheduleResult $result)
     *  - $onSkip(ScheduleEntry $entry, string $reason)
     */
    public function work(?callable $onTick = null, ?callable $onResult = null, ?callable $onSkip = null): void
    {
        if (SwooleCo::getCid() > 0) {
            $this->loop($onTick, $onResult, $onSkip);

            return;
        }

        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        \Swoole\Coroutine\run(fn () => $this->loop($onTick, $onResult, $onSkip));
    }

    public function stop(): void
    {
        $this->stopping = true;
    }

    /**
     * Dispatch every schedule due at the given minute in its own coroutine.
     * Must be called from a coroutine context (e.g. Swoole timer callback).
     *
     * @return string[] Keys of the schedules that were dispatched.
     */
    public function dispatch(
        ?DateTimeInterface $now = null,
        ?callable $onTick = null,
        ?callable $onResult = null,
        ?callable $onSkip = null,
    ): array {
        $now ??= new DateTimeImmutable('now');
        $due = $this->schedules->due($now);

        if ($onTick !== null) {
            $onTick($now, $due);
        }

        $dispatched = [];

        foreach ($due as $key => $entry) {
            if ($entry->withoutOverlapping() && isset($this->running[$key])) {
                if ($onSkip !== null) {
                    $onSkip($entry, 'previous run is still running');
                }
                continue;
            }

            $this->running[$key] = true;
            $dispatched[] = $key;

            Coroutine::create(function () use ($entry, $key, $onResult): void {
                try {
                    $result = $this->schedules->execute($entry);
                } finally {
                    unset($this->running[$key]);
                }

                if ($onResult !== null) {
                    $onResult($result);
                }
            });
        }

        return $dispatched;
    }

    protected function loop(?callable $onTick, ?callable $onResult, ?callable $onSkip): void
    {
        $this->stopping = false;
        $signals = [];

        if (\defined('SIGTERM') && \defined('SIGINT')) {
            foreach ([SIGTERM, SIGINT] as $signal) {
                $signals[] = $signal;
                Process::signal($signal, function (): void {
                    $this->stopping = true;
                });
            }
        }

        $lastMinute = null;
        $tick = function () use (&$lastMinute, $onTick, $onResult, $onSkip): void {
            $now = new DateTimeImmutable('now');
            $minute = $now->format('Y-m-d H:i');

            // Avoid executing the same minute twice if the timer drifts or interval < 60s.
            if ($minute === $lastMinute) {
                return;
            }
            $lastMinute = $minute;

            $this->dispatch($now, $onTick, $onResult, $onSkip);
        };

        // Align the first tick to the next minute boundary, then tick every interval.
        $now = \microtime(true);
        $nextMinute = (int) (\floor($now / 60) + 1) * 60;
        $delayMs = \max(1, (int) \ceil(($nextMinute - $now) * 1000));

        $timerId = Timer::after($delayMs, function () use (&$timerId, $tick): void {
            $tick();
            $timerId = Timer::tick($this->intervalMs, $tick);
        });

        while (!$this->stopping) {
            SwooleCo::sleep(0.2);
        }

        if ($timerId !== null) {
            Timer::clear($timerId);
        }

        foreach ($signals as $signal) {
            Process::signal($signal, null);
        }
    }
}
