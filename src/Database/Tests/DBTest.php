<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Ryra\Core\App;
use Ryra\Core\Contracts\Pool\ConnectionFactory;
use Ryra\Core\Contracts\Pool\Pool as PoolContract;
use Ryra\Core\Contracts\Pool\PoolManager as PoolManagerContract;
use Ryra\Core\Contracts\Pool\PoolOption;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Query\Expression;

class DBTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        $this->createTable('items', ['id' => 'id', 'name' => 'string']);
    }

    public function test_configure_and_connection_lifecycle(): void
    {
        $this->assertSame($this->driver(), DB::getDefault());

        $first = DB::connection();
        $this->assertInstanceOf(Connection::class, $first);
        $this->assertSame($first, DB::connection());
        $this->assertSame($first, DB::connection($this->driver()));

        DB::purge();
        $second = DB::connection();

        $this->assertNotSame($first, $second);

        DB::purge($this->driver());
        $this->assertNotSame($second, DB::connection());
    }

    public function test_add_connection_and_set_default(): void
    {
        DB::addConnection('secondary', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        DB::setDefault('secondary');
        $this->assertSame('secondary', DB::getDefault());
        $this->assertInstanceOf(Connection::class, DB::connection());
        $this->assertSame('secondary', DB::connection()->getName());

        DB::purge('secondary');
    }

    public function test_unknown_connection_throws(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Database connection [missing] is not configured.');

        DB::connection('missing');
    }

    public function test_table_raw_transaction_and_static_forwarding(): void
    {
        $this->assertInstanceOf(Builder::class, DB::table('items'));
        $this->assertInstanceOf(Expression::class, DB::raw('now()'));

        DB::transaction(function (): void {
            DB::table('items')->insert(['name' => 'a']);
        });

        $this->assertSame(1, DB::table('items')->count());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(1, DB::from('items')->count());
        $this->assertSame(1, (int) DB::select('SELECT count(*) c FROM items')[0]['c']);

        try {
            DB::transaction(function (): void {
                DB::table('items')->insert(['name' => 'rollback']);
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, DB::table('items')->count());
    }

    public function test_configure_replaces_existing_connection(): void
    {
        $first = DB::connection();

        DB::configure([
            'default' => $this->driver(),
            $this->driver() => static::connectionConfigFor(),
        ]);

        $second = DB::connection();

        $this->assertNotSame($first, $second);
    }

    public function test_configure_reads_default_key_from_configs(): void
    {
        DB::configure([
            'default' => 'secondary',
            'secondary' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);

        $this->assertSame('secondary', DB::getDefault());
        $this->assertSame('sqlite', DB::connection()->driver());

        DB::configure(['tertiary' => ['driver' => 'sqlite', 'database' => ':memory:']], 'tertiary');
        $this->assertSame('tertiary', DB::getDefault());
    }

    public function test_pool_connection_lifecycle(): void
    {
        if (!class_exists(\Swoole\Coroutine::class)) {
            $this->markTestSkipped('Swoole coroutine extension is required.');
        }

        $manager = new DBTestPoolManager();
        $app = App::getInstance();
        $this->clearAppService($app, 'pool');
        $app->singleton('pool', fn () => $manager);

        DB::configure([
            'default' => 'pooled',
            'pooled' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'pool' => [
                    'min_connections' => 1,
                    'max_connections' => 2,
                    'wait_timeout' => 3.0,
                    'heartbeat' => -1,
                    'max_idle_time' => 60.0,
                ],
            ],
        ]);

        $released = 0;
        \Swoole\Coroutine\run(function () use ($manager, &$released): void {
            $first = DB::connection('pooled');
            $second = DB::connection('pooled');

            $this->assertSame($first, $second);
            $this->assertTrue($manager->has('_db:pooled'));
        });

        $released = count($manager->get('_db:pooled')->released);
        $this->assertSame(1, $released);

        DB::purge('pooled');
        $this->assertFalse($manager->has('_db:pooled'));

        \Swoole\Coroutine\run(function () use ($manager): void {
            DB::connection('pooled');
            $this->assertTrue($manager->has('_db:pooled'));
        });

        DB::purge('pooled');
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

class DBTestPool implements PoolContract
{
    public array $released = [];

    public function __construct(private ConnectionFactory $factory)
    {
    }

    public function get(): object
    {
        return $this->factory->create();
    }

    public function release(object $connection): void
    {
        $this->released[] = $connection;
    }

    public function getConnectionsInChannel(): int
    {
        return 0;
    }

    public function getCurrentConnections(): int
    {
        return 0;
    }

    public function flush(): void
    {
    }
}

class DBTestPoolManager implements PoolManagerContract
{
    /** @var array<string, DBTestPool> */
    public array $pools = [];

    public function register(string $name, ConnectionFactory $connectionFactory, PoolOption|array $options): void
    {
        $this->pools[$name] = new DBTestPool($connectionFactory);
    }

    public function has(string $name): bool
    {
        return isset($this->pools[$name]);
    }

    public function get(string $name): ?PoolContract
    {
        return $this->pools[$name] ?? null;
    }

    public function release(string $name, object $connection): void
    {
        $this->pools[$name]->release($connection);
    }

    public function remove(string $name): void
    {
        unset($this->pools[$name]);
    }
}
