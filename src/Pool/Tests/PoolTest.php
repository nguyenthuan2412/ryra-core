<?php

namespace Ryra\Core\Pool\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Contracts\Pool\ConnectionFactory;
use Ryra\Core\Pool\Facade\Pool as PoolFacade;
use Ryra\Core\Pool\Pool;
use Ryra\Core\Pool\PoolManager;
use Ryra\Core\Pool\PoolOption;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\WaitGroup;

/**
 * A pooled resource used to observe identity/closure/destroy behavior.
 */
final class FakeConnection
{
    public function __construct(public readonly int $id)
    {
    }

    public bool $closed = false;

    public function close(): void
    {
        $this->closed = true;
    }
}

/**
 * Deterministic connection factory that records lifecycle calls and can simulate
 * latency and failures. Counts let us assert the pool never leaks or over-creates.
 */
final class FakeFactory implements ConnectionFactory
{
    public int $createCount = 0;
    public int $destroyCount = 0;
    public int $resetCount = 0;
    public int $pingCount = 0;
    public bool $resetThrows = false;
    public bool $pingResult = true;
    public bool $pingThrows = false;
    public int $createDelayMs = 0;
    public ?int $lastQueryTime = null;
    /** @var FakeConnection[] */
    public array $created = [];

    public function create(): object
    {
        if ($this->createDelayMs > 0) {
            Coroutine::sleep($this->createDelayMs / 1000);
        }
        $connection = new FakeConnection(++$this->createCount);
        $this->created[] = $connection;
        return $connection;
    }

    public function destroy(object $client): void
    {
        $this->destroyCount++;
        if ($client instanceof FakeConnection) {
            $client->closed = true;
        }
    }

    public function ping(object $client): bool
    {
        $this->pingCount++;
        if ($this->pingThrows) {
            throw new \RuntimeException('ping failed');
        }
        return $this->pingResult;
    }

    public function reset(object $client): void
    {
        $this->resetCount++;
        if ($this->resetThrows) {
            throw new \RuntimeException('reset failed');
        }
    }

    public function getLastQueryTime(object $client): int
    {
        return $this->lastQueryTime ?? \time();
    }
}

class PoolTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Minimal logging + pool bindings for the facade and failure-path tests.
        $app = App::getInstance();
        $app->singleton('log', function () {
            return new class {
                public function get($name = 'default', $group = 'default')
                {
                    return new class {
                        public function error($message, array $context = []): void {}
                        public function info($message, array $context = []): void {}
                        public function debug($message, array $context = []): void {}
                        public function warning($message, array $context = []): void {}
                        public function critical($message, array $context = []): void {}
                        public function alert($message, array $context = []): void {}
                        public function emergency($message, array $context = []): void {}
                        public function notice($message, array $context = []): void {}
                        public function log($level, $message, array $context = []): void {}
                    };
                }
            };
        });
        $app->singleton('pool', fn () => new PoolManager());
    }

    /**
     * Pool primitives rely on Swoole coroutines/channels, so each scenario runs
     * inside Coroutine\run(). The result/exception is captured and rethrown so
     * PHPUnit assertions can run in the normal (non-coroutine) context.
     */
    private function co(callable $fn): mixed
    {
        $result = null;
        $error = null;
        Coroutine\run(function () use ($fn, &$result, &$error): void {
            try {
                $result = $fn();
            } catch (\Throwable $e) {
                $error = $e;
            }
        });

        if ($error instanceof \Throwable) {
            throw $error;
        }

        return $result;
    }

    /* --------------------------------------------------------------------- */
    /* PoolOption                                                            */
    /* --------------------------------------------------------------------- */

    public function test_pool_option_defaults(): void
    {
        $option = new PoolOption();

        $this->assertSame(1, $option->getMinConnections());
        $this->assertSame(10, $option->getMaxConnections());
        $this->assertSame(3.0, $option->getWaitTimeout());
        $this->assertSame(-1.0, $option->getHeartbeat());
        $this->assertSame(60.0, $option->getMaxIdleTime());
        $this->assertSame([], $option->getEvents());
        $this->assertTrue($option->getValidateOnBorrow());
    }

    public function test_pool_option_from_array_and_setters(): void
    {
        $option = PoolOption::fromArray([
            'min_connections' => 2,
            'max_connections' => 7,
            'wait_timeout'    => 1.5,
            'heartbeat'       => 5.0,
            'max_idle_time'   => 30.0,
            'events'          => ['a', 'b'],
            'validate_on_borrow' => false,
        ]);

        $this->assertSame(2, $option->getMinConnections());
        $this->assertSame(7, $option->getMaxConnections());
        $this->assertSame(1.5, $option->getWaitTimeout());
        $this->assertSame(5.0, $option->getHeartbeat());
        $this->assertSame(30.0, $option->getMaxIdleTime());
        $this->assertSame(['a', 'b'], $option->getEvents());
        $this->assertFalse($option->getValidateOnBorrow());

        $option->setMaxConnections(9)
            ->setMinConnections(3)
            ->setWaitTimeout(2.0)
            ->setHeartbeat(1.0)
            ->setMaxIdleTime(10.0)
            ->setEvents(['x']);

        $this->assertSame(9, $option->getMaxConnections());
        $this->assertSame(3, $option->getMinConnections());
        $this->assertSame(2.0, $option->getWaitTimeout());
        $this->assertSame(1.0, $option->getHeartbeat());
        $this->assertSame(10.0, $option->getMaxIdleTime());
        $this->assertSame(['x'], $option->getEvents());
    }

    /* --------------------------------------------------------------------- */
    /* Basic acquire / reuse                                                 */
    /* --------------------------------------------------------------------- */

    public function test_get_creates_connections_and_release_reuses_them(): void
    {
        $result = $this->co(function (): array {
            $factory = new FakeFactory();
            $pool = new Pool($factory, new PoolOption(minConnections: 0, maxConnections: 3, waitTimeout: 1.0));

            $initialCurrent = $pool->getCurrentConnections();
            $initialLength = $pool->getConnectionsInChannel();

            $c1 = $pool->get();
            $c2 = $pool->get();
            $createdAfterCold = $factory->createCount;
            $currentAfterCold = $pool->getCurrentConnections();

            $pool->release($c1);
            $pool->release($c2);
            $lengthAfterRelease = $pool->getConnectionsInChannel();
            $resetAfterRelease = $factory->resetCount;

            $reused = $pool->get();
            $createdAfterReuse = $factory->createCount;
            $pool->release($reused);

            return [
                'initialCurrent'      => $initialCurrent,
                'initialLength'       => $initialLength,
                'createdAfterCold'    => $createdAfterCold,
                'currentAfterCold'    => $currentAfterCold,
                'lengthAfterRelease'  => $lengthAfterRelease,
                'resetAfterRelease'   => $resetAfterRelease,
                'createdAfterReuse'   => $createdAfterReuse,
                'reusedIsOneOfTheTwo' => $reused === $c1 || $reused === $c2,
                'distinct'            => $c1 !== $c2,
            ];
        });

        $this->assertSame(0, $result['initialCurrent']);
        $this->assertSame(0, $result['initialLength']);
        $this->assertSame(2, $result['createdAfterCold']);
        $this->assertSame(2, $result['currentAfterCold']);
        $this->assertTrue($result['distinct']);
        $this->assertSame(2, $result['lengthAfterRelease']);
        $this->assertSame(2, $result['resetAfterRelease']);
        $this->assertSame(2, $result['createdAfterReuse'], 'reuse must not create a new connection');
        $this->assertTrue($result['reusedIsOneOfTheTwo']);
    }

    /* --------------------------------------------------------------------- */
    /* Max connections / wait timeout                                        */
    /* --------------------------------------------------------------------- */

    public function test_exhausted_pool_times_out_then_recovers_after_release(): void
    {
        $result = $this->co(function (): array {
            $factory = new FakeFactory();
            $pool = new Pool($factory, new PoolOption(minConnections: 0, maxConnections: 1, waitTimeout: 0.05));

            $held = $pool->get();

            $timeoutError = null;
            $done = new Channel(1);
            Coroutine::create(function () use ($pool, &$timeoutError, $done): void {
                try {
                    $pool->get();
                } catch (\Throwable $e) {
                    $timeoutError = $e;
                }
                $done->push(true);
            });
            $done->pop(2.0);

            $pool->release($held);

            $recovered = null;
            $done2 = new Channel(1);
            Coroutine::create(function () use ($pool, &$recovered, $done2): void {
                try {
                    $recovered = $pool->get();
                } catch (\Throwable $e) {
                    $recovered = $e;
                }
                $done2->push(true);
            });
            $done2->pop(2.0);

            return [
                'timeoutError' => $timeoutError,
                'recovered'    => $recovered,
                'held'         => $held,
                'createCount'  => $factory->createCount,
            ];
        });

        $this->assertInstanceOf(\RuntimeException::class, $result['timeoutError']);
        $this->assertSame($result['held'], $result['recovered'], 'the released connection must be reused');
        $this->assertSame(1, $result['createCount'], 'max_connections must never be exceeded');
    }

    /* --------------------------------------------------------------------- */
    /* Concurrency                                                           */
    /* --------------------------------------------------------------------- */

    public function test_concurrent_access_is_bounded_and_does_not_leak(): void
    {
        $result = $this->co(function (): array {
            $factory = new FakeFactory();
            $factory->createDelayMs = 1; // force interleaving inside create()
            $pool = new Pool($factory, new PoolOption(minConnections: 0, maxConnections: 5, waitTimeout: 3.0));

            $workers = 30;
            $success = 0;
            $errors = 0;

            $wg = new WaitGroup();
            for ($i = 0; $i < $workers; $i++) {
                $wg->add();
            }
            for ($i = 0; $i < $workers; $i++) {
                Coroutine::create(function () use ($pool, &$success, &$errors, $wg): void {
                    try {
                        $connection = $pool->get();
                        Coroutine::sleep(0.001);
                        $pool->release($connection);
                        $success++;
                    } catch (\Throwable $e) {
                        $errors++;
                    } finally {
                        $wg->done();
                    }
                });
            }
            $wg->wait();

            return [
                'success'      => $success,
                'errors'       => $errors,
                'createCount'  => $factory->createCount,
                'destroyCount' => $factory->destroyCount,
                'current'      => $pool->getCurrentConnections(),
                'length'       => $pool->getConnectionsInChannel(),
            ];
        });

        $this->assertSame(30, $result['success']);
        $this->assertSame(0, $result['errors']);
        $this->assertLessThanOrEqual(5, $result['createCount'], 'created connections must be bounded by max');
        $this->assertLessThanOrEqual(5, $result['current']);
        $this->assertSame(
            $result['current'],
            $result['length'],
            'every live connection must be in the channel after all releases'
        );
        $this->assertSame(
            $result['current'],
            $result['createCount'] - $result['destroyCount'],
            'no connection should be lost'
        );
    }

    /* --------------------------------------------------------------------- */
    /* Discard on reset failure                                              */
    /* --------------------------------------------------------------------- */

    public function test_reset_failure_discards_connection_and_frees_slot(): void
    {
        $result = $this->co(function (): array {
            $factory = new FakeFactory();
            $pool = new Pool($factory, new PoolOption(minConnections: 0, maxConnections: 1, waitTimeout: 0.2));

            $connection = $pool->get();
            $factory->resetThrows = true;
            $pool->release($connection);

            return [
                'destroyCount' => $factory->destroyCount,
                'current'      => $pool->getCurrentConnections(),
                'length'       => $pool->getConnectionsInChannel(),
            ];
        });

        $this->assertSame(1, $result['destroyCount']);
        $this->assertSame(0, $result['current']);
        $this->assertSame(0, $result['length']);
    }

    /* --------------------------------------------------------------------- */
    /* flush()                                                               */
    /* --------------------------------------------------------------------- */

    public function test_flush_closes_connections_down_to_min(): void
    {
        $result = $this->co(function (): array {
            $factory = new FakeFactory();
            $pool = new Pool($factory, new PoolOption(minConnections: 1, maxConnections: 5, waitTimeout: 0.2));

            $connections = [];
            for ($i = 0; $i < 4; $i++) {
                $connections[] = $pool->get();
            }
            foreach ($connections as $connection) {
                $pool->release($connection);
            }

            $before = [
                'current' => $pool->getCurrentConnections(),
                'length'  => $pool->getConnectionsInChannel(),
            ];

            $pool->flush();

            $closed = 0;
            foreach ($connections as $connection) {
                if ($connection->closed) {
                    $closed++;
                }
            }

            return [
                'before'  => $before,
                'current' => $pool->getCurrentConnections(),
                'length'  => $pool->getConnectionsInChannel(),
                'closed'  => $closed,
            ];
        });

        $this->assertSame(4, $result['before']['current']);
        $this->assertSame(4, $result['before']['length']);
        $this->assertSame(1, $result['current'], 'flush must stop at min_connections');
        $this->assertSame(1, $result['length']);
        $this->assertSame(3, $result['closed']);
    }

    /* --------------------------------------------------------------------- */
    /* Heartbeat                                                             */
    /* --------------------------------------------------------------------- */

    public function test_heartbeat_recycles_stale_connections_and_keeps_min(): void
    {
        $result = $this->co(function (): array {
            $factory = new FakeFactory();
            $factory->lastQueryTime = \time() - 1000; // everything looks stale
            $pool = new Pool($factory, new PoolOption(
                minConnections: 1,
                maxConnections: 2,
                waitTimeout: 0.5,
                heartbeat: 0.02,
                maxIdleTime: 0.0,
            ));

            Coroutine::sleep(0.09);
            $created = $factory->createCount;
            $destroyed = $factory->destroyCount;

            // Make connections look fresh again; the heartbeat should stop recycling.
            $factory->lastQueryTime = \time();
            Coroutine::sleep(0.05);

            $connection = $pool->get();
            $isConnection = $connection instanceof FakeConnection;
            $pool->release($connection);

            \Swoole\Timer::clearAll();
            Coroutine::sleep(0.02);

            return [
                'created'       => $created,
                'destroyed'     => $destroyed,
                'getWorks'      => $isConnection,
                'finalCurrent'  => $pool->getCurrentConnections(),
            ];
        });

        $this->assertGreaterThanOrEqual(1, $result['created'], 'heartbeat must ensure min_connections');
        $this->assertGreaterThanOrEqual(1, $result['destroyed'], 'stale connections must be recycled');
        $this->assertTrue($result['getWorks']);
        $this->assertGreaterThanOrEqual(1, $result['finalCurrent']);
    }

    /* --------------------------------------------------------------------- */
    /* PoolManager + Facade                                                  */
    /* --------------------------------------------------------------------- */

    public function test_pool_manager_and_facade(): void
    {
        $result = $this->co(function (): array {
            $manager = new PoolManager();
            $manager->register('m1', new FakeFactory(), ['min_connections' => 0, 'max_connections' => 2]);
            $managerHas = $manager->has('m1');
            $managerPool = $manager->get('m1');
            $managerUnknown = $manager->get('nope');

            $connection = $managerPool->get();
            $manager->release('m1', $connection);
            $managerLength = $managerPool->getConnectionsInChannel();

            PoolFacade::register('fc', new FakeFactory(), ['min_connections' => 0, 'max_connections' => 1]);
            $facadeHas = PoolFacade::has('fc');
            $facadePool = PoolFacade::get('fc');
            $facadeConnection = $facadePool->get();
            PoolFacade::release('fc', $facadeConnection);
            $facadeLength = $facadePool->getConnectionsInChannel();

            return [
                'managerHas'      => $managerHas,
                'managerIsPool'   => $managerPool instanceof Pool,
                'managerUnknown'  => $managerUnknown,
                'managerLength'   => $managerLength,
                'facadeHas'       => $facadeHas,
                'facadeIsPool'    => $facadePool instanceof Pool,
                'facadeLength'    => $facadeLength,
            ];
        });

        $this->assertTrue($result['managerHas']);
        $this->assertTrue($result['managerIsPool']);
        $this->assertNull($result['managerUnknown']);
        $this->assertSame(1, $result['managerLength']);
        $this->assertTrue($result['facadeHas']);
        $this->assertTrue($result['facadeIsPool']);
        $this->assertSame(1, $result['facadeLength']);
    }

    /* --------------------------------------------------------------------- */
    /* Improvements: min warm-up, close(), stale borrow, manager guard       */
    /* --------------------------------------------------------------------- */

    public function test_min_connections_are_pre_warmed(): void
    {
        $result = $this->co(function (): array {
            $factory = new FakeFactory();
            $pool = new Pool($factory, new PoolOption(minConnections: 2, maxConnections: 5, waitTimeout: 1.0));

            return [
                'current' => $pool->getCurrentConnections(),
                'length'  => $pool->getConnectionsInChannel(),
                'created' => $factory->createCount,
            ];
        });

        $this->assertSame(2, $result['current']);
        $this->assertSame(2, $result['length']);
        $this->assertGreaterThanOrEqual(2, $result['created']);
    }

    public function test_close_destroys_pooled_connections_and_rejects_get(): void
    {
        $result = $this->co(function (): array {
            $factory = new FakeFactory();
            $pool = new Pool($factory, new PoolOption(minConnections: 1, maxConnections: 2, waitTimeout: 0.2));

            $pool->close();

            $error = null;
            try {
                $pool->get();
            } catch (\Throwable $e) {
                $error = $e;
            }

            return [
                'destroyed' => $factory->destroyCount,
                'current'   => $pool->getCurrentConnections(),
                'error'     => $error,
            ];
        });

        $this->assertSame(1, $result['destroyed']);
        $this->assertSame(0, $result['current']);
        $this->assertInstanceOf(\RuntimeException::class, $result['error']);
    }

    public function test_stale_connection_is_replaced_on_borrow(): void
    {
        $result = $this->co(function (): array {
            $factory = new FakeFactory();
            $pool = new Pool($factory, new PoolOption(minConnections: 0, maxConnections: 2, waitTimeout: 0.2, maxIdleTime: 60.0));

            $first = $pool->get();
            $pool->release($first);

            // The pooled connection now looks idle-expired and ping fails.
            $factory->lastQueryTime = \time() - 1000;
            $factory->pingResult = false;

            $second = $pool->get();
            $result = [
                'firstId'   => $first->id,
                'secondId'  => $second->id,
                'created'   => $factory->createCount,
                'destroyed' => $factory->destroyCount,
            ];
            $pool->release($second);

            return $result;
        });

        $this->assertNotSame($result['firstId'], $result['secondId']);
        $this->assertSame(2, $result['created']);
        $this->assertSame(1, $result['destroyed']);
    }

    public function test_manager_release_unknown_pool_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new PoolManager())->release('missing', new FakeConnection(1));
    }

    /* --------------------------------------------------------------------- */
    /* Performance (informational + loose sanity bounds)                     */
    /* --------------------------------------------------------------------- */

    public function test_performance_get_release_overhead_is_reasonable(): void
    {
        $result = $this->co(function (): array {
            $iterations = 200000;

            // Baseline: raw Swoole channel pop + push.
            $channel = new Channel(8);
            $object = new \stdClass();
            $channel->push($object);
            $start = \hrtime(true);
            for ($i = 0; $i < $iterations; $i++) {
                $value = $channel->pop(1.0);
                $channel->push($value, 1.0);
            }
            $rawSeconds = (\hrtime(true) - $start) / 1e9;

            // Pool get + release with a warm, reused connection.
            $factory = new FakeFactory();
            $pool = new Pool($factory, new PoolOption(minConnections: 0, maxConnections: 1, waitTimeout: 1.0));
            $warm = $pool->get();
            $pool->release($warm);
            $start = \hrtime(true);
            for ($i = 0; $i < $iterations; $i++) {
                $value = $pool->get();
                $pool->release($value);
            }
            $poolSeconds = (\hrtime(true) - $start) / 1e9;

            return [
                'iterations' => $iterations,
                'rawSeconds' => $rawSeconds,
                'poolSeconds' => $poolSeconds,
            ];
        });

        $rawOps = $result['iterations'] / $result['rawSeconds'];
        $poolOps = $result['iterations'] / $result['poolSeconds'];
        $overheadMicros = ($result['poolSeconds'] - $result['rawSeconds']) / $result['iterations'] * 1e6;

        \fwrite(STDERR, \sprintf(
            "\n[Pool perf] get+release: %.0f ops/s (%.3f us/op), raw channel: %.0f ops/s, added overhead: %.3f us/op\n",
            $poolOps,
            $result['poolSeconds'] / $result['iterations'] * 1e6,
            $rawOps,
            $overheadMicros
        ));

        // Loose sanity bound (not a strict benchmark): must not be pathologically slow.
        $this->assertGreaterThan(10000, $poolOps, 'pool get/release throughput is unexpectedly low');
    }

    public function test_performance_concurrent_throughput_is_bounded_correctly(): void
    {
        $result = $this->co(function (): array {
            $coroutines = 100;
            $perCoroutine = 200;
            $max = 10;

            $factory = new FakeFactory();
            $pool = new Pool($factory, new PoolOption(minConnections: 0, maxConnections: $max, waitTimeout: 5.0));

            $wg = new WaitGroup();
            for ($i = 0; $i < $coroutines; $i++) {
                $wg->add();
            }

            $start = \hrtime(true);
            for ($i = 0; $i < $coroutines; $i++) {
                Coroutine::create(function () use ($pool, $perCoroutine, $wg): void {
                    for ($j = 0; $j < $perCoroutine; $j++) {
                        $connection = $pool->get();
                        $pool->release($connection);
                    }
                    $wg->done();
                });
            }
            $wg->wait();
            $seconds = (\hrtime(true) - $start) / 1e9;

            return [
                'ops'          => $coroutines * $perCoroutine,
                'seconds'      => $seconds,
                'createCount'  => $factory->createCount,
                'current'      => $pool->getCurrentConnections(),
                'length'       => $pool->getConnectionsInChannel(),
            ];
        });

        $opsPerSecond = $result['ops'] / $result['seconds'];
        \fwrite(STDERR, \sprintf(
            "\n[Pool perf] concurrent get+release: %.0f ops/s (%d ops, max=10)\n",
            $opsPerSecond,
            $result['ops']
        ));

        $this->assertLessThanOrEqual(10, $result['createCount'], 'creation must be bounded by max_connections');
        $this->assertSame($result['current'], $result['length'], 'no leak after concurrent load');
        $this->assertGreaterThan(10000, $opsPerSecond, 'concurrent throughput is unexpectedly low');
    }
}
