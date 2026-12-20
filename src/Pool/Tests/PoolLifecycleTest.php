<?php

namespace Ryra\Core\Pool\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Ryra\Core\App;
use Ryra\Core\Contracts\Pool\ConnectionFactory;
use Ryra\Core\Contracts\Pool\PoolManager as PoolManagerContract;
use Ryra\Core\Pool\Pool;
use Ryra\Core\Pool\PoolManager;
use Ryra\Core\Pool\PoolOption;
use Ryra\Core\Pool\PoolServiceProvider;
use stdClass;
use Swoole\Coroutine;
use Swoole\Timer;
use Throwable;

/** Its connections have no close() method: only the factory can destroy them. */
final class StubFactory implements ConnectionFactory
{
    public int $created = 0;
    /** @var object[] */
    public array $destroyed = [];
    public int $pings = 0;
    public int $resets = 0;
    public int $idleSeconds = 0;
    public bool $alive = true;
    public float $createDelay = 0;
    public float $pingDelay = 0;
    public float $destroyDelay = 0;
    /** @var array<string, bool> Methods that throw */
    public array $fails = [];

    public function create(): object
    {
        if ($this->createDelay > 0) {
            Coroutine::sleep($this->createDelay);
        }
        $this->failIfAsked('create');
        $connection = new stdClass();
        $connection->id = ++$this->created;

        return $connection;
    }

    public function destroy(object $client): void
    {
        $this->destroyed[] = $client;
        if ($this->destroyDelay > 0) {
            Coroutine::sleep($this->destroyDelay);
        }
        $this->failIfAsked('destroy');
    }

    public function ping(object $client): bool
    {
        ++$this->pings;
        if ($this->pingDelay > 0) {
            Coroutine::sleep($this->pingDelay);
        }
        $this->failIfAsked('ping');

        return $this->alive;
    }

    public function reset(object $client): void
    {
        ++$this->resets;
        $this->failIfAsked('reset');
    }

    public function getLastQueryTime(object $client): int
    {
        return time() - $this->idleSeconds;
    }

    private function failIfAsked(string $method): void
    {
        if ($this->fails[$method] ?? false) {
            throw new RuntimeException("$method failed");
        }
    }
}

final class PoolLogSpy
{
    /** @var string[] */
    public array $errors = [];
    public bool $broken = false;

    public function get(): static
    {
        return $this;
    }

    public function error(string $message): void
    {
        if ($this->broken) {
            throw new RuntimeException('disk full');
        }
        $this->errors[] = $message;
    }
}

class PoolLifecycleTest extends TestCase
{
    private StubFactory $factory;

    private PoolLogSpy $log;

    private ?App $previousApp;

    protected function setUp(): void
    {
        $instance = new ReflectionProperty(App::class, 'instance');
        $this->previousApp = $instance->getValue();
        $instance->setValue(null, null);
        $this->factory = new StubFactory();
        $this->log = new PoolLogSpy();
        App::getInstance()->singleton('log', fn () => $this->log);
    }

    protected function tearDown(): void
    {
        Timer::clearAll();
        new ReflectionProperty(App::class, 'instance')->setValue(null, $this->previousApp);
    }

    private function co(callable $test): void
    {
        $error = null;
        Coroutine\run(function () use ($test, &$error): void {
            try {
                $test();
            } catch (Throwable $error) {
            } finally {
                Timer::clearAll();
            }
        });

        if ($error !== null) {
            throw $error;
        }
    }

    private function pool(mixed ...$options): Pool
    {
        return new Pool($this->factory, new PoolOption(...$options + ['minConnections' => 0, 'waitTimeout' => 0.2]));
    }

    /** @return array{int, int} [idle, existing] */
    private function counts(Pool $pool): array
    {
        return [$pool->getConnectionsInChannel(), $pool->getCurrentConnections()];
    }

    private function assertGetFails(string $message, Pool $pool): void
    {
        try {
            $pool->get();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            return;
        }
        $this->fail('get() must throw');
    }

    /* release ------------------------------------------------------------- */

    public function test_a_connection_released_twice_is_given_to_one_coroutine_only(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 2);
            $connection = $pool->get();
            $pool->release($connection);
            $pool->release($connection);

            $this->assertSame([1, 1], $this->counts($pool));
            $this->assertSame(1, $this->factory->resets);
            $this->assertNotSame($pool->get(), $pool->get());

            // It can be borrowed and released again.
            $pool->release($connection);
            $this->assertSame([1, 2], $this->counts($pool));
        });
    }

    public function test_a_connection_of_another_pool_is_destroyed_and_not_counted(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 1);
            $mine = $pool->get();
            $foreign = new stdClass();
            $pool->release($foreign);

            $this->assertSame([$foreign], $this->factory->destroyed);
            $this->assertSame([0, 1], $this->counts($pool));
            $pool->release($mine);
            $this->assertSame([1, 1], $this->counts($pool));
        });
    }

    public function test_a_failing_reset_is_logged_and_the_waiting_coroutine_gets_a_new_connection(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 1, waitTimeout: 1.0);
            $broken = $pool->get();
            $received = null;
            Coroutine::create(function () use ($pool, &$received): void {
                $received = $pool->get();
            });

            $this->factory->fails = ['reset' => true, 'destroy' => true];
            $pool->release($broken);
            Coroutine::sleep(0.01);

            $this->assertSame(2, $received?->id, 'it must not wait until the timeout');
            $this->assertSame([0, 1], $this->counts($pool));
            $this->assertSame([$broken], $this->factory->destroyed);
            $this->assertCount(2, $this->log->errors);
            $this->assertStringContainsString('destroy failed', $this->log->errors[0]);
            $this->assertStringContainsString('reset failed', $this->log->errors[1]);
        });
    }

    public function test_a_broken_log_does_not_hide_the_release(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pool');
        $previous = ini_set('error_log', $file);
        $this->log->broken = true;
        $this->factory->fails = ['reset' => true];

        try {
            $this->co(function (): void {
                $pool = $this->pool();
                $pool->release($pool->get());
                $this->assertSame([0, 0], $this->counts($pool));
            });
            $this->assertStringContainsString('reset failed', file_get_contents($file));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($file);
        }
    }

    public function test_outside_a_coroutine_released_connections_are_destroyed(): void
    {
        $pool = $this->pool(minConnections: 1);
        $this->assertSame([0, 0], $this->counts($pool), 'nothing is created in advance');

        $connection = $pool->get();
        $pool->release($connection);

        $this->assertSame([$connection], $this->factory->destroyed);
        $this->assertSame([0, 0], $this->counts($pool));
    }

    /* get ------------------------------------------------------------------ */

    public function test_a_failing_create_frees_the_slot(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 1);
            $this->factory->fails = ['create' => true];
            $this->assertGetFails('create failed', $pool);
            $this->assertGetFails('create failed', $pool);
            $this->assertSame([0, 0], $this->counts($pool));

            $this->factory->fails = [];
            $this->assertSame(1, $pool->get()->id);
        });
    }

    public function test_waiting_time_is_limited_and_zero_waits_for_ever(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 1, waitTimeout: 0.1);
            $pool->get();
            $start = microtime(true);
            $this->assertGetFails('Connection pool exhausted', $pool);
            $this->assertEqualsWithDelta(0.1, microtime(true) - $start, 0.05);

            $pool = $this->pool(maxConnections: 1, waitTimeout: 0.0);
            $connection = $pool->get();
            Coroutine::create(function () use ($pool, $connection): void {
                Coroutine::sleep(0.1);
                $pool->release($connection);
            });
            $this->assertSame($connection, $pool->get());
        });
    }

    public function test_a_coroutine_that_loses_the_free_slot_waits_for_the_rest_of_its_time_only(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 1, waitTimeout: 0.2);
            $connection = $pool->get();
            $this->factory->idleSeconds = 100;
            $this->factory->alive = false;
            $this->factory->createDelay = 0.15;
            Coroutine::create(function () use ($pool, $connection): void {
                Coroutine::sleep(0.1);
                $pool->release($connection);
            });
            $message = $waited = null;
            Coroutine::create(function () use ($pool, &$message, &$waited): void {
                $start = microtime(true);
                try {
                    $pool->get();
                } catch (RuntimeException $e) {
                    [$message, $waited] = [$e->getMessage(), microtime(true) - $start];
                }
            });

            // The first coroutine receives the dead connection, this one takes its slot.
            $this->assertSame(2, $pool->get()->id);
            Coroutine::sleep(0.1);
            $this->assertStringContainsString('Connection pool exhausted', (string) $message);
            $this->assertEqualsWithDelta(0.2, $waited, 0.06);
        });
    }

    public function test_an_idle_connection_is_pinged_only_after_the_idle_time(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 2, maxIdleTime: 60.0);
            $connection = $pool->get();
            $pool->release($connection);

            $this->factory->idleSeconds = 10;
            $pool->release($pool->get());
            $this->assertSame(0, $this->factory->pings);

            $this->factory->idleSeconds = 100;
            $this->assertSame($connection, $pool->get());
            $this->assertSame(1, $this->factory->pings);
            $pool->release($connection);

            $this->factory->fails = ['ping' => true];
            $this->assertSame(2, $pool->get()->id);
            $this->assertSame([$connection], $this->factory->destroyed);
            $this->assertStringContainsString('ping failed', $this->log->errors[0]);
        });
    }

    public function test_the_ping_can_be_switched_off(): void
    {
        $this->co(function (): void {
            $pool = new Pool($this->factory, PoolOption::fromArray([])->setMinConnections(0)->setValidateOnBorrow(false));
            $connection = $pool->get();
            $pool->release($connection);
            $this->factory->idleSeconds = 1000;
            $this->factory->alive = false;

            $this->assertSame($connection, $pool->get());
            $this->assertSame(0, $this->factory->pings);
        });
    }

    /* minimum -------------------------------------------------------------- */

    public function test_creating_the_minimum_does_not_block_and_never_exceeds_the_maximum(): void
    {
        $this->co(function (): void {
            $this->factory->createDelay = 0.02;
            $start = microtime(true);
            $pool = $this->pool(minConnections: 5, maxConnections: 2);
            $this->assertLessThan(0.01, microtime(true) - $start);

            Coroutine::sleep(0.1);
            $this->assertSame([2, 2], $this->counts($pool));
            $pool->flush();
            $this->assertSame([2, 2], $this->counts($pool));
        });
    }

    public function test_the_first_coroutine_takes_the_connection_that_is_being_created(): void
    {
        $this->co(function (): void {
            $this->factory->createDelay = 0.03;
            $pool = $this->pool(minConnections: 1, maxConnections: 3);
            $second = null;
            Coroutine::create(function () use ($pool, &$second): void {
                Coroutine::sleep(0.01);
                $second = $pool->get();
            });

            $this->assertSame(1, $pool->get()->id);
            $this->assertSame(2, $pool->getCurrentConnections(), 'only the second coroutine needs a new one');
            Coroutine::sleep(0.03);
            $this->assertSame(2, $second?->id);
        });
    }

    public function test_a_coroutine_does_not_fail_because_the_first_connection_is_slow_or_impossible(): void
    {
        $this->co(function (): void {
            $this->factory->createDelay = 0.05;
            $pool = $this->pool(minConnections: 1, maxConnections: 2, waitTimeout: 0.01);
            $this->assertSame(2, $pool->get()->id);

            $this->factory->fails = ['create' => true];
            $pool = $this->pool(minConnections: 1, maxConnections: 1, waitTimeout: 5.0);
            $start = microtime(true);
            $this->assertGetFails('create failed', $pool);
            $this->assertLessThan(1, microtime(true) - $start, 'it must try itself instead of waiting');
            $this->assertSame([0, 0], $this->counts($pool));
        });
    }

    public function test_a_server_that_is_down_at_the_start_is_logged_only(): void
    {
        $this->co(function (): void {
            $this->factory->fails = ['create' => true];
            $pool = $this->pool(minConnections: 2);
            $this->assertCount(1, $this->log->errors);
            $this->assertSame([0, 0], $this->counts($pool));

            $this->factory->fails = [];
            $this->assertSame(1, $pool->get()->id);
        });
    }

    /* flush and close ------------------------------------------------------ */

    public function test_flush_destroys_through_the_factory_and_leaves_borrowed_connections(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 3);
            [$a, $b, $borrowed] = [$pool->get(), $pool->get(), $pool->get()];
            $pool->release($a);
            $pool->release($b);
            $pool->flush();

            $this->assertSame([$a, $b], $this->factory->destroyed);
            $this->assertSame([0, 1], $this->counts($pool));
            $pool->release($borrowed);
            $this->assertSame([1, 1], $this->counts($pool));
        });
    }

    public function test_a_connection_borrowed_during_a_flush_is_not_destroyed(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 2);
            [$a, $b] = [$pool->get(), $pool->get()];
            $pool->release($a);
            $pool->release($b);
            $this->factory->destroyDelay = 0.02;
            $borrowed = null;
            Coroutine::create(function () use ($pool, &$borrowed): void {
                Coroutine::sleep(0.005);
                $borrowed = $pool->get();
            });
            $pool->flush();

            $this->assertSame($b, $borrowed);
            $this->assertSame([$a], $this->factory->destroyed);
            $this->assertSame([0, 1], $this->counts($pool));
        });
    }

    public function test_close_destroys_idle_connections_now_and_borrowed_ones_on_release(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 3, heartbeat: 10.0);
            [$a, $b, $borrowed] = [$pool->get(), $pool->get(), $pool->get()];
            $pool->release($a);
            $pool->release($b);
            $this->assertSame(1, Timer::stats()['num']);

            $pool->close();
            $this->assertSame(0, Timer::stats()['num']);
            $this->assertSame([$a, $b], $this->factory->destroyed);
            $this->assertSame(1, $pool->getCurrentConnections());

            $pool->release($borrowed);
            $pool->close();
            $this->assertSame([$a, $b, $borrowed], $this->factory->destroyed);
            $this->assertSame(0, $pool->getCurrentConnections());
            $this->assertGetFails('Connection pool is closed', $pool);
        });
    }

    public function test_close_wakes_the_waiting_coroutines(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 1, waitTimeout: 5.0);
            $pool->get();
            Coroutine::create(function () use ($pool): void {
                Coroutine::sleep(0.01);
                $pool->close();
            });
            $start = microtime(true);
            $this->assertGetFails('Connection pool is closed', $pool);
            $this->assertLessThan(1, microtime(true) - $start);
        });
    }

    public function test_a_connection_created_while_the_pool_closes_is_destroyed(): void
    {
        $this->co(function (): void {
            $this->factory->createDelay = 0.02;
            $pool = $this->pool(minConnections: 2);
            $pool->close();
            Coroutine::sleep(0.08);

            $this->assertSame(1, $this->factory->created);
            $this->assertCount(1, $this->factory->destroyed);
            $this->assertSame(0, $pool->getCurrentConnections());
        });
    }

    public function test_close_works_outside_a_coroutine(): void
    {
        $pool = null;
        $this->co(function () use (&$pool): void {
            $pool = $this->pool();
            $pool->release($pool->get());
        });
        $pool->close();

        $this->assertGetFails('Connection pool is closed', $pool);
    }

    /* heartbeat ------------------------------------------------------------ */

    public function test_heartbeat_keeps_living_connections_and_replaces_dead_ones(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(minConnections: 2, maxConnections: 3, heartbeat: 0.02);
            Coroutine::sleep(0.05);
            $this->assertSame([2, 2], $this->counts($pool));
            $this->assertSame(2, $this->factory->created);
            $this->assertGreaterThanOrEqual(2, $this->factory->pings);

            $this->factory->alive = false;
            Coroutine::sleep(0.03);
            $this->factory->alive = true;
            $this->assertSame([2, 2], $this->counts($pool));
            $this->assertGreaterThanOrEqual(4, $this->factory->created);
        });
    }

    public function test_heartbeats_do_not_overlap_and_stop_when_the_channel_is_emptied(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 2, heartbeat: 0.01);
            [$a, $b] = [$pool->get(), $pool->get()];
            $this->factory->pingDelay = 0.06;
            $pool->release($a);
            $pool->release($b);
            Coroutine::sleep(0.04);
            $this->assertSame(1, $this->factory->pings, 'a slow ping must not start more of them');

            $this->assertSame($b, $pool->get());
            Coroutine::sleep(0.04);
            $this->assertSame([], $this->factory->destroyed);
            $this->assertSame(2, $pool->getCurrentConnections());
        });
    }

    public function test_a_connection_borrowed_during_a_heartbeat_stays_open(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(maxConnections: 2, heartbeat: 0.02);
            [$a, $b] = [$pool->get(), $pool->get()];
            $pool->release($a);
            $pool->release($b);
            $this->factory->alive = false;
            $this->factory->pingDelay = 0.03;
            Coroutine::sleep(0.03);

            $this->assertSame($b, $pool->get());
            Coroutine::sleep(0.05);
            $this->assertSame([$a], $this->factory->destroyed);
            $this->assertSame([0, 1], $this->counts($pool));
        });
    }

    public function test_a_forgotten_pool_stops_its_timer(): void
    {
        $this->co(function (): void {
            $pool = $this->pool(heartbeat: 0.0001);
            $this->assertSame(1, Timer::stats()['num']);
            unset($pool);
            $this->assertSame(0, Timer::stats()['num']);
        });
    }

    /* options and manager --------------------------------------------------- */

    public function test_without_a_heartbeat_there_is_no_timer(): void
    {
        $this->co(function (): void {
            $pools = [$this->pool(heartbeat: 0.0), $this->pool()];
            $this->assertSame(0, Timer::stats()['num']);
        });
    }

    public function test_an_empty_array_gives_the_default_options(): void
    {
        $this->assertEquals(new PoolOption(), PoolOption::fromArray([]));
    }

    public function test_a_pool_needs_at_least_one_connection(): void
    {
        $this->assertSame(1, new PoolOption(maxConnections: 1)->getMaxConnections());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_connections is 0');
        PoolOption::fromArray(['max_connections' => 0]);
    }

    public function test_removing_or_replacing_a_pool_closes_it(): void
    {
        $this->co(function (): void {
            $manager = new PoolManager();
            $manager->register('a', $this->factory, ['min_connections' => 1, 'heartbeat' => 10]);
            $first = $manager->get('a');
            $manager->register('a', $this->factory, new PoolOption(minConnections: 1, heartbeat: 10));

            $this->assertNotSame($first, $manager->get('a'));
            $this->assertCount(1, $this->factory->destroyed);
            $this->assertSame(1, Timer::stats()['num']);

            $borrowed = $manager->get('a')->get();
            $second = $manager->get('a');
            $manager->remove('a');
            $manager->remove('a');
            $this->assertFalse($manager->has('a'));
            $this->assertSame(0, Timer::stats()['num']);
            $second->release($borrowed);
            $this->assertCount(2, $this->factory->destroyed);

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Connection pool [a] is not registered.');
            $manager->release('a', $borrowed);
        });
    }

    public function test_the_provider_registers_one_manager(): void
    {
        $app = App::getInstance();
        new PoolServiceProvider($app)->register();

        $this->assertInstanceOf(PoolManager::class, $app->get('pool'));
        $this->assertSame($app->get('pool'), $app->get(PoolManagerContract::class));
    }
}
