<?php

declare(strict_types=1);

namespace Ryra\Core\Schedule\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Schedule\ScheduleManager;
use Ryra\Core\Schedule\ScheduleResult;
use Ryra\Core\Schedule\ScheduleWorker;
use Swoole\Coroutine;
use Swoole\Timer;

require_once __DIR__ . '/ScheduleFixtures.php';

final class ScheduleLoopTest extends TestCase
{
    private ScheduleManager $manager;

    protected function setUp(): void
    {
        CommandFixture::$calls = [];
        SlowFixture::$calls = 0;
        $this->manager = new ScheduleManager(resolver: static fn (string $class) => new $class());
    }

    protected function tearDown(): void
    {
        \Swoole\Runtime::enableCoroutine(0);
        Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL]);
    }

    public function test_each_minute_is_dispatched_once_even_if_the_timer_ticks_more_often(): void
    {
        $this->manager->register(CommandFixture::class);
        $worker = new FastScheduleWorker($this->manager);
        $minutes = $results = [];

        $worker->work(
            function (DateTimeImmutable $now, array $due) use ($worker, &$minutes): void {
                $minutes[] = $now->format('Y-m-d H:i');
                $this->assertSame(['mail:send', 'report'], \array_keys($due));
                $worker->stop(); // the loop ends at its next check, up to 200 ms and 10 ticks later
            },
            static function (ScheduleResult $result) use (&$results): void {
                $results[] = $result->entry->name();
            },
        );

        $this->assertNotEmpty($minutes);
        $this->assertSame(\array_unique($minutes), $minutes);
        $this->assertSame(2 * \count($minutes), \count($results));
        $this->assertSame([], \iterator_to_array(Timer::list()), 'no timer is left');
    }

    public function test_work_inside_a_coroutine(): void
    {
        $worker = new FastScheduleWorker($this->manager);
        $ticks = 0;

        Coroutine\run(static function () use ($worker, &$ticks): void {
            $worker->work(static function () use ($worker, &$ticks): void {
                $ticks++;
                $worker->stop();
            });
        });

        $this->assertGreaterThan(0, $ticks);
    }

    public function test_stop_before_the_first_minute(): void
    {
        $this->manager->register(CommandFixture::class);
        $worker = new ScheduleWorker($this->manager);

        Coroutine\run(static function () use ($worker): void {
            Coroutine::create(static function () use ($worker): void {
                Coroutine::sleep(0.05);
                $worker->stop();
            });
            $started = \microtime(true);
            $worker->work();
            self::assertLessThan(5, \microtime(true) - $started);
        });

        $this->assertSame([], \iterator_to_array(Timer::list()));
    }

    public function test_the_first_tick_is_aligned_to_the_next_minute(): void
    {
        $delay = (new FastScheduleWorker($this->manager))->realDelay();
        $tick = \microtime(true) + $delay / 1000;

        $this->assertGreaterThan(0, $delay);
        $this->assertLessThanOrEqual(60000, $delay);
        $this->assertEqualsWithDelta(\round($tick / 60) * 60, $tick, 0.1);
    }

    /** Like "schedule:run" started by cron every minute while the previous one is still running. */
    public function test_without_overlapping_between_two_workers(): void
    {
        $this->manager->register(SlowFixture::class);

        Coroutine\run(function (): void {
            (new ScheduleWorker($this->manager))->dispatch();
            (new ScheduleWorker($this->manager))->runOnce();
        });

        $this->assertSame(1, SlowFixture::$calls);
    }

    /**
     * Runs in another process: an exception that leaves a coroutine ends PHP.
     */
    public function test_a_callback_that_throws_does_not_end_the_process(): void
    {
        $autoload = \dirname((new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php';
        $code = \sprintf(
            'require %s; require %s;
            $manager = (new Ryra\Core\Schedule\ScheduleManager(resolver: fn ($class) => new $class()))
                ->register(Ryra\Core\Schedule\Tests\CommandFixture::class);
            Swoole\Coroutine\run(function () use ($manager) {
                (new Ryra\Core\Schedule\ScheduleWorker($manager))->dispatch(onResult: fn () => throw new Exception("x"));
            });
            echo "alive";',
            \var_export($autoload, true),
            \var_export(__DIR__ . '/ScheduleFixtures.php', true),
        );

        \exec(\escapeshellarg(\PHP_BINARY) . ' -r ' . \escapeshellarg($code) . ' 2>&1', $output);

        $this->assertStringEndsWith('alive', \implode("\n", $output));
    }

    public function test_the_exception_of_a_callback_is_logged(): void
    {
        $this->manager->register(CommandFixture::class);
        $instance = new \ReflectionProperty(App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);
        $log = new class {
            public array $messages = [];

            public function get(): static
            {
                return $this;
            }

            public function error(string|\Stringable $error): void
            {
                $this->messages[] = $error instanceof \Throwable ? $error->getMessage() : $error;
            }
        };
        App::getInstance()->singleton('log', static fn () => $log);

        try {
            Coroutine\run(function (): void {
                (new ScheduleWorker($this->manager))->dispatch(
                    onTick: static fn () => throw new \RuntimeException('tick'),
                    onResult: static fn (ScheduleResult $result) => throw new \RuntimeException($result->entry->key),
                );
            });
        } finally {
            $instance->setValue(null, $previous);
        }

        $this->assertSame(['tick', 'mail:send', 'report'], $log->messages);
        $this->assertSame(['mail', 'report'], CommandFixture::$calls);
    }

    public function test_the_exception_of_a_callback_without_a_log_service(): void
    {
        $this->manager->register(CommandFixture::class);
        $file = \tempnam(\sys_get_temp_dir(), 'log');
        $previousLog = \ini_set('error_log', $file);
        $instance = new \ReflectionProperty(App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);

        try {
            Coroutine\run(function (): void {
                (new ScheduleWorker($this->manager))->dispatch(onTick: static fn () => throw new \RuntimeException('tick'));
            });
            $this->assertStringContainsString('Schedule callback failed: RuntimeException: tick', \file_get_contents($file));
        } finally {
            $instance->setValue(null, $previous);
            \ini_set('error_log', (string) $previousLog);
            \unlink($file);
        }
    }
}
