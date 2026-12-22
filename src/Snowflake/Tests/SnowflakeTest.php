<?php

namespace Ryra\Core\Snowflake\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Snowflake\Facade\Snowflake as SnowflakeFacade;
use Ryra\Core\Snowflake\MemorySequenceResolver;
use Ryra\Core\Snowflake\RedisSequenceResolver;
use Ryra\Core\Snowflake\SequenceResolver;
use Ryra\Core\Snowflake\Snowflake;
use Ryra\Core\Snowflake\SnowflakeException;
use Ryra\Core\Snowflake\SnowflakeServiceProvider;
use Ryra\Core\Snowflake\Sonyflake;

class SnowflakeTest extends TestCase
{
    private const int NOW = 1766400000000;

    private mixed $previousApp = null;

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            (new \ReflectionProperty(App::class, 'instance'))->setValue(null, $this->previousApp);
            $this->previousApp = null;
        }
    }

    /**
     * A generator whose clock is $clock->now.
     */
    private function snowflake(int $datacenter = 1, int|\Closure $worker = 2, ?object $clock = null): Snowflake
    {
        $clock ??= (object) ['now' => self::NOW];

        return new class ($datacenter, $worker, $clock) extends Snowflake {
            public function __construct(int $datacenter, int|\Closure $worker, public object $clock)
            {
                parent::__construct($datacenter, $worker);
            }

            public function getCurrentMillisecond(): int
            {
                return $this->clock->now;
            }
        };
    }

    private function sonyflake(int $machine = 3, ?object $clock = null): Sonyflake
    {
        $clock ??= (object) ['now' => self::NOW];

        return new class ($machine, $clock) extends Sonyflake {
            public function __construct(int $machine, public object $clock)
            {
                parent::__construct($machine);
            }

            public function getCurrentMillisecond(): int
            {
                return $this->clock->now;
            }
        };
    }

    // ==================== Snowflake ====================

    public function test_an_id_holds_time_datacenter_worker_and_sequence(): void
    {
        $snowflake = $this->snowflake(7, 19);

        $parts = $snowflake->parseId($snowflake->id(), true);

        $this->assertSame([
            'timestamp'  => self::NOW - Snowflake::DEFAULT_START_TIME,
            'sequence'   => 0,
            'workerid'   => 19,
            'datacenter' => 7,
        ], $parts);
        $this->assertSame(7, $snowflake->getDatacenterId());
        $this->assertSame(19, $snowflake->getWorkerId());
    }

    public function test_parse_id_gives_binary_parts_by_default(): void
    {
        $snowflake = $this->snowflake(1, 2);
        $snowflake->setSequenceResolver(static fn () => 5);

        $parts = $snowflake->parseId($snowflake->id());

        $this->assertSame(decbin(self::NOW - Snowflake::DEFAULT_START_TIME), $parts['timestamp']);
        $this->assertSame('000000000101', $parts['sequence']);
        $this->assertSame('00010', $parts['workerid']);
        $this->assertSame('00001', $parts['datacenter']);
    }

    public function test_ids_of_the_same_millisecond_count_up_then_borrow_the_next_one(): void
    {
        $snowflake = $this->snowflake();

        $ids = [];
        for ($i = 0; $i <= Snowflake::MAX_SEQUENCE_SIZE + 1; $i++) {
            $ids[] = $snowflake->id();
        }

        $this->assertSame(Snowflake::MAX_SEQUENCE_SIZE, $snowflake->parseId($ids[4095], true)['sequence']);
        $last = $snowflake->parseId($ids[4096], true);
        $this->assertSame([self::NOW - Snowflake::DEFAULT_START_TIME + 1, 0], [$last['timestamp'], $last['sequence']]);
        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertSame($ids, $this->sorted($ids));
    }

    public function test_ids_keep_growing_when_the_clock_goes_back(): void
    {
        $clock     = (object) ['now' => self::NOW];
        $snowflake = $this->snowflake(clock: $clock);

        $ids = [];
        for ($round = 0; $round < 20; $round++) {
            for ($i = 0; $i < 50; $i++) {
                $ids[] = $snowflake->id();
                $clock->now++;
            }
            $clock->now -= 50;
        }

        $this->assertCount(1000, array_unique($ids));
        $this->assertSame($ids, $this->sorted($ids));
    }

    public function test_a_new_millisecond_starts_the_sequence_again(): void
    {
        $clock     = (object) ['now' => self::NOW];
        $snowflake = $this->snowflake(clock: $clock);

        $snowflake->id();
        $snowflake->id();
        $clock->now += 5;

        $this->assertSame(0, $snowflake->parseId($snowflake->id(), true)['sequence']);
    }

    public function test_id_for_timestamp(): void
    {
        $snowflake = $this->snowflake();
        $moment    = new \DateTimeImmutable('2024-01-02 03:04:05.678 UTC');

        $first  = $snowflake->parseId($snowflake->idForTimestamp($moment), true);
        $second = $snowflake->parseId($snowflake->idForTimestamp(1704164645678), true);

        $this->assertSame(1704164645678 - Snowflake::DEFAULT_START_TIME, $first['timestamp']);
        $this->assertSame([$first['timestamp'], 1], [$second['timestamp'], $second['sequence']]);
        // It does not move the clock of id().
        $this->assertSame(self::NOW - Snowflake::DEFAULT_START_TIME, $snowflake->parseId($snowflake->id(), true)['timestamp']);
    }

    public function test_id_for_timestamp_borrows_the_next_millisecond_when_full(): void
    {
        $snowflake = $this->snowflake();
        $snowflake->setSequenceResolver(static fn (int $time) => $time === 1704164645678 ? 4096 : 0);

        $this->assertSame(1704164645679 - Snowflake::DEFAULT_START_TIME, $snowflake->parseId($snowflake->idForTimestamp(1704164645678), true)['timestamp']);
    }

    public function test_id_for_timestamp_before_the_start_time_is_refused(): void
    {
        $this->expectException(SnowflakeException::class);
        $this->expectExceptionMessage('The provided timestamp cannot be earlier than the start time');

        $this->snowflake()->idForTimestamp(Snowflake::DEFAULT_START_TIME - 1);
    }

    public function test_the_start_time(): void
    {
        $snowflake = $this->snowflake();
        $this->assertSame(Snowflake::DEFAULT_START_TIME, $snowflake->getStartTimeStamp());

        $this->assertSame($snowflake, $snowflake->setStartTimeStamp(self::NOW - 1000));
        $this->assertSame(self::NOW - 1000, $snowflake->getStartTimeStamp());
        $this->assertSame(1000, $snowflake->parseId($snowflake->id(), true)['timestamp']);
        $this->assertSame(0, $snowflake->setStartTimeStamp(self::NOW)->parseId($snowflake->idForTimestamp(self::NOW), true)['timestamp']);
    }

    public function test_a_start_time_in_the_future_is_refused(): void
    {
        $this->expectException(SnowflakeException::class);
        $this->expectExceptionMessage('The start time cannot be greater than the current time');

        $this->snowflake()->setStartTimeStamp(self::NOW + 1);
    }

    public function test_a_start_time_too_far_back_is_refused(): void
    {
        $this->snowflake()->setStartTimeStamp(self::NOW - ((1 << 41) - 1));

        $this->expectException(SnowflakeException::class);
        $this->expectExceptionMessage('The current microtime - starttime is not allowed to exceed -1 ^ (-1 << 41)');

        $this->snowflake()->setStartTimeStamp(self::NOW - (1 << 41));
    }

    public function test_ids_past_the_life_of_the_layout_are_refused(): void
    {
        $clock     = (object) ['now' => self::NOW];
        $snowflake = $this->snowflake(clock: $clock)->setStartTimeStamp(self::NOW - ((1 << 41) - 1));
        $this->assertNotEmpty($snowflake->id());

        $clock->now++;

        $this->expectException(SnowflakeException::class);
        $this->expectExceptionMessage('Exceeding the maximum life cycle of the algorithm');

        $snowflake->id();
    }

    public function test_the_largest_id_is_php_int_max(): void
    {
        $snowflake = $this->snowflake(31, 31)->setStartTimeStamp(self::NOW - ((1 << 41) - 1));
        $snowflake->setSequenceResolver(static fn () => Snowflake::MAX_SEQUENCE_SIZE);

        $this->assertSame((string) PHP_INT_MAX, $snowflake->id());
        $this->assertSame(['timestamp' => (1 << 41) - 1, 'sequence' => 4095, 'workerid' => 31, 'datacenter' => 31], $snowflake->parseId((string) PHP_INT_MAX, true));
    }

    public function test_the_ids_must_fit_their_bits(): void
    {
        foreach ([[32, 0, 'The datacenter id must be between 0 and 31, 32 given.'], [0, 32, 'The worker id must be between 0 and 31, 32 given.']] as [$datacenter, $worker, $message]) {
            try {
                (new Snowflake($datacenter, $worker))->id();
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }

        $this->assertSame([31, 31], [(new Snowflake(31, 31))->getDatacenterId(), (new Snowflake(31, 31))->getWorkerId()]);
    }

    public function test_negative_ids_pick_random_ones(): void
    {
        $seen = [];
        for ($i = 0; $i < 200; $i++) {
            $snowflake = new Snowflake();
            $seen[]    = $snowflake->getDatacenterId();
            $seen[]    = $snowflake->getWorkerId();
        }

        $this->assertGreaterThanOrEqual(0, min($seen));
        $this->assertLessThanOrEqual(31, max($seen));
        $this->assertGreaterThan(10, count(array_unique($seen)));
    }

    public function test_the_real_clock(): void
    {
        $snowflake = new Snowflake(0, 0);

        $this->assertEqualsWithDelta(microtime(true) * 1000, $snowflake->getCurrentMillisecond(), 5);
        $this->assertEqualsWithDelta(microtime(true) * 1000 - Snowflake::DEFAULT_START_TIME, $snowflake->parseId($snowflake->id(), true)['timestamp'], 5);
    }

    public function test_sequence_resolvers(): void
    {
        $snowflake = $this->snowflake();
        $this->assertNull($snowflake->getSequenceResolver());
        $this->assertInstanceOf(MemorySequenceResolver::class, $snowflake->getDefaultSequenceResolver());
        $this->assertSame($snowflake->getDefaultSequenceResolver(), $snowflake->getDefaultSequenceResolver());

        $closure = static fn (int $time) => 9;
        $this->assertSame($snowflake, $snowflake->setSequenceResolver($closure));
        $this->assertSame($closure, $snowflake->getSequenceResolver());
        $this->assertSame(9, $snowflake->parseId($snowflake->id(), true)['sequence']);

        $resolver = new class implements SequenceResolver {
            public array $times = [];

            public function sequence(int $currentTime): int
            {
                $this->times[] = $currentTime;

                return 3;
            }
        };
        $snowflake->setSequenceResolver($resolver);
        $this->assertSame(3, $snowflake->parseId($snowflake->id(), true)['sequence']);
        $this->assertSame([self::NOW], $resolver->times);
    }

    public function test_the_worker_id_is_read_again_in_a_forked_process(): void
    {
        $calls     = 0;
        $snowflake = $this->snowflake(1, static function () use (&$calls) {
            $calls++;

            return getmypid() % 32;
        });
        $parentWorker = $snowflake->getWorkerId();
        $snowflake->id();
        $snowflake->getWorkerId();
        $this->assertSame(1, $calls);

        $file = tempnam(sys_get_temp_dir(), 'sf');
        $pid  = pcntl_fork();
        if ($pid === 0) {
            $parts = $snowflake->parseId($snowflake->id(), true);
            file_put_contents($file, json_encode([$parts['workerid'], $parts['sequence'], getmypid() % 32]));
            posix_kill(getmypid(), SIGKILL);
        }
        pcntl_waitpid($pid, $status);
        [$childWorker, $childSequence, $expected] = json_decode(file_get_contents($file), true);
        unlink($file);

        $this->assertSame($expected, $childWorker);
        $this->assertSame(getmypid() % 32, $parentWorker);
        // Its own counters: the parent's first id does not count.
        $this->assertSame(0, $childSequence);
    }

    public function test_coroutines_never_share_an_id(): void
    {
        $snowflake = new Snowflake(0, 0);
        $ids       = [];

        \Swoole\Coroutine\run(function () use ($snowflake, &$ids) {
            for ($c = 0; $c < 50; $c++) {
                \Swoole\Coroutine::create(function () use ($snowflake, &$ids) {
                    for ($i = 0; $i < 200; $i++) {
                        $ids[] = $snowflake->id();
                        if ($i % 20 === 0) {
                            \Swoole\Coroutine::sleep(0.001);
                        }
                    }
                });
            }
        });

        $this->assertCount(10000, array_unique($ids));
    }

    public function test_a_coroutine_that_finishes_late_does_not_take_the_clock_back(): void
    {
        $clock     = (object) ['now' => self::NOW];
        $snowflake = $this->snowflake(clock: $clock);
        $counters  = new MemorySequenceResolver();
        $snowflake->setSequenceResolver(static function (int $time) use ($counters) {
            // A resolver doing I/O, as Redis does: the first call lets others run.
            if ($time === self::NOW) {
                \Swoole\Coroutine::sleep(0.02);
            }

            return $counters->sequence($time);
        });
        $last = null;

        \Swoole\Coroutine\run(function () use ($snowflake, $clock, &$last) {
            \Swoole\Coroutine::create(fn () => $snowflake->id());
            $clock->now = self::NOW + 10;
            $snowflake->id();
            \Swoole\Coroutine::sleep(0.05);
            // The clock goes back, after the slow coroutine has finished.
            $clock->now = self::NOW + 1;
            $last       = $snowflake->id();
        });

        $this->assertSame(self::NOW + 10 - Snowflake::DEFAULT_START_TIME, $snowflake->parseId($last, true)['timestamp']);
    }

    // ==================== MemorySequenceResolver ====================

    public function test_the_memory_resolver_counts_each_unit(): void
    {
        $resolver = new MemorySequenceResolver();

        $this->assertSame([0, 1, 2], [$resolver->sequence(10), $resolver->sequence(10), $resolver->sequence(10)]);
        $this->assertSame([0, 3, 1], [$resolver->sequence(11), $resolver->sequence(10), $resolver->sequence(11)]);
    }

    public function test_the_memory_resolver_forgets_the_oldest_units(): void
    {
        $resolver = new MemorySequenceResolver();

        $resolver->sequence(0);
        for ($unit = 1; $unit < MemorySequenceResolver::REMEMBERED; $unit++) {
            $resolver->sequence($unit);
        }
        $this->assertSame(1, $resolver->sequence(0));

        $resolver->sequence(MemorySequenceResolver::REMEMBERED);

        $this->assertSame(0, $resolver->sequence(0), 'Unit 0 was the first one kept, so it went first.');
        $this->assertSame(1, $resolver->sequence(MemorySequenceResolver::REMEMBERED));
    }

    // ==================== Sonyflake ====================

    public function test_a_sonyflake_id_holds_10_ms_units_machine_and_sequence(): void
    {
        $sonyflake = $this->sonyflake(4242)->setStartTimeStamp(self::NOW - 12345);

        $id = $sonyflake->id();

        $this->assertSame(['sequence' => 0, 'machineid' => 4242, 'timestamp' => 1234], $sonyflake->parseId($id, true));
        $this->assertSame(['sequence' => '00000000', 'machineid' => '0001000010010010', 'timestamp' => decbin(1234)], $sonyflake->parseId($id));
        $this->assertSame(4242, $sonyflake->getMachineId());
        $this->assertSame((string) (1234 << 24 | 4242 << 8), $id);
    }

    public function test_a_sonyflake_borrows_the_next_unit_when_full_and_survives_the_clock_going_back(): void
    {
        $clock     = (object) ['now' => self::NOW];
        $sonyflake = $this->sonyflake(clock: $clock);

        $ids = [];
        for ($i = 0; $i <= Sonyflake::MAX_SEQUENCE_SIZE + 1; $i++) {
            $ids[] = $sonyflake->id();
        }
        $clock->now -= 1000;
        $ids[] = $sonyflake->id();

        $first = $sonyflake->parseId($ids[0], true)['timestamp'];
        $borrowed = $sonyflake->parseId($ids[256], true);
        $this->assertSame([$first + 1, 0], [$borrowed['timestamp'], $borrowed['sequence']]);
        $this->assertSame($first + 1, $sonyflake->parseId($ids[257], true)['timestamp']);
        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertSame($ids, $this->sorted($ids));
    }

    public function test_sonyflake_id_for_timestamp(): void
    {
        $sonyflake = $this->sonyflake()->setStartTimeStamp(1700000000000);

        $parts = $sonyflake->parseId($sonyflake->idForTimestamp(new \DateTimeImmutable('@1700000001.234')), true);

        $this->assertSame([123, 0, 3], [$parts['timestamp'], $parts['sequence'], $parts['machineid']]);
        $this->assertSame(1, $sonyflake->parseId($sonyflake->idForTimestamp(1700000001239), true)['sequence']);
    }

    public function test_sonyflake_refuses_what_does_not_fit(): void
    {
        $cases = [
            'machine'       => [fn () => new Sonyflake(65536), \InvalidArgumentException::class, 'Invalid machine ID, must be between 0 ~ 65535.'],
            'negative'      => [fn () => new Sonyflake(-1), \InvalidArgumentException::class, 'Invalid machine ID, must be between 0 ~ 65535.'],
            'future start'  => [fn () => $this->sonyflake()->setStartTimeStamp(self::NOW + 1), SnowflakeException::class, 'The start time cannot be greater than the current time'],
            'too old start' => [fn () => $this->sonyflake()->setStartTimeStamp(self::NOW - (1 << 39) * 10), SnowflakeException::class, 'Exceeding the maximum life cycle of the algorithm'],
            'before start'  => [fn () => $this->sonyflake()->idForTimestamp(Snowflake::DEFAULT_START_TIME - 1), SnowflakeException::class, 'The provided timestamp cannot be earlier than the start time'],
        ];

        foreach ($cases as $name => [$call, $class, $message]) {
            try {
                $call();
                $this->fail("$name: expected $class");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($class, $e, $name);
                $this->assertSame($message, $e->getMessage(), $name);
            }
        }

        $this->assertSame(65535, (new Sonyflake(65535))->getMachineId());
        $this->assertSame(self::NOW - ((1 << 39) - 1) * 10, $this->sonyflake()->setStartTimeStamp(self::NOW - ((1 << 39) - 1) * 10)->getStartTimeStamp());
    }

    public function test_sonyflake_ids_past_the_life_of_the_layout_are_refused(): void
    {
        $clock     = (object) ['now' => self::NOW];
        $sonyflake = $this->sonyflake(clock: $clock)->setStartTimeStamp(self::NOW - ((1 << 39) - 1) * 10);
        $this->assertNotEmpty($sonyflake->id());

        $clock->now += 10;

        $this->expectException(SnowflakeException::class);
        $this->expectExceptionMessage('Exceeding the maximum life cycle of the algorithm');

        $sonyflake->id();
    }

    // ==================== Provider and facade ====================

    private function app(array $config, mixed $server = null, mixed $redis = null): App
    {
        $instance          = new \ReflectionProperty(App::class, 'instance');
        $this->previousApp ??= $instance->getValue();
        $instance->setValue(null, null);

        $app        = App::getInstance();
        $repository = new Repository();
        $repository->set('snowflake', $config);
        foreach (['config' => $repository, 'server' => $server, 'redis' => $redis] as $id => $value) {
            if ($value !== null) {
                unset($app[$id]);
                $app->singleton($id, static fn () => $value);
            }
        }
        unset($app['snowflake']);
        (new SnowflakeServiceProvider($app))->register();

        return $app;
    }

    public function test_the_provider_with_defaults(): void
    {
        $app       = $this->app([]);
        $snowflake = $app->get('snowflake');

        $this->assertSame(0, $snowflake->getDatacenterId());
        $this->assertGreaterThanOrEqual(0, $snowflake->getWorkerId());
        $this->assertLessThanOrEqual(31, $snowflake->getWorkerId());
        $this->assertNull($snowflake->getSequenceResolver());
        $this->assertSame(Snowflake::DEFAULT_START_TIME, $snowflake->getStartTimeStamp());
        $this->assertSame($snowflake, $app->get(Snowflake::class));
    }

    public function test_the_provider_takes_the_swoole_worker_id(): void
    {
        $server = new class {
            public int $workerId = 13;

            public function workerId(): int
            {
                return $this->workerId;
            }
        };

        $app = $this->app(['datacenter' => 4, 'start_time_stamp' => 1600000000], $server);

        $this->assertSame([4, 13], [SnowflakeFacade::getDatacenterId(), SnowflakeFacade::getWorkerId()]);
        $this->assertSame(1600000000000, SnowflakeFacade::getStartTimeStamp());
        $this->assertSame(13, $app->get('snowflake')->parseId(SnowflakeFacade::id(), true)['workerid']);
    }

    public function test_the_provider_takes_a_resolver_class(): void
    {
        $snowflake = $this->app(['resolver' => MemorySequenceResolver::class])->get('snowflake');

        $this->assertInstanceOf(MemorySequenceResolver::class, $snowflake->getSequenceResolver());
    }

    public function test_the_provider_builds_the_redis_resolver(): void
    {
        $config = new Repository();
        $redis  = new \Ryra\Core\Redis\RedisManager($config, new \Ryra\Core\Pool\PoolManager());

        $resolver = $this->app(['resolver' => 'redis', 'redis' => ['connection' => 'ids', 'prefix' => 'app:sf:']], redis: $redis)
            ->get('snowflake')->getSequenceResolver();

        $this->assertInstanceOf(RedisSequenceResolver::class, $resolver);
        $this->assertSame(
            [$redis, 'ids', 'app:sf:', 10],
            array_map(static fn (string $p) => (new \ReflectionProperty($resolver, $p))->getValue($resolver), ['redis', 'connection', 'prefix', 'ttl']),
        );
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private function sorted(array $ids): array
    {
        usort($ids, static fn (string $a, string $b) => (int) $a <=> (int) $b);

        return $ids;
    }
}
