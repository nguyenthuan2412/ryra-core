<?php

namespace Ryra\Core\Schedule\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Schedule\Attributes\Schedule as ScheduleAttribute;
use Ryra\Core\Schedule\ScheduleManager;
use Ryra\Core\Schedule\ScheduleResult;
use Ryra\Core\Schedule\ScheduleWorker;

class WorkerTestSchedule
{
    /** @var string[] */
    public static array $calls = [];

    #[ScheduleAttribute('* * * * *', name: 'every-minute')]
    public function everyMinute(): string
    {
        self::$calls[] = 'every-minute';

        return 'ok';
    }

    #[ScheduleAttribute('0 0 * * *', name: 'midnight')]
    public function midnight(): void
    {
        self::$calls[] = 'midnight';
    }

    #[ScheduleAttribute('* * * * *', name: 'failing')]
    public function failing(): never
    {
        self::$calls[] = 'failing';

        throw new \RuntimeException('worker-boom');
    }
}

class OverlappingTestSchedule
{
    public static int $calls = 0;

    #[ScheduleAttribute('* * * * *', name: 'slow', withoutOverlapping: true)]
    public function slow(): void
    {
        self::$calls++;

        \Swoole\Coroutine::sleep(0.1);
    }
}

class ScheduleWorkerTest extends TestCase
{
    protected function setUp(): void
    {
        WorkerTestSchedule::$calls = [];
        OverlappingTestSchedule::$calls = 0;
    }

    private function manager(): ScheduleManager
    {
        return (new ScheduleManager(resolver: fn (string $class) => new $class()))
            ->register(WorkerTestSchedule::class);
    }

    private function at(string $datetime): DateTimeImmutable
    {
        return new DateTimeImmutable($datetime, new DateTimeZone('UTC'));
    }

    public function test_run_once_only_executes_due_schedules(): void
    {
        $worker = new ScheduleWorker($this->manager());

        $results = $worker->runOnce($this->at('2025-05-13 12:30:00'));

        $this->assertSame(['every-minute', 'failing'], \array_keys($results));
        $this->assertSame(['every-minute', 'failing'], WorkerTestSchedule::$calls);
        $this->assertArrayNotHasKey('midnight', $results);
    }

    public function test_run_once_calls_callback_for_each_result(): void
    {
        $worker = new ScheduleWorker($this->manager());
        $reported = [];

        $worker->runOnce(
            $this->at('2025-05-13 12:30:00'),
            function (ScheduleResult $result) use (&$reported): void {
                $reported[] = $result->entry->name();
            },
        );

        $this->assertSame(['every-minute', 'failing'], $reported);
    }

    public function test_run_once_result_flags_success_and_failure(): void
    {
        $worker = new ScheduleWorker($this->manager());

        $results = $worker->runOnce($this->at('2025-05-13 12:30:00'));

        $this->assertTrue($results['every-minute']->succeeded());
        $this->assertSame('ok', $results['every-minute']->value);

        $this->assertTrue($results['failing']->failed());
        $this->assertSame('worker-boom', $results['failing']->exception->getMessage());
    }

    public function test_run_entries_can_run_a_subset(): void
    {
        $manager = $this->manager();
        $worker = new ScheduleWorker($manager);
        $entry = $manager->get('midnight');

        $results = $worker->runEntries(['midnight' => $entry]);

        $this->assertSame(['midnight'], \array_keys($results));
        $this->assertSame(['midnight'], WorkerTestSchedule::$calls);
    }

    public function test_dispatch_runs_due_schedules_in_coroutines(): void
    {
        if (!\extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required.');
        }

        $worker = new ScheduleWorker($this->manager());
        $reported = [];

        \Swoole\Coroutine\run(function () use ($worker, &$reported): void {
            $worker->dispatch(
                $this->at('2025-05-13 12:30:00'),
                onResult: function (ScheduleResult $result) use (&$reported): void {
                    $reported[] = $result->entry->name();
                },
            );

            \Swoole\Coroutine::sleep(0.05);
        });

        \sort($reported);
        $this->assertSame(['every-minute', 'failing'], $reported);
    }

    public function test_dispatch_skips_overlapping_schedule_while_running(): void
    {
        if (!\extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required.');
        }

        $manager = (new ScheduleManager(resolver: fn (string $class) => new $class()))
            ->register(OverlappingTestSchedule::class);
        $worker = new ScheduleWorker($manager);
        $now = $this->at('2025-05-13 12:30:00');

        $skipped = [];
        $first = [];
        $second = [];
        $third = [];

        \Swoole\Coroutine\run(function () use ($worker, $now, &$skipped, &$first, &$second, &$third): void {
            $first = $worker->dispatch($now);
            $second = $worker->dispatch(
                $now,
                onSkip: function ($entry, string $reason) use (&$skipped): void {
                    $skipped[] = [$entry->name(), $reason];
                },
            );

            \Swoole\Coroutine::sleep(0.15);

            $third = $worker->dispatch($now);
            \Swoole\Coroutine::sleep(0.15);
        });

        $this->assertSame(['slow'], $first);
        $this->assertSame([], $second);
        $this->assertCount(1, $skipped);
        $this->assertSame('slow', $skipped[0][0]);
        $this->assertSame(['slow'], $third);
        $this->assertSame(2, OverlappingTestSchedule::$calls);
    }

    public function test_work_stops_when_receiving_sigint(): void
    {
        if (!\extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required.');
        }

        $worker = new ScheduleWorker($this->manager());

        \Swoole\Coroutine\run(function () use ($worker): void {
            \Swoole\Timer::after(200, function (): void {
                \Swoole\Process::kill(\getmypid(), \SIGINT);
            });

            $worker->work();
        });

        // Reaching this line means the loop exited cleanly after the signal.
        $this->assertTrue(true);
    }
}
