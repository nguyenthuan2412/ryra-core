<?php

namespace Ryra\Core\Redis\Tests;

use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Contracts\Pool\PoolManager as PoolManagerContract;
use Ryra\Core\ErrorHandler\Handler;
use Ryra\Core\Redis\Connections\Connection;
use Ryra\Core\Redis\Connectors\PhpRedisConnector;
use Ryra\Core\Redis\Connectors\PredisConnector;
use Ryra\Core\Redis\Facade\Redis;
use Ryra\Core\Redis\RedisManager;
use Ryra\Core\Redis\RedisServiceProvider;
use RuntimeException;

/**
 * Configuration, connectors, the manager without pool, the service and its facade.
 */
class RedisConnectionTest extends RedisTestCase
{
    // ==================== Names ====================

    public function test_default_connection(): void
    {
        $redis = $this->manager();
        $this->assertSame('default', $redis->getDefaultConnection());
        $this->assertSame('default', $redis->connection()->getName());
        $this->assertSame($redis->connection(), $redis->connection('default'));
    }

    public function test_default_connection_can_be_a_name(): void
    {
        $redis = $this->manager([], ['default' => 'main', 'main' => $this->server() + ['database' => 14]]);
        $this->assertSame('main', $redis->getDefaultConnection());
        $this->assertSame('main', $redis->connection()->getName());
        $this->assertSame('main', $redis->subscriber()->getName());
        $redis->set('k', '1');
        $this->assertTrue($this->connect(['database' => 14])->exists('k'));
    }

    public function test_unknown_connection(): void
    {
        $this->expectExceptionMessage('Redis connection [nope] not configured.');
        $this->manager()->connection('nope');
    }

    public function test_phpredis_is_the_default_client(): void
    {
        $redis = new RedisManager(new Repository(), $this->createStub(PoolManagerContract::class));
        $this->assertSame('phpredis', $redis->getClient());
    }

    public function test_unknown_client(): void
    {
        $this->expectExceptionMessage('Unsupported Redis client [nope]. Supported: phpredis, predis');
        $this->manager([], ['client' => 'nope'])->connection();
    }

    public function test_custom_connector(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('ping')->willReturn(true);
        FakeConnector::$connection = $connection;

        $redis = $this->manager([], ['client' => 'fake']);
        $this->assertSame($redis, $redis->extend('fake', FakeConnector::class));
        $this->assertSame($connection, $redis->connection());
        $this->assertTrue($redis->ping());
    }

    // ==================== Connecting ====================

    public function test_database(): void
    {
        $this->connect(['database' => '14'])->set('k', '1');
        $this->assertTrue($this->connect(['database' => 14])->exists('k'));
        $this->assertFalse($this->connect()->exists('k'));
    }

    public function test_a_database_that_does_not_exist_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DB index is out of range');
        $this->connect(['database' => 9999]);
    }

    public function test_no_server(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not connect to Redis at 127.0.0.1:1 - ');
        $this->silently(fn() => $this->connect(['host' => '127.0.0.1', 'port' => 1]));
    }

    public function test_no_server_with_the_error_handler_of_the_framework(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not connect to Redis at 127.0.0.1:1 - ');
        (new Handler())->registerErrorHandler();

        try {
            $this->connect(['host' => '127.0.0.1', 'port' => 1]);
        } finally {
            restore_error_handler();
        }
    }

    private function silently(callable $callback): mixed
    {
        set_error_handler(static fn() => true);

        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }

    public function test_the_default_address(): void
    {
        $connector = $this->client() === 'predis' ? new PredisConnector() : new PhpRedisConnector();

        try {
            // A machine may have its own server there.
            $this->assertTrue($this->silently(fn() => $connector->connect([]))->ping());
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('Could not connect to Redis at 127.0.0.1:6379 - ', $e->getMessage());
        }
    }

    public function test_user_and_password(): void
    {
        $admin = $this->connect();
        $this->raw($admin, 'ACL', 'SETUSER', 'ryra-test', 'on', '>secret', '~*', '&*', '+@all');

        try {
            $user = $this->connect(['username' => 'ryra-test', 'password' => 'secret']);
            $this->assertSame('ryra-test', $this->raw($user, 'ACL', 'WHOAMI'));

            $this->expectException(RuntimeException::class);
            // Predis tries the password alone after the refusal, and reports that answer.
            $this->expectExceptionMessageMatches('/WRONGPASS|AUTH/');
            $this->connect(['username' => 'ryra-test', 'password' => 'wrong']);
        } finally {
            $this->raw($admin, 'ACL', 'DELUSER', 'ryra-test');
        }
    }

    public function test_password_alone(): void
    {
        $admin = $this->connect();
        $this->raw($admin, 'CONFIG', 'SET', 'requirepass', 'secret');

        try {
            $this->assertTrue($this->connect(['password' => 'secret'])->ping());

            $this->expectException(RuntimeException::class);
            $this->connect(['password' => 'wrong']);
        } finally {
            $this->raw($admin, 'CONFIG', 'SET', 'requirepass', '');
        }
    }

    public function test_a_persistent_connection_is_reused(): void
    {
        $id = function (array $settings): string {
            $redis = $this->connect($settings);
            $this->assertTrue($redis->set('k', '1'));
            $id = (string) $this->raw($redis, 'CLIENT', 'ID');
            unset($redis);

            return $id;
        };

        $persistent = ['persistent' => true, 'persistent_id' => 'ryra-test'];
        $this->assertSame($id($persistent), $id($persistent));
        $this->assertNotSame($id([]), $id([]));
    }

    public function test_a_subscriber_is_never_persistent(): void
    {
        $settings = ['persistent' => true, 'persistent_id' => 'ryra-test-subscriber'];
        $subscriber = $this->manager($settings)->subscriber();
        $first = (string) $this->raw($subscriber, 'CLIENT', 'ID');
        unset($subscriber);

        $this->assertNotSame($first, (string) $this->raw($this->connect($settings), 'CLIENT', 'ID'));
    }

    public function test_read_timeout_zero_means_no_limit(): void
    {
        $previous = ini_set('default_socket_timeout', '1');

        try {
            $this->assertNull($this->connect(['read_timeout' => 0])->blpop(['missing'], 1.5));
        } finally {
            ini_set('default_socket_timeout', $previous);
        }
    }

    public function test_ping_refused_by_the_server(): void
    {
        $redis = $this->connect();
        $this->assertTrue($redis->ping());

        $admin = $this->connect();
        $this->raw($admin, 'ACL', 'SETUSER', 'ryra-test', 'on', '>secret', '~*', '+@all');

        try {
            $user = $this->connect(['username' => 'ryra-test', 'password' => 'secret']);
            $this->raw($admin, 'ACL', 'SETUSER', 'ryra-test', '-ping');
            $this->assertFalse($user->ping());
        } finally {
            $this->raw($admin, 'ACL', 'DELUSER', 'ryra-test');
        }
    }

    public function test_ping_when_the_server_does_not_answer(): void
    {
        $redis = $this->connect(['read_timeout' => 0.1]);
        $this->raw($this->connect(), 'CLIENT', 'PAUSE', '300', 'ALL');
        $this->assertFalse($redis->ping());
        usleep(300_000);
        $this->assertTrue($redis->ping());
    }

    // ==================== Manager ====================

    public function test_release_leaves_a_connection_without_pool_open(): void
    {
        $redis = $this->manager();
        $connection = $redis->connection();
        $redis->release();
        $redis->release('default');
        $this->assertSame($connection, $redis->connection());
        $this->assertTrue($connection->ping());
    }

    public function test_disconnect_forgets_the_connections(): void
    {
        $redis = $this->manager();
        $connection = $redis->connection();
        $redis->disconnect();
        $this->assertNotSame($connection, $redis->connection());
        $this->assertTrue($redis->ping());
    }

    public function test_calls_go_to_the_default_connection(): void
    {
        $redis = $this->manager();
        $this->assertTrue($redis->set('k', '1'));
        $this->assertSame('1', $redis->get('k'));
    }

    public function test_service_and_facade(): void
    {
        $instance = new \ReflectionProperty(App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);

        try {
            $app = App::getInstance();
            $source = $this->manager();
            $app->singleton('config', static fn() => (new \ReflectionProperty($source, 'config'))->getValue($source));
            $app->singleton('pool', fn() => $this->createStub(PoolManagerContract::class));
            (new RedisServiceProvider($app))->register();

            $this->assertInstanceOf(RedisManager::class, $app->get('redis'));
            $this->assertSame($app->get('redis'), $app->get(RedisManager::class));

            for ($i = 0; $i < 50; $i++) {
                Redis::set("k:$i", '1');
            }

            $found = [];
            $cursor = null;

            while (($keys = Redis::scan($cursor, 'k:*', 5)) !== false) {
                array_push($found, ...$keys);
                $this->assertLessThan(500, count($found), 'The cursor is lost.');
            }

            $this->assertCount(50, array_unique($found));
        } finally {
            $instance->setValue(null, $previous);
        }
    }
}
