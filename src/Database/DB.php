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
 * @method static Builder whereIn(string $column, array|Builder|Closure $values, string $boolean = 'and', bool $not = false)
 * @method static Builder whereNotIn(string $column, array|Builder|Closure $values, string $boolean = 'and')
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
 * @method static Collection findMany(array|\Ryra\Core\Support\Arrayable|\Traversable $ids, array|string|null $columns = null)
 * @method static mixed value(string $column)
 * @method static \Ryra\Core\Collection\Collection pluck(string $column, ?string $key = null)
 * @method static mixed aggregate(string $function, string $column = '*')
 * @method static int count(string $column = '*')
 * @method static float|int sum(string $column)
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
 * @method static int delete(mixed $id = null)
 * @method static int increment(string $column, int|float $amount = 1, array $extra = [])
 * @method static int decrement(string $column, int|float $amount = 1, array $extra = [])
 * @method static Paginator paginate(int $perPage = 15, ?int $page = null)
 * @method static bool chunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null)
 * @method static bool chunk(int $count, callable $callback)
 * @method static \Ryra\Core\Collection\LazyCollection cursor()
 * @method static \Ryra\Core\Collection\LazyCollection lazy(int $chunkSize = 1000)
 * @method static \Ryra\Core\Collection\LazyCollection lazyById(int $chunkSize = 1000, ?string $column = null, ?string $alias = null)
 * @method static \Ryra\Core\Collection\LazyCollection lazyByIdDesc(int $chunkSize = 1000, ?string $column = null, ?string $alias = null)
 * @method static \Generator lazy()
 * @method static \Generator lazyById(int $chunkSize = 1000, ?string $column = null, ?string $alias = null)
 * @method static \Generator lazyByIdDesc(int $chunkSize = 1000, ?string $column = null, ?string $alias = null)
 * @method static bool chunkByIdDesc(int $count, callable $callback, ?string $column = null, ?string $alias = null)
 * @method static bool orderedChunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null, bool $descending = false)
 * @method static bool each(callable $callback, int $count = 1000)
 * @method static Collection chunkMap(callable $callback, int $count = 1000)
 * @method static mixed firstWhere(string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and')
 * @method static mixed firstOrFail(array|string|null $columns = null)
 * @method static mixed findOrFail(mixed $id, array|string|null $columns = null)
 * @method static Collection getOrFail(array|string|null $columns = null)
 * @method static mixed existsOr(callable $callback)
 * @method static mixed doesntExistOr(callable $callback)
 * @method static mixed soleValue(string $column)
 *
 * @method static Builder whereNot(Closure|string|array $column, mixed $operator = null, mixed $value = null, string $boolean = 'and')
 * @method static Builder orWhereNot(Closure|string|array $column, mixed $operator = null, mixed $value = null)
 * @method static Builder whereNone(array $columns, mixed $operator = null, mixed $value = null, string $boolean = 'and')
 * @method static Builder orWhereNone(array $columns, mixed $operator = null, mixed $value = null)
 * @method static Builder orWhereColumn(string $first, string $operator, ?string $second = null)
 * @method static Builder orWhereRaw(string $sql, array $bindings = [])
 * @method static Builder orWhereNotIn(string $column, array|Builder|Closure $values)
 * @method static Builder orWhereNotNull(string $column, ?string $scope = null)
 * @method static Builder orWhereBetween(string $column, array $values)
 * @method static Builder whereNotBetween(string $column, array $values, string $boolean = 'and')
 * @method static Builder orWhereNotBetween(string $column, array $values)
 * @method static Builder orWhereExists(Closure|Builder $callback)
 * @method static Builder whereNotExists(Closure|Builder $callback, string $boolean = 'and')
 * @method static Builder orWhereNotExists(Closure|Builder $callback)
 * @method static Builder whereLike(string $column, string $value, bool $caseSensitive = false, string $boolean = 'and', bool $not = false)
 * @method static Builder orWhereLike(string $column, string $value, bool $caseSensitive = false)
 * @method static Builder whereNotLike(string $column, string $value, bool $caseSensitive = false, string $boolean = 'and')
 * @method static Builder orWhereNotLike(string $column, string $value, bool $caseSensitive = false)
 * @method static Builder whereDate(string $column, mixed $operator, mixed $value = null, string $boolean = 'and')
 * @method static Builder orWhereDate(string $column, mixed $operator, mixed $value = null)
 * @method static Builder whereTime(string $column, mixed $operator, mixed $value = null, string $boolean = 'and')
 * @method static Builder orWhereTime(string $column, mixed $operator, mixed $value = null)
 * @method static Builder whereDay(string $column, mixed $operator, mixed $value = null, string $boolean = 'and')
 * @method static Builder orWhereDay(string $column, mixed $operator, mixed $value = null)
 * @method static Builder whereMonth(string $column, mixed $operator, mixed $value = null, string $boolean = 'and')
 * @method static Builder orWhereMonth(string $column, mixed $operator, mixed $value = null)
 * @method static Builder whereYear(string $column, mixed $operator, mixed $value = null, string $boolean = 'and')
 * @method static Builder orWhereYear(string $column, mixed $operator, mixed $value = null)
 * @method static Builder whereIntegerInRaw(string $column, array $values, string $boolean = 'and', bool $not = false)
 * @method static Builder orWhereIntegerInRaw(string $column, array $values)
 * @method static Builder whereIntegerNotInRaw(string $column, array $values, string $boolean = 'and')
 * @method static Builder orWhereIntegerNotInRaw(string $column, array $values)
 * @method static Builder whereJsonContains(string $column, mixed $value, string $boolean = 'and', bool $not = false, ?string $path = null)
 * @method static Builder orWhereJsonContains(string $column, mixed $value, ?string $path = null)
 * @method static Builder whereJsonDoesntContain(string $column, mixed $value, string $boolean = 'and', ?string $path = null)
 * @method static Builder orWhereJsonDoesntContain(string $column, mixed $value, ?string $path = null)
 * @method static Builder whereJsonLength(string $column, mixed $operator, mixed $value = null, string $boolean = 'and', ?string $path = null)
 * @method static Builder orWhereJsonLength(string $column, mixed $operator, mixed $value = null, ?string $path = null)
 * @method static Builder whereJsonOverlaps(string $column, mixed $value, string $boolean = 'and', bool $not = false)
 * @method static Builder orWhereJsonOverlaps(string $column, mixed $value)
 * @method static Builder whereJsonDoesntOverlap(string $column, mixed $value, string $boolean = 'and')
 * @method static Builder orWhereJsonDoesntOverlap(string $column, mixed $value)
 * @method static Builder whereFullText(array|string $columns, string $value, ?array $options = null, string $boolean = 'and')
 * @method static Builder orWhereFullText(array|string $columns, string $value, ?array $options = null)
 * @method static Builder whereSub(string $column, string $operator, Builder|Closure|string $query, string $boolean = 'and')
 * @method static Builder orWhereSub(string $column, string $operator, Builder|Closure|string $query)
 * @method static Builder whereRelation(string $relation, string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and')
 * @method static Builder orWhereRelation(string $relation, string $column, mixed $operator = null, mixed $value = null)
 * @method static Builder whereBelongsTo(Model|string $related, ?string $relationshipName = null, string $boolean = 'and')
 * @method static Builder whereKey(mixed $id)
 * @method static Builder whereKeyNot(mixed $id)
 *
 * @method static Builder fromRaw(Expression|string $expression, array $bindings = [])
 * @method static Builder fromSub(Builder|Closure|string $query, string $as)
 * @method static Builder selectSub(Builder|Closure|string $query, string $as)
 * @method static Builder joinWhere(string $table, string $first, string $operator, mixed $second, string $type = 'inner')
 * @method static Builder leftJoinWhere(string $table, string $first, string $operator, mixed $second)
 * @method static Builder rightJoinWhere(string $table, string $first, string $operator, mixed $second)
 * @method static Builder joinSub(Builder|Closure|string $query, string $as, string|Closure $first, ?string $operator = null, ?string $second = null, string $type = 'inner', bool $where = false)
 * @method static Builder leftJoinSub(Builder|Closure|string $query, string $as, string|Closure $first, ?string $operator = null, ?string $second = null)
 * @method static Builder rightJoinSub(Builder|Closure|string $query, string $as, string|Closure $first, ?string $operator = null, ?string $second = null)
 * @method static Builder crossJoin(string|Expression $table)
 * @method static Builder crossJoinSub(Builder|Closure|string $query, string $as)
 * @method static Builder distinct(string|Expression ...$columns)
 *
 * @method static Builder orHaving(string $column, string $operator, mixed $value)
 * @method static Builder orHavingRaw(string $sql, array $bindings = [])
 * @method static Builder havingBetween(string $column, array $values, string $boolean = 'and', bool $not = false)
 * @method static Builder inRandomOrder()
 * @method static Builder reorder(?string $column = null, string $direction = 'asc')
 * @method static Builder forPageBeforeId(int $perPage = 15, mixed $lastId = null, string $column = 'id')
 * @method static Builder forPageAfterId(int $perPage = 15, mixed $lastId = null, string $column = 'id')
 * @method static Builder union(Builder|Closure $query, bool $all = false)
 * @method static Builder unionAll(Builder|Closure $query)
 * @method static Builder lock(string $value)
 * @method static Builder lockForUpdate()
 * @method static Builder sharedLock()
 *
 * @method static int insertOrIgnore(array $values)
 * @method static int insertUsing(array $columns, Builder|Closure $query)
 * @method static int insertOrIgnoreUsing(array $columns, Builder|Closure $query)
 * @method static bool updateOrInsert(array $attributes, array $values = [])
 * @method static int incrementEach(array $columns, array $extra = [])
 * @method static int decrementEach(array $columns, array $extra = [])
 * @method static int deleteById(mixed $id)
 * @method static void truncate()
 * @method static int forceDelete()
 *
 * @method static Builder withExists(string $relation, ?Closure $callback = null, string $boolean = 'and')
 * @method static Builder withAggregate(string|array $relations, string $column, string $function = 'count')
 * @method static Builder orHas(string $relation, string $operator = '>=', int $count = 1)
 * @method static Builder orDoesntHave(string $relation, ?Closure $callback = null)
 * @method static Builder withoutTrashed()
 *
 * @method static Expression raw(mixed $value)
 * @method static string toRawSql()
 * @method static Builder dump()
 * @method static never dd()
 * @method static array getRawBindings()
 * @method static array getUnionBindings()
 * @method static Builder setBindings(array $bindings, string $type = 'where')
 * @method static Builder addBinding(mixed $value, string $type = 'where')
 * @method static Builder cloneWithout(array $properties)
 * @method static Builder cloneWithoutBindings(array $except)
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
     * Configure several connections at once. The default connection can be
     * given as $default or as a string "default" entry in $configs.
     *
     * @param array<string, array<string, mixed>|string> $configs
     */
    public static function configure(array $configs, ?string $default = null): void
    {
        foreach ($configs as $name => $config) {
            if ($name === 'default' && is_string($config)) {
                $default ??= $config;

                continue;
            }

            self::addConnection($name, $config);
        }

        if ($default !== null) {
            self::$default = $default;
        }
    }

    /**
     * Configuration of a named connection (the default one when null).
     *
     * @return array<string, mixed>|null
     */
    public static function getConfig(?string $name = null): ?array
    {
        self::configureFromConfig();

        $name ??= self::$default ?? array_key_first(self::$configs);

        return $name === null ? null : (self::$configs[$name] ?? null);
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

                // Swoole channels can only be manipulated inside a coroutine.
                // Outside one, removing the pool lets its channel/connections be
                // released by garbage collection instead of flushing manually.
                if ($pool !== null && Coroutine::id() > 0) {
                    $pool->flush();
                }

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
