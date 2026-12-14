<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DatabaseConnectionFactory;

class DatabaseConnectionFactoryTest extends TestCase
{
    private function factory(array $config = []): DatabaseConnectionFactory
    {
        return new DatabaseConnectionFactory($config + [
            'name' => 'test',
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
    }

    public function test_create_returns_connection(): void
    {
        $connection = $this->factory()->create();

        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertSame('sqlite', $connection->driver());
        $this->assertSame('test', $connection->getName());
    }

    public function test_ping_returns_true_for_live_connection(): void
    {
        $factory = $this->factory();
        $connection = $factory->create();

        $this->assertTrue($factory->ping($connection));
        $this->assertSame(false, $factory->ping(new \stdClass()));
    }

    public function test_reset_rolls_back_all_transaction_levels(): void
    {
        $factory = $this->factory();
        $connection = $factory->create();

        $connection->beginTransaction();
        $connection->beginTransaction();
        $this->assertSame(2, $connection->transactionLevel());

        $factory->reset($connection);
        $this->assertSame(0, $connection->transactionLevel());

        $factory->reset(new \stdClass());
    }

    public function test_get_last_query_time(): void
    {
        $factory = $this->factory();
        $connection = $factory->create();

        $this->assertGreaterThan(0, $factory->getLastQueryTime($connection));
        $this->assertSame(0, $factory->getLastQueryTime(new \stdClass()));

        $connection->select('SELECT 1');
        $this->assertGreaterThan(0, $factory->getLastQueryTime($connection));
    }

    public function test_destroy_disconnects_connection(): void
    {
        $factory = $this->factory();
        $connection = $factory->create();
        $connection->statement('CREATE TABLE t (id INTEGER)');
        $connection->statement('INSERT INTO t (id) VALUES (1)');
        $connection->beginTransaction();
        $connection->beginTransaction();

        $factory->destroy($connection);

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame(0, $connection->getLastQueryTime());

        $factory->destroy(new \stdClass());
    }
}
