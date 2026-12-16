<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use ReflectionClass;
use Ryra\Core\App;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DB;
use Ryra\Core\Pool\Pool as RealPool;
use Ryra\Core\Pool\PoolManager;
use Swoole\Coroutine;

/**
 * Integration tests for the database connection pool using the real
 * PoolManager/Pool implementation and a SQLite in-memory connection.
 */
class ConnectionPoolTest extends DatabaseTestCase
{
    private PoolManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = new PoolManager();
        $app = App::getInstance();
        $this->clearAppService($app, 'pool');
        $app->singleton('pool', fn () => $this->manager);
    }

    protected function tearDown(): void
    {
        DB::purge('pooled');

        $this->clearAppService(App::getInstance(), 'pool');

        parent::tearDown();
    }

    public function test_connection_is_acquired_from_real_pool_and_reused_across_coroutines(): void
    {
        $this->requireSwoole();
        $this->configurePool();
        $this->createPoolSchema();

        $first = null;
        $firstId = null;

        $this->co(function () use (&$first, &$firstId): void {
            $connection = DB::connection('pooled');

            $this->assertInstanceOf(Connection::class, $connection);
            $this->assertSame($connection, DB::connection('pooled'));

            $pool = $this->pool();
            $this->assertSame(1, $pool->getCurrentConnections());
            $this->assertSame(0, $pool->getConnectionsInChannel());

            DB::table('pool_items')->insert(['name' => 'first']);

            $first = $connection;
            $firstId = \spl_object_id($connection);
        });

        $pool = $this->pool();

        // The coroutine defer returned the connection to the pool.
        $this->assertSame(1, $pool->getCurrentConnections());
        $this->assertSame(1, $pool->getConnectionsInChannel());

        $reused = null;

        $this->co(function () use (&$reused, $firstId): void {
            $connection = DB::connection('pooled');

            // The pooled connection is the exact same instance, not a new one.
            $this->assertSame($firstId, \spl_object_id($connection));

            $pool = $this->pool();
            $this->assertSame(1, $pool->getCurrentConnections());
            $this->assertSame(0, $pool->getConnectionsInChannel());

            // SQLite :memory: data only survives if the PDO handle was reused.
            $this->assertSame(1, DB::table('pool_items')->count());

            $reused = $connection;
        });

        $this->assertSame($first, $reused);
        $this->assertSame(1, $this->pool()->getConnectionsInChannel());
    }

    public function test_pool_creates_separate_connections_for_concurrent_coroutines(): void
    {
        $this->requireSwoole();
        $this->configurePool([
            'max_connections' => 2,
            'wait_timeout' => 2.0,
        ]);
        $this->createPoolSchema();

        $ids = [];
        $currents = [];
        $errors = [];

        $this->co(function () use (&$ids, &$currents, &$errors): void {
            $wg = new \Swoole\Coroutine\WaitGroup();
            $wg->add(2);

            for ($i = 0; $i < 2; $i++) {
                Coroutine::create(function () use (&$ids, &$currents, &$errors, $wg, $i): void {
                    try {
                        $connection = DB::connection('pooled');
                        $ids[$i] = \spl_object_id($connection);

                        // Hold the connection while the other coroutine acquires one.
                        Coroutine::sleep(0.05);

                        $currents[$i] = $this->manager->get('_db:pooled')?->getCurrentConnections();
                    } catch (\Throwable $exception) {
                        $errors[$i] = $exception;
                    } finally {
                        $wg->done();
                    }
                });
            }

            $wg->wait();
            // Let coroutine defers return connections to the pool.
            Coroutine::sleep(0.01);
        });

        $this->assertSame([], $errors);
        $this->assertCount(2, $ids);
        $this->assertNotSame($ids[0], $ids[1]);
        $this->assertSame([2, 2], $currents);

        $pool = $this->pool();
        $this->assertSame(2, $pool->getCurrentConnections());
        $this->assertSame(2, $pool->getConnectionsInChannel());
    }

    public function test_container_database_service_gives_each_coroutine_its_own_pooled_connection(): void
    {
        $this->requireSwoole();
        $this->configurePool(['max_connections' => 2, 'wait_timeout' => 2.0]);
        $this->createPoolSchema();
        DB::setDefault('pooled');

        $app = App::getInstance();
        (new \Ryra\Core\Database\DatabaseServiceProvider($app))->register();

        $ids = [];
        $matchesDb = [];
        $errors = [];

        try {
            $this->co(function () use ($app, &$ids, &$matchesDb, &$errors): void {
                $wg = new \Swoole\Coroutine\WaitGroup();
                $wg->add(2);

                for ($i = 0; $i < 2; $i++) {
                    Coroutine::create(function () use ($app, &$ids, &$matchesDb, &$errors, $wg, $i): void {
                        try {
                            $fromContainer = $app->get('database');
                            // Same instance via the class alias, within one coroutine.
                            $this->assertSame($fromContainer, $app->get(Connection::class));

                            $ids[$i] = \spl_object_id($fromContainer);
                            $matchesDb[$i] = $fromContainer === DB::connection();

                            // Hold it while the other coroutine resolves the service.
                            Coroutine::sleep(0.05);
                            $this->assertSame([['x' => 1]], $fromContainer->select('select 1 as x'));
                        } catch (\Throwable $exception) {
                            $errors[$i] = $exception;
                        } finally {
                            $wg->done();
                        }
                    });
                }

                $wg->wait();
                Coroutine::sleep(0.01);
            });

            // A later request (new coroutine) reuses one of the pooled connections.
            $this->co(function () use ($app, &$ids): void {
                $this->assertContains(\spl_object_id($app->get('database')), $ids);
            });
        } finally {
            $this->removeAppBinding($app, 'database');
        }

        $this->assertSame([], $errors);
        $this->assertNotSame($ids[0], $ids[1], 'concurrent coroutines must not share a connection');
        $this->assertSame([true, true], $matchesDb);
        $this->assertSame(2, $this->pool()->getCurrentConnections());
        $this->assertSame(2, $this->pool()->getConnectionsInChannel());
    }

    private function removeAppBinding(object $app, string $id): void
    {
        $reflection = new ReflectionClass($app);

        foreach (['bindings', 'aliases'] as $name) {
            if (!$reflection->hasProperty($name)) {
                continue;
            }

            $property = $reflection->getProperty($name);
            $value = $property->getValue($app);

            foreach ($value as $key => $entries) {
                if (is_array($entries)) {
                    unset($value[$key][$id]);
                }
            }

            unset($value[Connection::class], $value[$id]);
            $property->setValue($app, $value);
        }
    }

    public function test_pool_exhaustion_throws_after_wait_timeout(): void
    {
        $this->requireSwoole();
        $this->configurePool([
            'max_connections' => 1,
            'wait_timeout' => 0.05,
        ]);

        $holderDone = false;
        $error = null;

        $this->co(function () use (&$holderDone, &$error): void {
            $wg = new \Swoole\Coroutine\WaitGroup();
            $wg->add(1);

            Coroutine::create(function () use (&$holderDone, $wg): void {
                try {
                    DB::connection('pooled');
                    Coroutine::sleep(0.2);
                    $holderDone = true;
                } finally {
                    $wg->done();
                }
            });

            // Let the child coroutine acquire the only pool slot first.
            Coroutine::sleep(0.02);

            try {
                DB::connection('pooled');
            } catch (\RuntimeException $exception) {
                $error = $exception;
            }

            $wg->wait();
        });

        $this->assertTrue($holderDone);
        $this->assertInstanceOf(\RuntimeException::class, $error);
        $this->assertStringContainsString('Connection pool exhausted', $error->getMessage());
    }

    public function test_uncommitted_transaction_is_rolled_back_when_released_to_pool(): void
    {
        $this->requireSwoole();
        $this->configurePool();
        $this->createPoolSchema();

        $firstId = null;

        $this->co(function () use (&$firstId): void {
            $connection = DB::connection('pooled');
            $firstId = \spl_object_id($connection);

            $connection->beginTransaction();
            $this->assertSame(1, $connection->transactionLevel());

            DB::table('pool_items')->insert(['name' => 'uncommitted']);

            $this->assertSame(1, DB::table('pool_items')->count());

            // Intentionally leave the transaction open when the coroutine ends.
        });

        $this->assertSame(1, $this->pool()->getConnectionsInChannel());

        $this->co(function () use ($firstId): void {
            $connection = DB::connection('pooled');

            $this->assertSame($firstId, \spl_object_id($connection));
            $this->assertSame(0, $connection->transactionLevel(), 'Pool release must roll back open transactions.');
            $this->assertSame(0, DB::table('pool_items')->count());
        });
    }

    public function test_purge_flushes_and_removes_real_pool(): void
    {
        $this->requireSwoole();
        $this->configurePool([
            'min_connections' => 0,
        ]);
        $this->createPoolSchema();

        $firstId = null;

        $this->co(function () use (&$firstId): void {
            $connection = DB::connection('pooled');
            $firstId = \spl_object_id($connection);
            DB::table('pool_items')->insert(['name' => 'first']);
        });

        $pool = $this->pool();
        $this->assertSame(1, $pool->getConnectionsInChannel());

        $this->co(function (): void {
            DB::purge('pooled');
        });

        $this->assertFalse($this->manager->has('_db:pooled'));
        $this->assertSame(0, $pool->getConnectionsInChannel());
        $this->assertSame(0, $pool->getCurrentConnections());

        // Reconfigure because purge() removes the pool tracking as well.
        $this->configurePool([
            'min_connections' => 0,
        ]);

        $secondId = null;

        $this->co(function () use (&$secondId): void {
            $connection = DB::connection('pooled');
            $secondId = \spl_object_id($connection);

            $this->assertTrue($this->manager->has('_db:pooled'));
            $this->assertInstanceOf(RealPool::class, $this->manager->get('_db:pooled'));

            // A brand new connection: SQLite :memory: schema is empty again.
            $this->assertSame(0, DB::table('sqlite_master')->where('type', 'table')->where('name', 'pool_items')->count());
        });

        $this->assertNotSame($firstId, $secondId);
    }

    /**
     * Run a closure inside a coroutine and rethrow captured errors in the test context.
     */
    private function co(callable $callback): mixed
    {
        $result = null;
        $error = null;

        Coroutine\run(function () use ($callback, &$result, &$error): void {
            try {
                $result = $callback();
            } catch (\Throwable $exception) {
                $error = $exception;
            }
        });

        if ($error instanceof \Throwable) {
            throw $error;
        }

        return $result;
    }

    private function requireSwoole(): void
    {
        if (!class_exists(Coroutine::class)) {
            $this->markTestSkipped('Swoole coroutine extension is required.');
        }
    }

    /**
     * @param array<string, mixed> $pool
     */
    private function configurePool(array $pool = []): void
    {
        DB::configure([
            'pooled' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'pool' => $pool + [
                    'min_connections' => 1,
                    'max_connections' => 2,
                    'wait_timeout' => 1.0,
                    'heartbeat' => -1,
                    'max_idle_time' => 60.0,
                ],
            ],
        ], 'pooled');
    }

    private function createPoolSchema(): void
    {
        $this->co(function (): void {
            DB::statement('CREATE TABLE pool_items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        });
    }

    private function pool(): RealPool
    {
        $pool = $this->manager->get('_db:pooled');

        $this->assertInstanceOf(RealPool::class, $pool);

        return $pool;
    }

    /**
     * @param object $app
     */
    private function clearAppService(object $app, string $id): void
    {
        $reflection = new ReflectionClass($app);
        $property = $reflection->getProperty('singletionInstances');
        $instances = $property->getValue($app);
        unset($instances[$id]);
        $property->setValue($app, $instances);
    }
}
