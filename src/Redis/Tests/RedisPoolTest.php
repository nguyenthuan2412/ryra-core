<?php

namespace Ryra\Core\Redis\Tests;

use Ryra\Core\Pool\PoolManager;
use Ryra\Core\Redis\Connections\Connection;
use Ryra\Core\Redis\Connectors\ConnectorInterface;
use Ryra\Core\Redis\RedisConnectionFactory;
use Ryra\Core\Redis\RedisManager;
use Swoole\Coroutine;

class RedisPoolTest extends RedisTestCase
{
    private function pooled(int $max = 1, array $default = [], array $redis = []): RedisManager
    {
        return $this->manager($default + ['pool_options' => [
            'min_connections' => 1,
            'max_connections' => $max,
            'wait_timeout' => 0.5,
            'heartbeat' => 0,
        ]], $redis);
    }

    private function pool(RedisManager $redis, string $name = 'default'): ?object
    {
        /** @var PoolManager $pools */
        $pools = (new \ReflectionProperty($redis, 'poolManager'))->getValue($redis);

        return $pools->get("_redis:$name");
    }

    public function test_one_coroutine_keeps_its_connection_and_the_next_one_reuses_it(): void
    {
        $redis = $this->pooled();
        $take = fn() => [$redis->connection(), $redis->connection('default')];
        [[$first, $same], [$second]] = $this->coroutines($take, $take);

        $this->assertSame($first, $same);
        $this->assertSame($first, $second);
        $this->assertSame('default', $first->getName());
    }

    public function test_parallel_coroutines_do_not_share_a_connection(): void
    {
        $redis = $this->pooled(4);
        $wrong = [];

        $this->coroutines(function () use ($redis, &$wrong) {
            $group = new Coroutine\WaitGroup();

            for ($i = 0; $i < 100; $i++) {
                $group->add();
                Coroutine::create(function () use ($redis, $group, $i, &$wrong) {
                    Coroutine::defer(static fn() => $group->done());

                    try {
                        $redis->set("k:$i", (string) $i);
                        Coroutine::sleep(0.001);

                        if ($redis->get("k:$i") !== (string) $i) {
                            $wrong[] = $i;
                        }
                    } catch (\Throwable $e) {
                        $wrong[] = $e->getMessage();
                    }
                });
            }

            $group->wait();
        });

        $this->assertSame([], $wrong);
        $this->assertSame(4, $this->pool($redis)->getCurrentConnections());
        $this->assertSame([], (new \ReflectionProperty($redis, 'connections'))->getValue($redis));
        $this->assertSame([], (new \ReflectionProperty($redis, 'pooled'))->getValue($redis));
    }

    public function test_a_connection_without_pool_does_not_empty_the_pool(): void
    {
        $redis = $this->pooled(2, [], ['plain' => $this->server()]);
        $both = fn() => [$redis->connection()->ping(), $redis->connection('plain')->ping()];

        $this->assertSame(array_fill(0, 6, [true, true]), $this->coroutines(...array_fill(0, 6, $both)));
        $this->assertSame(1, $this->pool($redis)->getConnectionsInChannel());
        $this->assertNull($this->pool($redis, 'plain'));
    }

    public function test_release_and_disconnect_return_the_connection(): void
    {
        $redis = $this->pooled(1, [], ['plain' => $this->server()]);

        $this->coroutines(function () use ($redis) {
            $connection = $redis->connection();
            $plain = $redis->connection('plain');

            $redis->release('plain');
            $redis->release('default');
            $this->assertSame(1, $this->pool($redis)->getConnectionsInChannel());
            $this->assertSame($plain, $redis->connection('plain'));
            $this->assertSame($connection, $redis->connection());

            $redis->disconnect();
            $this->assertSame(1, $this->pool($redis)->getConnectionsInChannel());
            $this->assertNotSame($plain, $redis->connection('plain'));
        });
    }

    public function test_the_pool_is_not_used_outside_a_coroutine(): void
    {
        $redis = $this->pooled();
        $this->assertTrue($redis->ping());
        $redis->release();
        $this->assertTrue($redis->ping());
        $this->assertNull($this->pool($redis));
    }

    public function test_the_next_user_gets_a_clean_connection(): void
    {
        foreach ([
            'another database' => fn(Connection $c) => $c->select(14),
            'another database on the raw client' => fn(Connection $c) => $c->client()->select(14),
            'open transaction' => fn(Connection $c) => $c->multi()->set('lost', '1'),
            'open transaction on the raw client' => fn(Connection $c) => $c->client()->multi(),
            'watched key' => fn(Connection $c) => $c->command('watch', ['k']),
            'disconnected' => fn(Connection $c) => $c->disconnect(),
        ] as $leftover => $leave) {
            $redis = $this->pooled();
            $this->connect()->set('k', 'mine');

            [, $seen] = $this->coroutines(
                function () use ($redis, $leave) {
                    $leave($redis->connection());
                },
                function () use ($redis) {
                    $value = $redis->get('k');
                    $this->connect()->set('k', 'changed');

                    return [$value, $redis->transaction(fn(Connection $c) => $c->get('k')), $redis->exists('lost')];
                },
            );

            $this->assertSame(['mine', ['changed'], false], $seen, $leftover);
        }
    }

    public function test_the_configured_database_is_selected_again(): void
    {
        $redis = $this->pooled(1, ['database' => 14]);
        $this->connect(['database' => 14])->set('k', 'mine');

        [, $value] = $this->coroutines(
            fn() => $redis->select(15),
            fn() => $redis->get('k'),
        );

        $this->assertSame('mine', $value);
    }

    public function test_a_connection_closed_by_the_server_while_it_waits(): void
    {
        $redis = $this->pooled();

        $results = $this->coroutines(
            fn() => $redis->set('k', '1'),
            function () use ($redis) {
                $this->kill($redis->connection());
                $redis->release();

                return $redis->get('k');
            },
            fn() => $redis->get('k'),
        );

        $this->assertSame([true, '1', '1'], $results);
    }

    public function test_a_connection_killed_in_the_pool(): void
    {
        $redis = $this->pooled();
        $connection = null;

        $results = $this->coroutines(
            function () use ($redis, &$connection) {
                $connection = $redis->connection();
                return $redis->set('k', '1');
            },
            function () use ($redis, &$connection) {
                $this->raw($this->connect(), 'CLIENT', 'KILL', 'TYPE', 'normal', 'SKIPME', 'yes');
                Coroutine::sleep(0.02);

                return [$redis->get('k'), $redis->connection() === $connection];
            },
        );

        $this->assertSame([true, ['1', true]], $results);
    }

    public function test_the_factory(): void
    {
        $connection = $this->connect();
        $connector = $this->createStub(ConnectorInterface::class);
        $connector->method('connect')->willReturn($connection);
        $factory = new RedisConnectionFactory($connector, ['database' => '14']);

        $this->assertSame($connection, $factory->create());
        $this->assertTrue($factory->ping($connection));
        $this->assertFalse($factory->ping(new \stdClass()));
        $this->assertEqualsWithDelta(time(), $factory->getLastQueryTime($connection), 2);
        $this->assertSame(0, $factory->getLastQueryTime(new \stdClass()));

        $connection->client();
        $factory->reset($connection);
        $connection->set('k', '1');
        $this->assertTrue($this->connect(['database' => 14])->exists('k'));

        $factory->reset(new \stdClass());
        $factory->destroy(new \stdClass());
        $factory->destroy($connection);
        $connection->refresh();
    }
}
