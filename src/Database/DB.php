<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use RuntimeException;
use Ryra\Core\App;
use Ryra\Core\Contracts\Pool\PoolManager as PoolManagerContract;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Query\Expression;

/**
 * Static connection manager / facade.
 *
 * DB::configure([
 *     'default' => 'mysql',
 *     'mysql'   => ['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'app', ...],
 * ]);
 *
 * DB::table('users')->where('active', 1)->get();
 */
final class DB
{
    /** @var array<string, array<string, mixed>> */
    private static array $configs = [];

    /** @var array<string, Connection> keyed by "{coroutineId}|{connectionName}" */
    private static array $connections = [];

    /** @var array<string, string> connection name => pool name */
    private static array $dbPools = [];

    private static ?string $default = null;

    /**
     * Register a named connection.
     *
     * @param array<string, mixed> $config
     */
    public static function addConnection(string $name, array $config, bool $default = false): void
    {
        self::purge($name);
        self::$configs[$name] = $config;

        if ($default || self::$default === null) {
            self::$default = $name;
        }
    }

    /**
     * Configure several connections at once.
     *
     * @param array<string, array<string, mixed>> $configs
     */
    public static function configure(array $configs, ?string $default = null): void
    {
        foreach ($configs as $name => $config) {
            if ($name === 'default' && is_string($config)) {
                continue;
            }

            self::addConnection($name, $config);
        }

        if ($default !== null) {
            self::$default = $default;
        }
    }

    public static function setDefault(string $name): void
    {
        self::$default = $name;
    }

    public static function getDefault(): ?string
    {
        return self::$default;
    }

    public static function connection(?string $name = null): Connection
    {
        self::configureFromConfig();

        $name ??= self::$default;

        if ($name === null) {
            $name = array_key_first(self::$configs);
        }

        if ($name === null) {
            throw new RuntimeException('No database connection has been configured.');
        }

        $key = self::connectionKey($name);

        if (!isset(self::$connections[$key])) {
            if (!isset(self::$configs[$name])) {
                throw new RuntimeException('Database connection ['.$name.'] is not configured.');
            }

            $config = ['name' => $name] + self::$configs[$name];
            $connection = self::connectionFromPool($key, $name, $config);

            if ($connection === null) {
                $connection = new Connection($config);
                self::deferDisconnect($key, $connection);
            }

            self::$connections[$key] = $connection;
        }

        return self::$connections[$key];
    }

    public static function table(string $table, ?string $connection = null): Builder
    {
        return self::connection($connection)->table($table);
    }

    public static function raw(string $value): Expression
    {
        return new Expression($value);
    }

    public static function transaction(callable $callback, ?string $connection = null): mixed
    {
        return self::connection($connection)->transaction($callback);
    }

    public static function purge(?string $name = null): void
    {
        $suffix = $name === null ? null : '|'.$name;
        $poolManager = self::poolManager();
        $poolsToRemove = [];

        foreach (self::$connections as $key => $connection) {
            if ($suffix !== null && !\str_ends_with($key, $suffix)) {
                continue;
            }

            $connectionName = \substr($key, \strpos($key, '|') + 1);
            $poolName = '_db:'.$connectionName;

            if ($poolManager !== null && $poolManager->has($poolName)) {
                $poolManager->release($poolName, $connection);
                $poolsToRemove[$poolName] = true;
            } else {
                $connection->disconnect();
            }

            unset(self::$connections[$key]);
        }

        if ($poolManager !== null) {
            if ($name !== null) {
                $poolsToRemove['_db:'.$name] = true;
            }

            foreach (self::$dbPools as $connectionName => $poolName) {
                if ($name === null || $connectionName === $name) {
                    $poolsToRemove[$poolName] = true;
                    unset(self::$dbPools[$connectionName]);
                }
            }

            foreach (\array_keys($poolsToRemove) as $poolName) {
                if (!$poolManager->has($poolName)) {
                    continue;
                }

                $pool = $poolManager->get($poolName);
                $pool?->flush();
                $poolManager->remove($poolName);
            }
        }
    }

    private static function connectionKey(string $name): string
    {
        return self::coroutineId().'|'.$name;
    }

    private static function coroutineId(): int
    {
        if (!\class_exists(\Swoole\Coroutine::class, false)) {
            return -1;
        }

        return \method_exists(\Swoole\Coroutine::class, 'getCid')
            ? \Swoole\Coroutine::getCid()
            : \Swoole\Coroutine::getuid();
    }

    /**
     * Acquire a connection from the pool when the connection config defines a
     * "pool" section. Returns null when pooling is unavailable/disabled.
     *
     * @param array<string, mixed> $config
     */
    private static function connectionFromPool(string $key, string $name, array $config): ?Connection
    {
        if (!isset($config['pool']) || !\is_array($config['pool']) || self::coroutineId() <= 0) {
            return null;
        }

        $poolManager = self::poolManager();

        if ($poolManager === null) {
            return null;
        }

        $poolName = '_db:'.$name;
        self::$dbPools[$name] = $poolName;

        if (!$poolManager->has($poolName)) {
            $poolManager->register(
                $poolName,
                new DatabaseConnectionFactory($config),
                $config['pool'],
            );
        }

        $connection = $poolManager->get($poolName)?->get();

        if (!$connection instanceof Connection) {
            throw new RuntimeException('Database connection pool ['.$poolName.'] did not return a Connection instance.');
        }

        \Swoole\Coroutine::defer(static function () use ($key, $poolManager, $poolName, $connection): void {
            if ((self::$connections[$key] ?? null) !== $connection) {
                return;
            }

            unset(self::$connections[$key]);
            $poolManager->release($poolName, $connection);
        });

        return $connection;
    }

    private static function poolManager(): ?PoolManagerContract
    {
        if (!\class_exists(\Swoole\Coroutine::class, false) || !App::hasService('pool')) {
            return null;
        }

        $manager = App::service('pool');

        return $manager instanceof PoolManagerContract ? $manager : null;
    }

    /**
     * In Swoole, a PDO handle must not be shared between coroutines: it carries
     * transaction state and a statement cache. Release it when the coroutine ends.
     */
    private static function deferDisconnect(string $key, Connection $connection): void
    {
        if (self::coroutineId() <= 0) {
            return;
        }

        \Swoole\Coroutine::defer(static function () use ($key, $connection): void {
            if ((self::$connections[$key] ?? null) !== $connection) {
                return;
            }

            unset(self::$connections[$key]);
            $connection->disconnect();
        });
    }

    /**
     * Lazily configure connections from the "database" config file.
     */
    private static function configureFromConfig(): void
    {
        if (self::$configs !== []) {
            return;
        }

        if (!\function_exists('config') || !\Ryra\Core\App::hasService('config')) {
            return;
        }

        $config = \config('database');

        if (!\is_array($config) || !isset($config['connections']) || !\is_array($config['connections'])) {
            return;
        }

        self::configure($config['connections'], $config['default'] ?? null);
    }

    public static function __callStatic(string $method, array $parameters): mixed
    {
        return self::connection()->{$method}(...$parameters);
    }
}
