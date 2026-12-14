<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use Closure;
use RuntimeException;
use Ryra\Core\App;
use Ryra\Core\Contracts\Pool\PoolManager as PoolManagerContract;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Query\Expression;
use Ryra\Core\Coroutine\Coroutine;

/**
 * @method static Builder query()
 * @method static Builder from(string $table, ?string $alias = null)
 * @method static Builder addSelect(string|Expression ...$columns)
 * @method static Builder selectRaw(string $expression, array $bindings = [])
 * @method static Builder distinct()
 * @method static Builder where(string|Closure|array $column, mixed $operator = null, mixed $value = null, string $boolean = 'and')
 * @method static Builder orWhere(string|Closure|array $column, mixed $operator = null, mixed $value = null)
 * @method static Builder whereIn(string $column, array $values, string $boolean = 'and', bool $not = false)
 * @method static Builder whereNotIn(string $column, array $values, string $boolean = 'and')
 * @method static Builder orWhereIn(string $column, array $values)
 * @method static Builder whereNull(string $column, string $boolean = 'and', bool $not = false, ?string $scope = null)
 * @method static Builder whereNotNull(string $column, string $boolean = 'and', ?string $scope = null)
 * @method static Builder orWhereNull(string $column, bool $not = false)
 * @method static Builder whereBetween(string $column, array $values, string $boolean = 'and', bool $not = false)
 * @method static Builder whereColumn(string $first, string $operator, string $second, string $boolean = 'and')
 * @method static Builder whereRaw(string $sql, array $bindings = [], string $boolean = 'and')
 * @method static Builder whereNested(Closure $callback, string $boolean = 'and', bool $not = false)
 * @method static Builder whereExists(Closure $callback, string $boolean = 'and', bool $not = false)
 * @method static Builder withoutGlobalScope(string $scope)
 * @method static Builder withoutGlobalScopes(?array $scopes = null)
 * @method static Builder withTrashed()
 * @method static Builder onlyTrashed()
 * @method static Builder join(string $table, string|Closure $first, ?string $operator = null, ?string $second = null, string $type = 'inner')
 * @method static Builder leftJoin(string $table, string|Closure $first, ?string $operator = null, ?string $second = null)
 * @method static Builder rightJoin(string $table, string|Closure $first, ?string $operator = null, ?string $second = null)
 * @method static Builder groupBy(string|Expression ...$columns)
 * @method static Builder groupByRaw(string $sql, array $bindings = [])
 * @method static Builder having(string $column, string $operator, mixed $value, string $boolean = 'and')
 * @method static Builder havingRaw(string $sql, array $bindings = [], string $boolean = 'and')
 * @method static Builder orderBy(string|Expression $column, string $direction = 'asc')
 * @method static Builder orderByRaw(string $sql, array $bindings = [])
 * @method static Builder orderByDesc(string $column)
 * @method static Builder latest(string $column = 'created_at')
 * @method static Builder oldest(string $column = 'created_at')
 * @method static Builder limit(?int $value)
 * @method static Builder take(int $value)
 * @method static Builder offset(?int $value)
 * @method static Builder skip(int $value)
 * @method static Builder forPage(int $page, int $perPage)
 * @method static Builder with(array|string $relations)
 * @method static Builder whereHas(string $relation, ?Closure $callback = null, string $boolean = 'and')
 * @method static Builder orWhereHas(string $relation, ?Closure $callback = null)
 * @method static Builder whereDoesntHave(string $relation, ?Closure $callback = null, string $boolean = 'and')
 * @method static Builder has(string $relation, string $operator = '>=', int $count = 1)
 * @method static Builder doesntHave(string $relation, ?Closure $callback = null)
 * @method static Builder withCount(string $relation, ?Closure $callback = null)
 * @method static Builder asArray()
 * @method static Builder asClass(string $className, array $relations = [])
 * @method static Builder setModel(Model $model)
 * @method static Builder setConnection(Connection $connection)
 * @method static Model|null getModel()
 * @method static Connection getConnection()
 * @method static \Ryra\Core\Database\Query\Grammar getGrammar()
 * @method static array getWhereBindings()
 * @method static array getJoinBindings()
 * @method static array getHavingBindings()
 * @method static array getBindings()
 * @method static string toSql()
 * @method static array runSelect()
 * @method static Collection get(array|string|null $columns = null)
 * @method static mixed first(array|string|null $columns = null)
 * @method static mixed find(mixed $id, array|string|null $columns = null)
 * @method static Collection findMany(array $ids, array|string|null $columns = null)
 * @method static mixed value(string $column)
 * @method static array pluck(string $column, ?string $key = null)
 * @method static mixed aggregate(string $function, string $column = '*')
 * @method static int count(string $column = '*')
 * @method static float|int|null sum(string $column)
 * @method static float|int|null avg(string $column)
 * @method static mixed min(string $column)
 * @method static mixed max(string $column)
 * @method static bool exists()
 * @method static bool doesntExist()
 * @method static mixed sole(array|string|null $columns = null)
 * @method static bool insert(array $values)
 * @method static int upsert(array $values, array $uniqueBy, ?array $update = null)
 * @method static mixed insertGetId(array $values, ?string $sequence = null)
 * @method static int update(array $values)
 * @method static int delete()
 * @method static int increment(string $column, int|float $amount = 1, array $extra = [])
 * @method static int decrement(string $column, int|float $amount = 1, array $extra = [])
 * @method static Paginator paginate(int $perPage = 15, ?int $page = null)
 * @method static bool chunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null)
 * @method static bool chunk(int $count, callable $callback)
 * @method static \Generator cursor()
 * @method static \Generator lazy()
 *
 * @method static array select(string $sql, array $bindings = [])
 * @method static array|null selectOne(string $sql, array $bindings = [])
 * @method static array selectInto(string $sql, array $bindings, string $className)
 * @method static bool statement(string $sql, array $bindings = [])
 * @method static bool unprepared(string $sql)
 * @method static int affectingStatement(string $sql, array $bindings = [])
 * @method static \PDOStatement run(string $sql, array $bindings = [], bool $fresh = false)
 * @method static string lastInsertId(?string $sequence = null)
 * @method static string quote(mixed $value)
 * @method static int transactionLevel()
 * @method static void beginTransaction()
 * @method static void commit()
 * @method static void rollBack()
 * @method static bool ping()
 * @method static int getLastQueryTime()
 * @method static void close()
 * @method static void disconnect()
 * @method static string driver()
 * @method static string getName()
 * @method static array getConfig()
 * @method static \PDO pdo()
 * @method static \Ryra\Core\Database\Query\Grammar getQueryGrammar()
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
        return Coroutine::id().'|'.$name;
    }

    /**
     * Acquire a connection from the pool when the connection config defines a
     * "pool" section. Returns null when pooling is unavailable/disabled.
     *
     * @param array<string, mixed> $config
     */
    private static function connectionFromPool(string $key, string $name, array $config): ?Connection
    {
        if (
            !isset($config['pool'])
            || !\is_array($config['pool'])
            || Coroutine::id() <= 0
        ) {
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

        Coroutine::defer(static function () use ($key, $poolManager, $poolName, $connection): void {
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
        if (!App::hasService('pool')) {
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
        if (Coroutine::id() <= 0) {
            return;
        }

        Coroutine::defer(static function () use ($key, $connection): void {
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
