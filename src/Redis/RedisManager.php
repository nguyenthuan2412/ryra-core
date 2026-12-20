<?php

namespace Ryra\Core\Redis;

use Ryra\Core\Contracts\Config\Repository;
use Ryra\Core\Coroutine\Coroutine;
use Ryra\Core\Contracts\Pool\Pool;
use Ryra\Core\Contracts\Pool\PoolManager;
use Ryra\Core\Redis\Connections\Connection;
use Ryra\Core\Redis\Connectors\ConnectorInterface;
use Ryra\Core\Redis\Connectors\PhpRedisConnector;
use Ryra\Core\Redis\Connectors\PredisConnector;
use RuntimeException;

class RedisManager
{
    /** @var array<int, array<string, Connection>> */
    protected array $connections = [];

    /** @var array<int, array<string, Pool>> The pools that connections were borrowed from */
    protected array $pooled = [];

    protected array $connectors = [
        'phpredis' => PhpRedisConnector::class,
        'predis' => PredisConnector::class,
    ];

    public function __construct(
        protected Repository $config,
        protected PoolManager $poolManager
    ) {}

    /**
     * Get Redis connection by name.
     */
    public function connection(?string $name = null): Connection
    {
        $name ??= $this->getDefaultConnection();
        $config = $this->getConnectionConfig($name);

        // A pool needs coroutines: outside of them its timer would keep the process alive.
        if (!empty($config['pool']) && Coroutine::id() > 0 && !$this->hasConnectionInCoroutine($name)) {
            return $this->getConnectionFromPool($name, $config);
        }

        return $this->getConnectionInCoroutine($name, $config);
    }

    /**
     * Get the default connection name.
     *
     * "database.redis.default" is either the connection called "default" or the name of another one.
     */
    public function getDefaultConnection(): string
    {
        $default = $this->config->get('database.redis.default');

        return is_string($default) ? $default : 'default';
    }

    /**
     * Get the connection's config.
     */
    public function getConnectionConfig(string $name): array
    {
        $config = $this->config->get("database.redis.$name");

        if (!is_array($config)) {
            throw new RuntimeException("Redis connection [$name] not configured.");
        }

        // Merge with global options
        $options = $this->config->get('database.redis.options', []);

        if (!empty($options['prefix']) && empty($config['prefix'])) {
            $config['prefix'] = $options['prefix'];
        }

        // "pool_options" is the former name of "pool".
        $config['pool'] = $config['pool_options'] ?? $config['pool'] ?? [];

        return $config;
    }

    /**
     * Get the Redis client type (phpredis or predis).
     */
    public function getClient(): string
    {
        return $this->config->get('database.redis.client', 'phpredis');
    }

    /**
     * Create connector instance.
     */
    protected function createConnector(): ConnectorInterface
    {
        $client = $this->getClient();

        if (!isset($this->connectors[$client])) {
            throw new RuntimeException("Unsupported Redis client [$client]. Supported: phpredis, predis");
        }

        $connectorClass = $this->connectors[$client];
        return new $connectorClass();
    }

    /**
     * Get connection from pool.
     */
    protected function getConnectionFromPool(string $name, array $config): Connection
    {
        $poolName = "_redis:$name";

        if (!$this->poolManager->has($poolName)) {
            $connector = $this->createConnector();
            $factory = new RedisConnectionFactory($connector, $config);
            $this->poolManager->register($poolName, $factory, $config['pool']);
        }

        $pool = $this->poolManager->get($poolName);
        $connection = $pool->get();
        $connection->setName($name);
        $connection->refresh();

        $this->setConnectionInCoroutine($name, $connection);
        $this->pooled[Coroutine::id()][$name] = $pool;
        Coroutine::defer(fn() => $this->release($name));

        return $connection;
    }

    /**
     * Return connection to pool. Connections that do not come from a pool stay open.
     */
    public function release(?string $name = null): void
    {
        $cid = Coroutine::id();

        foreach ($this->pooled[$cid] ?? [] as $pooledName => $pool) {
            if ($name === null || $name === $pooledName) {
                $pool->release($this->forget($pooledName));
            }
        }
    }

    /**
     * Close all connections in the current coroutine; those from a pool go back to it.
     */
    public function disconnect(): void
    {
        $this->release();

        foreach (array_keys($this->connections[Coroutine::id()] ?? []) as $name) {
            $this->close($name);
        }
    }

    /**
     * Close a connection that does not come from a pool.
     */
    protected function close(string $name): void
    {
        $cid = Coroutine::id();

        if (isset($this->connections[$cid][$name]) && !isset($this->pooled[$cid][$name])) {
            $this->forget($name)->disconnect();
        }
    }

    /**
     * Remove the connection from the coroutine context.
     */
    protected function forget(string $name): Connection
    {
        $cid = Coroutine::id();
        $connection = $this->connections[$cid][$name];

        unset($this->connections[$cid][$name], $this->pooled[$cid][$name]);

        if (empty($this->connections[$cid])) {
            unset($this->connections[$cid]);
        }

        if (empty($this->pooled[$cid])) {
            unset($this->pooled[$cid]);
        }

        return $connection;
    }

    /**
     * Check if there is a connection in the coroutine.
     */
    protected function hasConnectionInCoroutine(string $name): bool
    {
        return isset($this->connections[Coroutine::id()][$name]);
    }

    /**
     * Save connection to coroutine context.
     */
    protected function setConnectionInCoroutine(string $name, Connection $connection): void
    {
        $this->connections[Coroutine::id()][$name] = $connection;
    }

    /**
     * Get or create connection in coroutine.
     */
    protected function getConnectionInCoroutine(string $name, array $config): Connection
    {
        if ($this->hasConnectionInCoroutine($name)) {
            return $this->connections[Coroutine::id()][$name];
        }

        $connector = $this->createConnector();
        $connection = $connector->connect($config);
        $connection->setName($name);
        $this->setConnectionInCoroutine($name, $connection);

        if (Coroutine::id() > 0) {
            Coroutine::defer(fn() => $this->close($name));
        }

        return $connection;
    }

    /**
     * Create a dedicated connection for subscribing (no pool).
     * This connection will be blocked when subscribing so you need to create it separately.
     * It has no read timeout: a channel may stay silent for hours.
     */
    public function subscriber(?string $name = null): Connection
    {
        $name ??= $this->getDefaultConnection();
        $config = ['read_timeout' => -1, 'persistent' => false] + $this->getConnectionConfig($name);
        $connector = $this->createConnector();
        $connection = $connector->connect($config);
        $connection->setName($name);

        return $connection;
    }

    /**
     * Register custom connector.
     */
    public function extend(string $name, string $connectorClass): static
    {
        $this->connectors[$name] = $connectorClass;
        return $this;
    }

    /**
     * Scan keys on the default connection. __call() cannot give the cursor back.
     */
    public function scan(?int &$cursor, string $pattern = '*', int $count = 10): array|false
    {
        return $this->connection()->scan($cursor, $pattern, $count);
    }

    /**
     * Proxy method calls to default connection.
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->connection()->$method(...$arguments);
    }
}
