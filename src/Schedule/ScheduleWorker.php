<?php

namespace Ryra\Core\Schedule;

use DateTimeImmutable;
use DateTimeInterface;
use Ryra\Core\App;
use Ryra\Core\Coroutine\Coroutine;
use Ryra\Core\Log\Log;
use Swoole\Coroutine as SwooleCo;
use Swoole\Process;
use Swoole\Timer;

class ScheduleWorker
{
    protected const SKIP_REASON = 'previous run is still running';

    /** @var array<string, true> */
    protected array $running = [];

    protected bool $stopping = false;

    public function __construct(
        protected ScheduleManager $schedules,
        protected int $intervalMs = 60000,
        protected ?ScheduleLock $lock = null,
    ) {
        // The path of the code is part of the name: two applications may have schedules with the same name.
        $this->lock ??= new ScheduleLock(\sys_get_temp_dir() . '/ryra-schedule-' . \sha1(__DIR__));
    }

    /**
     * Run every due schedule once, synchronously, then return the results.
     *
     * @return array<string, ScheduleResult>
     */
    public function runOnce(?DateTimeInterface $now = null, ?callable $onResult = null, ?callable $onSkip = null): array
    {
        $now ??= new DateTimeImmutable('now');

        return $this->runEntries($this->schedules->due($now), $onResult, $onSkip);
    }

    /**
     * Run the given schedule entries once in order. Skipped entries have no result.
     *
     * @param iterable<string, ScheduleEntry> $entries
     * @return array<string, ScheduleResult>
     */
    public function runEntries(iterable $entries, ?callable $onResult = null, ?callable $onSkip = null): array
    {
        $results = [];

        foreach ($entries as $key => $entry) {
            $result = $this->execute($entry);
            if ($result === null) {
                if ($onSkip !== null) {
                    $onSkip($entry, self::SKIP_REASON);
                }
                continue;
            }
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
     * A schedule that is running in another process is skipped later, inside its coroutine.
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

        $this->notify($onTick, $now, $due);

        $dispatched = [];

        foreach ($due as $key => $entry) {
            if ($entry->withoutOverlapping() && isset($this->running[$key])) {
                $this->notify($onSkip, $entry, self::SKIP_REASON);
                continue;
            }

            $this->running[$key] = true;
            $dispatched[] = $key;

            Coroutine::create(function () use ($entry, $key, $onResult, $onSkip): void {
                try {
                    $result = $this->execute($entry);
                } finally {
                    unset($this->running[$key]);
                }

                $result === null
                    ? $this->notify($onSkip, $entry, self::SKIP_REASON)
                    : $this->notify($onResult, $result);
            });
        }

        return $dispatched;
    }

    /**
     * Null when the schedule is already running in another process.
     */
    protected function execute(ScheduleEntry $entry): ?ScheduleResult
    {
        if (!$entry->withoutOverlapping()) {
            return $this->schedules->execute($entry);
        }

        $result = null;
        try {
            $this->lock->run($entry, function () use ($entry, &$result): void {
                $result = $this->schedules->execute($entry);
            });
        } catch (\Throwable $e) {
            // Without a lock the task may already be running: report it instead of running it twice.
            $result = new ScheduleResult($entry, exception: $e, startedAt: new DateTimeImmutable('now'));
        }

        return $result;
    }

    /**
     * Call a callback of the caller. In a coroutine or a timer, its exception would end the whole process.
     */
    protected function notify(?callable $callback, mixed ...$arguments): void
    {
        if ($callback === null) {
            return;
        }

        try {
            $callback(...$arguments);
        } catch (\Throwable $e) {
            App::hasService('log')
                ? Log::error($e)
                : \error_log('Schedule callback failed: ' . $e);
        }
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
        $timerId = Timer::after($this->millisecondsToNextMinute(), function () use (&$timerId, $tick): void {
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

    protected function millisecondsToNextMinute(): int
    {
        $now = \microtime(true);
        $nextMinute = (int) (\floor($now / 60) + 1) * 60;

        return \max(1, (int) \ceil(($nextMinute - $now) * 1000));
    }
}
