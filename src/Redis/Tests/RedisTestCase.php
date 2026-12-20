<?php

namespace Ryra\Core\Redis\Tests;

use Closure;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Config\Repository;
use Ryra\Core\Pool\PoolManager;
use Ryra\Core\Redis\Connections\Connection;
use Ryra\Core\Redis\RedisManager;
use Swoole\Coroutine;
use Throwable;

/**
 * Needs a throwaway Redis server: databases 14 and 15 are wiped.
 *
 * REDIS_TEST_HOST (default "dragonfly") and REDIS_TEST_PORT (default 6379) give its address.
 * Every test runs on phpredis, and again on Predis in the Predis folder. Without the server,
 * the extension or the library, the tests are skipped.
 */
abstract class RedisTestCase extends TestCase
{
    private static ?bool $reachable = null;

    protected function client(): string
    {
        return 'phpredis';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $client = $this->client();

        if ($client === 'predis' && !class_exists(\Predis\Client::class)) {
            $this->markTestSkipped('Run "composer require --dev predis/predis" to test the Predis client.');
        }

        if ($client === 'phpredis' && !extension_loaded('redis')) {
            $this->markTestSkipped('Install the redis extension to test the phpredis client.');
        }

        if (!(self::$reachable ??= $this->reachable())) {
            $this->markTestSkipped('Set REDIS_TEST_HOST to a throwaway Redis server.');
        }

        foreach ([14, 15] as $database) {
            $this->manager(['database' => $database])->connection()->flushdb();
        }
    }

    /**
     * Only opens the port, without the code under test: if that code is broken, the tests must fail.
     */
    private function reachable(): bool
    {
        // The warning of an unknown host is the expected answer here.
        set_error_handler(static fn() => true);

        try {
            $socket = fsockopen($this->server()['host'], $this->server()['port'], timeout: 2.0);

            return $socket !== false && fclose($socket);
        } finally {
            restore_error_handler();
        }
    }

    protected function server(): array
    {
        return [
            'host' => getenv('REDIS_TEST_HOST') ?: 'dragonfly',
            'port' => (int) (getenv('REDIS_TEST_PORT') ?: 6379),
            'timeout' => 2.0,
        ];
    }

    /**
     * @param array $default Settings of the connection "default"
     * @param array $redis   Other settings of "database.redis"
     */
    protected function manager(array $default = [], array $redis = []): RedisManager
    {
        $config = new Repository();
        $config->set('database', ['redis' => $redis + [
            'client' => $this->client(),
            'default' => $default + $this->server() + ['database' => 15, 'read_timeout' => 5.0],
        ]]);

        return new RedisManager($config, new PoolManager());
    }

    protected function connect(array $default = []): Connection
    {
        return $this->manager($default)->connection();
    }

    /**
     * Send a command as it is, without the prefix.
     */
    protected function raw(Connection $connection, string ...$command): mixed
    {
        return $this->client() === 'predis'
            ? $connection->client()->executeRaw($command)
            : $connection->client()->rawCommand(...$command);
    }

    /**
     * Make the server close this connection.
     */
    protected function kill(Connection $connection): void
    {
        $id = (string) $this->raw($connection, 'CLIENT', 'ID');
        $this->assertEquals(1, $this->raw($this->connect(), 'CLIENT', 'KILL', 'ID', $id));
        usleep(20_000);
    }

    /**
     * Run the steps one after the other, each in its own coroutine, and return their results.
     */
    protected function coroutines(Closure ...$steps): array
    {
        $results = [];
        $error = null;

        Coroutine\run(static function () use ($steps, &$results, &$error) {
            foreach ($steps as $step) {
                $done = new Coroutine\Channel(1);

                Coroutine::create(static function () use ($step, $done, &$results, &$error) {
                    // Registered first, so it runs after the deferred release of the connections.
                    Coroutine::defer(static fn() => $done->push(true));

                    try {
                        $results[] = $step();
                    } catch (Throwable $e) {
                        $error ??= $e;
                    }
                });

                $done->pop();
            }
        });

        if ($error !== null) {
            throw $error;
        }

        return $results;
    }
}
