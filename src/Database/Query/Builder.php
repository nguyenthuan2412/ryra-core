<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Query;

use Closure;
use PDO;
use Ryra\Core\Collection\Collection as BaseCollection;
use Ryra\Core\Collection\LazyCollection;
use Ryra\Core\Database\Collection;
use Ryra\Core\Support\Arrayable;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Exceptions\ModelNotFoundException;
use Ryra\Core\Database\Exceptions\MultipleRecordsFoundException;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Paginator;
use Ryra\Core\Database\Relations\BelongsTo;
use Ryra\Core\Database\Relations\BelongsToMany;
use Ryra\Core\Database\Relations\HasManyThrough;
use Ryra\Core\Database\Relations\MorphTo;
use Ryra\Core\Database\Scopes\Scope;
use Ryra\Core\Database\Support\Str;

/**
 * Fluent, model-aware query builder.
 *
 * Design notes for performance:
 *  - SQL and bindings are kept apart so identical SQL reuses one PDOStatement.
 *  - Hydration reuses a single prototype model via newFromBuilder().
 *  - Eager loading runs a fixed number of queries regardless of row count.
 *  - cursor() streams rows without materializing the whole result set.
 */
class Builder
{
    public string|Expression|null $table = null;

    /** @var list<string|Expression> */
    public array $columns = ['*'];

    public bool $distinct = false;

    /** @var list<array<string, mixed>> */
    public array $wheres = [];

    /** @var list<array<string, mixed>> */
    public array $joins = [];

    /** @var list<string|Expression> */
    public array $groups = [];

    /** @var list<array<string, mixed>> */
    public array $havings = [];

    /** @var list<array<string, mixed>> */
    public array $orders = [];

    public ?int $limit = null;

    public ?int $offset = null;

    /** @var array<string, list<mixed>> */
    public array $bindings = ['select' => [], 'from' => [], 'group' => [], 'order' => []];

    /** @var list<array{query: Builder, all: bool}> */
    public array $unions = [];

    /** Raw lock clause, e.g. "for update". */
    public ?string $lock = null;

    /** Optional flat override for where bindings (setBindings/addBinding). */
    protected ?array $whereBindingsOverride = null;

    /** @var list<string> */
    public array $eagerLoad = [];

    /**
     * When false, get()/first() return raw rows instead of hydrating models.
     */
    public bool $hydrate = true;

    /**
     * When set, get()/first() map rows directly into this class via PDO::FETCH_CLASS.
     *
     * @var class-string|null
     */
    public ?string $mapClass = null;

    /**
     * Relation path => DTO class map used by asClass().
     *
     * @var array<string, class-string>
     */
    public array $dtoRelations = [];

    /** @var array<string, Scope|Closure> */
    protected array $globalScopes = [];

    /** @var array<string, true> */
    protected array $removedGlobalScopes = [];

    protected bool $scopesApplied = false;

    protected ?Model $model = null;

    protected ?Connection $connection = null;

    public function __construct(?Connection $connection = null)
    {
        $this->connection = $connection;
    }

    /* ---------------------------------------------------------------------
     * Model / connection binding
     * ------------------------------------------------------------------ */

    public function setModel(Model $model): static
    {
        $this->model = $model;
        $this->table = $model->getTable();

        return $this;
    }

    public function getModel(): ?Model
    {
        return $this->model;
    }

    public function setConnection(Connection $connection): static
    {
        $this->connection = $connection;

        return $this;
    }

    public function getConnection(): Connection
    {
        return $this->connection ??= DB::connection();
    }

    public function getGrammar(): Grammar
    {
        return $this->getConnection()->getQueryGrammar();
    }

    /* ---------------------------------------------------------------------
     * FROM / SELECT
     * ------------------------------------------------------------------ */

    public function from(string|Expression $table, ?string $alias = null): static
    {
        if ($table instanceof Expression) {
            $this->table = $alias === null
                ? $table
                : new Expression($table->value.' as '.$this->getGrammar()->wrap($alias));

            return $this;
        }

        $this->table = $alias !== null ? $table.' as '.$alias : $table;

        return $this;
    }

    public function fromRaw(Expression|string $expression, array $bindings = []): static
    {
        $this->table = $expression instanceof Expression ? $expression : new Expression($expression);
        $this->bindings['from'] = array_merge($this->bindings['from'], $bindings);

        return $this;
    }

    public function fromSub(Builder|Closure|string $query, string $as): static
    {
        if ($query instanceof Closure) {
            $builder = new static($this->connection);
            $query($builder);
            $query = $builder;
        }

        if ($query instanceof Builder) {
            $sql = $query->toSql();
            $bindings = $query->getBindings();
        } else {
            $sql = $query;
            $bindings = [];
        }

        $this->table = new Expression('('.$sql.') as '.$this->getGrammar()->wrap($as));
        $this->bindings['from'] = array_merge($this->bindings['from'], $bindings);

        return $this;
    }

    public function selectSub(Builder|Closure|string $query, string $as): static
    {
        if ($query instanceof Closure) {
            $builder = new static($this->connection);
            $query($builder);
            $query = $builder;
        }

        if ($query instanceof Builder) {
            $sql = $query->toSql();
            $bindings = $query->getBindings();
        } else {
            $sql = $query;
            $bindings = [];
        }

        $this->columns[] = new Expression('('.$sql.') as '.$this->getGrammar()->wrap($as));
        $this->bindings['select'] = array_merge($this->bindings['select'], $bindings);

        return $this;
    }

    public function select(array|string|Expression ...$columns): static
    {
        $columns = $this->flatten($columns);
        $this->columns = $columns === [] ? ['*'] : $columns;

        return $this;
    }

    public function addSelect(array|string|Expression ...$columns): static
    {
        if ($this->columns === ['*']) {
            $this->columns = [];
        }

        foreach ($this->flatten($columns) as $column) {
            $this->columns[] = $column;
        }

        return $this;
    }

    public function selectRaw(string $expression, array $bindings = []): static
    {
        if ($this->columns === ['*']) {
            $this->columns = [];
        }

        $this->columns[] = new Expression($expression);
        $this->bindings['select'] = array_merge($this->bindings['select'], $bindings);

        return $this;
    }

    public function distinct(string|Expression ...$columns): static
    {
        if ($columns !== []) {
            $this->columns = $columns;
        }

        $this->distinct = true;

        return $this;
    }

    /* ---------------------------------------------------------------------
     * WHERE
     * ------------------------------------------------------------------ */

    public function where(string|Closure|array $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        return $this->addWhere($column, $operator, $value, $boolean, func_num_args());
    }

    public function orWhere(string|Closure|array $column, mixed $operator = null, mixed $value = null): static
    {
        return $this->addWhere($column, $operator, $value, 'or', func_num_args());
    }

    protected function addWhere(string|Closure|array $column, mixed $operator, mixed $value, string $boolean, int $argc): static
    {
        if ($column instanceof Closure) {
            return $this->whereNested($column, $boolean);
        }

        if (is_array($column)) {
            foreach ($column as $key => $val) {
                $this->addWhere($key, '=', $val, $boolean, 3);
            }

            return $this;
        }

        if ($argc <= 1) {
            $operator = '=';
            $value = null;
        } elseif ($argc === 2) {
            $value = $operator;
            $operator = '=';
        }

        $operator = strtolower((string) $operator);

        if ($operator === 'in' && is_array($value)) {
            return $this->whereIn($column, $value, $boolean);
        }

        if (($operator === 'not in' || $operator === 'notin') && is_array($value)) {
            return $this->whereNotIn($column, $value, $boolean);
        }

        if ($operator === 'between' && is_array($value) && count($value) === 2) {
            return $this->whereBetween($column, $value, $boolean);
        }

        if ($value === null) {
            return $this->whereNull($column, $boolean, in_array($operator, ['!=', '<>', 'not'], true));
        }

        $this->wheres[] = [
            'type' => 'basic',
            'column' => $column,
            'operator' => $operator,
            'value' => $value,
            'boolean' => $boolean,
            'bindings' => [$value],
        ];

        return $this;
    }

    public function whereIn(string $column, array|Arrayable|\Traversable|Builder|Closure $values, string $boolean = 'and', bool $not = false): static
    {
        if ($values instanceof Builder || $values instanceof Closure) {
            $query = $this->resolveQuery($values);

            $this->wheres[] = [
                'type' => 'in_sub',
                'column' => $column,
                'sub' => $query->toSql(),
                'boolean' => $boolean,
                'not' => $not,
                'bindings' => $query->getBindings(),
            ];

            return $this;
        }

        $values = array_values($this->valuesToArray($values));

        $this->wheres[] = [
            'type' => 'in',
            'column' => $column,
            'values' => $values,
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => $values,
        ];

        return $this;
    }

    public function whereNotIn(string $column, array|Arrayable|\Traversable|Builder|Closure $values, string $boolean = 'and'): static
    {
        return $this->whereIn($column, $values, $boolean, true);
    }

    public function orWhereIn(string $column, array|Arrayable|\Traversable|Builder|Closure $values): static
    {
        return $this->whereIn($column, $values, 'or');
    }

    public function whereNull(string $column, string $boolean = 'and', bool $not = false, ?string $scope = null): static
    {
        $this->wheres[] = [
            'type' => 'null',
            'column' => $column,
            'boolean' => $boolean,
            'not' => $not,
            'scope' => $scope,
            'bindings' => [],
        ];

        return $this;
    }

    public function whereNotNull(string $column, string $boolean = 'and', ?string $scope = null): static
    {
        return $this->whereNull($column, $boolean, true, $scope);
    }

    public function orWhereNull(string $column, bool $not = false): static
    {
        return $this->whereNull($column, 'or', $not);
    }

    public function whereBetween(string $column, array $values, string $boolean = 'and', bool $not = false): static
    {
        $values = array_values($values);

        $this->wheres[] = [
            'type' => 'between',
            'column' => $column,
            'values' => $values,
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => $values,
        ];

        return $this;
    }

    public function whereColumn(string $first, string $operator, ?string $second = null, string $boolean = 'and'): static
    {
        if ($second === null) {
            $second = $operator;
            $operator = '=';
        }

        $this->wheres[] = [
            'type' => 'column',
            'first' => $first,
            'operator' => $operator,
            'second' => $second,
            'boolean' => $boolean,
            'bindings' => [],
        ];

        return $this;
    }

    public function whereRaw(string $sql, array $bindings = [], string $boolean = 'and'): static
    {
        $this->wheres[] = [
            'type' => 'raw',
            'sql' => $sql,
            'boolean' => $boolean,
            'bindings' => $bindings,
        ];

        return $this;
    }

    public function whereNested(Closure $callback, string $boolean = 'and', bool $not = false): static
    {
        $query = new static($this->connection);
        $callback($query);

        return $this->addNestedWhereQuery($query, $boolean, $not);
    }

    protected function addNestedWhereQuery(Builder $query, string $boolean = 'and', bool $not = false): static
    {
        if ($query->wheres === []) {
            return $this;
        }

        $this->wheres[] = [
            'type' => 'nested',
            'query' => $query,
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => $query->getWhereBindings(),
        ];

        return $this;
    }

    public function whereExists(Closure|Builder $callback, string $boolean = 'and', bool $not = false): static
    {
        $query = $this->resolveQuery($callback);

        $this->wheres[] = [
            'type' => 'exists',
            'query' => $query,
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => $query->getBindings(),
        ];

        return $this;
    }

    protected function resolveQuery(Builder|Closure|string $query): Builder
    {
        if ($query instanceof Builder) {
            return $query;
        }

        if ($query instanceof Closure) {
            $builder = new static($this->connection);
            $query($builder);

            return $builder;
        }

        $builder = new static($this->connection);
        $builder->columns = [new Expression($query)];

        return $builder;
    }

    public function whereNot(Closure|string|array $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        if ($column instanceof Closure) {
            return $this->whereNested($column, $boolean, true);
        }

        $query = new static($this->connection);
        $argc = func_num_args();

        if (is_array($column)) {
            $query->where($column);
        } elseif ($argc <= 2) {
            $query->where($column, '=', $operator);
        } else {
            $query->where($column, $operator, $value);
        }

        return $this->addNestedWhereQuery($query, $boolean, true);
    }

    public function orWhereNot(Closure|string|array $column, mixed $operator = null, mixed $value = null): static
    {
        if ($column instanceof Closure) {
            return $this->whereNested($column, 'or', true);
        }

        $query = new static($this->connection);
        $argc = func_num_args();

        if (is_array($column)) {
            $query->where($column);
        } elseif ($argc <= 2) {
            $query->where($column, '=', $operator);
        } else {
            $query->where($column, $operator, $value);
        }

        return $this->addNestedWhereQuery($query, 'or', true);
    }

    public function whereNone(array $columns, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        $argc = func_num_args();

        return $this->whereNot(function (Builder $query) use ($columns, $operator, $value, $argc): void {
            foreach ($columns as $index => $column) {
                $method = $index === 0 ? 'where' : 'orWhere';

                if ($argc <= 2) {
                    $query->{$method}($column, '=', $operator);
                } else {
                    $query->{$method}($column, $operator, $value);
                }
            }
        }, $boolean);
    }

    public function orWhereNone(array $columns, mixed $operator = null, mixed $value = null): static
    {
        $argc = func_num_args();
        $query = new static($this->connection);

        foreach ($columns as $index => $column) {
            $method = $index === 0 ? 'where' : 'orWhere';

            if ($argc <= 2) {
                $query->{$method}($column, '=', $operator);
            } else {
                $query->{$method}($column, $operator, $value);
            }
        }

        return $this->addNestedWhereQuery($query, 'or', true);
    }

    public function orWhereColumn(string $first, string $operator, ?string $second = null): static
    {
        if ($second === null) {
            $second = $operator;
            $operator = '=';
        }

        return $this->whereColumn($first, $operator, $second, 'or');
    }

    public function orWhereRaw(string $sql, array $bindings = []): static
    {
        return $this->whereRaw($sql, $bindings, 'or');
    }

    public function orWhereNotIn(string $column, array|Arrayable|\Traversable|Builder|Closure $values): static
    {
        return $this->whereNotIn($column, $values, 'or');
    }

    public function orWhereNotNull(string $column, ?string $scope = null): static
    {
        return $this->whereNotNull($column, 'or', $scope);
    }

    public function orWhereBetween(string $column, array $values): static
    {
        return $this->whereBetween($column, $values, 'or');
    }

    public function whereNotBetween(string $column, array $values, string $boolean = 'and'): static
    {
        return $this->whereBetween($column, $values, $boolean, true);
    }

    public function orWhereNotBetween(string $column, array $values): static
    {
        return $this->whereBetween($column, $values, 'or', true);
    }

    public function orWhereExists(Closure|Builder $callback): static
    {
        return $this->whereExists($callback, 'or');
    }

    public function whereNotExists(Closure|Builder $callback, string $boolean = 'and'): static
    {
        return $this->whereExists($callback, $boolean, true);
    }

    public function orWhereNotExists(Closure|Builder $callback): static
    {
        return $this->whereExists($callback, 'or', true);
    }

    public function whereLike(string $column, string $value, bool $caseSensitive = false, string $boolean = 'and', bool $not = false): static
    {
        $this->wheres[] = [
            'type' => 'like',
            'column' => $column,
            'value' => $value,
            'case_sensitive' => $caseSensitive,
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => [$value],
        ];

        return $this;
    }

    public function orWhereLike(string $column, string $value, bool $caseSensitive = false): static
    {
        return $this->whereLike($column, $value, $caseSensitive, 'or');
    }

    public function whereNotLike(string $column, string $value, bool $caseSensitive = false, string $boolean = 'and'): static
    {
        return $this->whereLike($column, $value, $caseSensitive, $boolean, true);
    }

    public function orWhereNotLike(string $column, string $value, bool $caseSensitive = false): static
    {
        return $this->whereLike($column, $value, $caseSensitive, 'or', true);
    }

    public function whereDate(string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        return $this->addDateWhere('date', $column, $operator, $value, $boolean, func_num_args());
    }

    public function orWhereDate(string $column, mixed $operator, mixed $value = null): static
    {
        return $this->addDateWhere('date', $column, $operator, $value, 'or', func_num_args());
    }

    public function whereTime(string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        return $this->addDateWhere('time', $column, $operator, $value, $boolean, func_num_args());
    }

    public function orWhereTime(string $column, mixed $operator, mixed $value = null): static
    {
        return $this->addDateWhere('time', $column, $operator, $value, 'or', func_num_args());
    }

    public function whereDay(string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        return $this->addDateWhere('day', $column, $operator, $value, $boolean, func_num_args());
    }

    public function orWhereDay(string $column, mixed $operator, mixed $value = null): static
    {
        return $this->addDateWhere('day', $column, $operator, $value, 'or', func_num_args());
    }

    public function whereMonth(string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        return $this->addDateWhere('month', $column, $operator, $value, $boolean, func_num_args());
    }

    public function orWhereMonth(string $column, mixed $operator, mixed $value = null): static
    {
        return $this->addDateWhere('month', $column, $operator, $value, 'or', func_num_args());
    }

    public function whereYear(string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        return $this->addDateWhere('year', $column, $operator, $value, $boolean, func_num_args());
    }

    public function orWhereYear(string $column, mixed $operator, mixed $value = null): static
    {
        return $this->addDateWhere('year', $column, $operator, $value, 'or', func_num_args());
    }

    protected function addDateWhere(string $type, string $column, mixed $operator, mixed $value, string $boolean, int $argc): static
    {
        if ($argc === 2) {
            $value = $operator;
            $operator = '=';
        }

        $value = $this->normalizeDateValue($type, $value);

        $this->wheres[] = [
            'type' => $type,
            'column' => $column,
            'operator' => (string) $operator,
            'value' => $value,
            'boolean' => $boolean,
            'bindings' => [$value],
        ];

        return $this;
    }

    protected function normalizeDateValue(string $type, mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return match ($type) {
                'date' => $value->format('Y-m-d'),
                'time' => $value->format('H:i:s'),
                'day' => (int) $value->format('d'),
                'month' => (int) $value->format('m'),
                'year' => (int) $value->format('Y'),
            };
        }

        return match ($type) {
            'day', 'month', 'year' => (int) $value,
            default => $value,
        };
    }

    public function whereIntegerInRaw(string $column, array|Arrayable|\Traversable $values, string $boolean = 'and', bool $not = false): static
    {
        $this->wheres[] = [
            'type' => 'integer_in_raw',
            'column' => $column,
            'values' => array_values($this->valuesToArray($values)),
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => [],
        ];

        return $this;
    }

    public function orWhereIntegerInRaw(string $column, array|Arrayable|\Traversable $values): static
    {
        return $this->whereIntegerInRaw($column, $values, 'or');
    }

    public function whereIntegerNotInRaw(string $column, array|Arrayable|\Traversable $values, string $boolean = 'and'): static
    {
        return $this->whereIntegerInRaw($column, $values, $boolean, true);
    }

    public function orWhereIntegerNotInRaw(string $column, array|Arrayable|\Traversable $values): static
    {
        return $this->whereIntegerInRaw($column, $values, 'or', true);
    }

    public function whereJsonContains(string $column, mixed $value, string $boolean = 'and', bool $not = false, ?string $path = null): static
    {
        $driver = $this->getConnection()->driver();
        $bindings = $this->jsonContainsBindings($value, $path);
        $values = $driver !== 'mysql' && $driver !== 'pgsql' && is_array($value) && array_is_list($value)
            ? array_values($value)
            : null;

        $this->wheres[] = [
            'type' => 'json_contains',
            'column' => $column,
            'value' => $value,
            'values' => $values,
            'path' => $path,
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => $bindings,
        ];

        return $this;
    }

    public function orWhereJsonContains(string $column, mixed $value, ?string $path = null): static
    {
        return $this->whereJsonContains($column, $value, 'or', false, $path);
    }

    public function whereJsonDoesntContain(string $column, mixed $value, string $boolean = 'and', ?string $path = null): static
    {
        return $this->whereJsonContains($column, $value, $boolean, true, $path);
    }

    public function orWhereJsonDoesntContain(string $column, mixed $value, ?string $path = null): static
    {
        return $this->whereJsonContains($column, $value, 'or', true, $path);
    }

    protected function jsonContainsBindings(mixed $value, ?string $path): array
    {
        $driver = $this->getConnection()->driver();

        if ($driver === 'mysql') {
            $bindings = [json_encode($value)];

            if ($path !== null) {
                $bindings[] = '$.'.$path;
            }

            return $bindings;
        }

        if ($driver === 'pgsql') {
            return [json_encode($value)];
        }

        if (is_array($value) && array_is_list($value)) {
            return array_values($value);
        }

        return [is_scalar($value) ? $value : json_encode($value)];
    }

    public function whereJsonLength(string $column, mixed $operator, mixed $value = null, string $boolean = 'and', ?string $path = null): static
    {
        return $this->addJsonLength($column, $operator, $value, $boolean, $path, func_num_args());
    }

    public function orWhereJsonLength(string $column, mixed $operator, mixed $value = null, ?string $path = null): static
    {
        return $this->addJsonLength($column, $operator, $value, 'or', $path, func_num_args());
    }

    protected function addJsonLength(string $column, mixed $operator, mixed $value, string $boolean, ?string $path, int $argc): static
    {
        if ($argc === 2) {
            $value = $operator;
            $operator = '=';
        }

        $this->wheres[] = [
            'type' => 'json_length',
            'column' => $column,
            'operator' => (string) $operator,
            'value' => $value,
            'path' => $path,
            'boolean' => $boolean,
            'bindings' => [$value],
        ];

        return $this;
    }

    public function whereJsonOverlaps(string $column, mixed $value, string $boolean = 'and', bool $not = false): static
    {
        $values = $this->jsonOverlapsBindings($value);

        $this->wheres[] = [
            'type' => 'json_overlaps',
            'column' => $column,
            'values' => $values,
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => $values,
        ];

        return $this;
    }

    public function orWhereJsonOverlaps(string $column, mixed $value): static
    {
        return $this->whereJsonOverlaps($column, $value, 'or');
    }

    public function whereJsonDoesntOverlap(string $column, mixed $value, string $boolean = 'and'): static
    {
        return $this->whereJsonOverlaps($column, $value, $boolean, true);
    }

    public function orWhereJsonDoesntOverlap(string $column, mixed $value): static
    {
        return $this->whereJsonOverlaps($column, $value, 'or', true);
    }

    protected function jsonOverlapsBindings(mixed $value): array
    {
        $driver = $this->getConnection()->driver();

        if ($driver === 'mysql' || $driver === 'pgsql') {
            return [json_encode($value)];
        }

        return is_array($value) ? array_values($value) : [$value];
    }

    public function whereFullText(array|string $columns, string $value, ?array $options = null, string $boolean = 'and'): static
    {
        $columns = (array) $columns;
        $driver = $this->getConnection()->driver();
        $bindings = $driver === 'sqlite'
            ? array_fill(0, count($columns), '%'.$value.'%')
            : [$value];

        $this->wheres[] = [
            'type' => 'fulltext',
            'columns' => $columns,
            'value' => $value,
            'options' => $options ?? [],
            'boolean' => $boolean,
            'bindings' => $bindings,
        ];

        return $this;
    }

    public function orWhereFullText(array|string $columns, string $value, ?array $options = null): static
    {
        return $this->whereFullText($columns, $value, $options, 'or');
    }

    public function whereSub(string $column, string $operator, Builder|Closure|string $query, string $boolean = 'and'): static
    {
        if ($query instanceof Closure) {
            $builder = new static($this->connection);
            $query($builder);
            $query = $builder;
        }

        if ($query instanceof Builder) {
            $sql = $query->toSql();
            $bindings = $query->getBindings();
        } else {
            $sql = $query;
            $bindings = [];
        }

        $this->wheres[] = [
            'type' => 'sub',
            'column' => $column,
            'operator' => $operator,
            'sub' => $sql,
            'boolean' => $boolean,
            'bindings' => $bindings,
        ];

        return $this;
    }

    public function orWhereSub(string $column, string $operator, Builder|Closure|string $query): static
    {
        return $this->whereSub($column, $operator, $query, 'or');
    }

    /**
     * @param array<string, Scope|Closure> $scopes
     */
    public function setGlobalScopes(array $scopes): static
    {
        $this->globalScopes = $scopes;

        return $this;
    }

    public function applyScopes(): static
    {
        if ($this->scopesApplied) {
            return $this;
        }

        $this->scopesApplied = true;

        if ($this->model === null) {
            return $this;
        }

        foreach ($this->globalScopes as $name => $scope) {
            if (isset($this->removedGlobalScopes[$name])) {
                continue;
            }

            if ($scope instanceof Scope) {
                $scope->apply($this, $this->model);
            } else {
                $scope($this);
            }
        }

        return $this;
    }

    public function withoutGlobalScope(string $scope): static
    {
        $this->removedGlobalScopes[$scope] = true;

        $this->wheres = array_values(array_filter(
            $this->wheres,
            static fn (array $where): bool => ($where['scope'] ?? null) !== $scope
        ));

        return $this;
    }

    public function withoutGlobalScopes(?array $scopes = null): static
    {
        if ($scopes === null) {
            foreach (array_keys($this->globalScopes) as $name) {
                $this->removedGlobalScopes[$name] = true;
            }

            $this->removedGlobalScopes['softDeletes'] = true;

            return $this;
        }

        foreach ($scopes as $scope) {
            $this->withoutGlobalScope($scope);
        }

        return $this;
    }

    public function withTrashed(): static
    {
        return $this->withoutGlobalScope('softDeletes');
    }

    public function onlyTrashed(): static
    {
        $this->withoutGlobalScope('softDeletes');
        $column = $this->model?->getDeletedAtColumn() ?? 'deleted_at';

        if ($this->model !== null) {
            $column = $this->model->getTable().'.'.$column;
        }

        return $this->whereNotNull($column);
    }

    public function withoutTrashed(): static
    {
        $this->withoutGlobalScope('softDeletes');
        $column = $this->model?->getDeletedAtColumn() ?? 'deleted_at';

        if ($this->model !== null) {
            $column = $this->model->getTable().'.'.$column;
        }

        return $this->whereNull($column);
    }

    /* ---------------------------------------------------------------------
     * JOIN
     * ------------------------------------------------------------------ */

    public function join(string $table, string|Closure $first, ?string $operator = null, ?string $second = null, string $type = 'inner'): static
    {
        if ($first instanceof Closure) {
            $clause = new JoinClause($table, $type);
            $first($clause);
            $this->joins[] = $clause->toArray();

            return $this;
        }

        $this->joins[] = [
            'table' => $table,
            'type' => $type,
            'wheres' => [[
                'first' => $first,
                'operator' => $operator ?? '=',
                'second' => $second,
                'boolean' => 'and',
            ]],
            'bindings' => [],
        ];

        return $this;
    }

    public function leftJoin(string $table, string|Closure $first, ?string $operator = null, ?string $second = null): static
    {
        return $this->join($table, $first, $operator, $second, 'left');
    }

    public function rightJoin(string $table, string|Closure $first, ?string $operator = null, ?string $second = null): static
    {
        return $this->join($table, $first, $operator, $second, 'right');
    }

    public function joinWhere(string $table, string $first, string $operator, mixed $second, string $type = 'inner'): static
    {
        $this->joins[] = [
            'table' => $table,
            'type' => $type,
            'wheres' => [[
                'first' => $first,
                'operator' => $operator,
                'second' => '?',
                'boolean' => 'and',
                'value' => $second,
            ]],
            'bindings' => [$second],
        ];

        return $this;
    }

    public function leftJoinWhere(string $table, string $first, string $operator, mixed $second): static
    {
        return $this->joinWhere($table, $first, $operator, $second, 'left');
    }

    public function rightJoinWhere(string $table, string $first, string $operator, mixed $second): static
    {
        return $this->joinWhere($table, $first, $operator, $second, 'right');
    }

    public function joinSub(Builder|Closure|string $query, string $as, string|Closure $first, ?string $operator = null, ?string $second = null, string $type = 'inner', bool $where = false): static
    {
        if ($query instanceof Closure) {
            $builder = new static($this->connection);
            $query($builder);
            $query = $builder;
        }

        if ($query instanceof Builder) {
            $sql = $query->toSql();
            $bindings = $query->getBindings();
        } else {
            $sql = $query;
            $bindings = [];
        }

        $table = new Expression('('.$sql.') as '.$this->getGrammar()->wrap($as));

        if ($first instanceof Closure) {
            $clause = new JoinClause($as, $type);
            $first($clause);
            $join = $clause->toArray();
            $join['table'] = $table;
            $join['bindings'] = array_merge($bindings, $join['bindings']);
            $this->joins[] = $join;

            return $this;
        }

        $wheres = [[
            'first' => $first,
            'operator' => $operator ?? '=',
            'second' => $where ? '?' : (string) $second,
            'boolean' => 'and',
        ]];

        $joinBindings = [];

        if ($where) {
            $wheres[0]['value'] = $second;
            $joinBindings[] = $second;
        }

        $this->joins[] = [
            'table' => $table,
            'type' => $type,
            'wheres' => $wheres,
            'bindings' => array_merge($bindings, $joinBindings),
        ];

        return $this;
    }

    public function leftJoinSub(Builder|Closure|string $query, string $as, string|Closure $first, ?string $operator = null, ?string $second = null): static
    {
        return $this->joinSub($query, $as, $first, $operator, $second, 'left');
    }

    public function rightJoinSub(Builder|Closure|string $query, string $as, string|Closure $first, ?string $operator = null, ?string $second = null): static
    {
        return $this->joinSub($query, $as, $first, $operator, $second, 'right');
    }

    public function crossJoin(string|Expression $table): static
    {
        $this->joins[] = [
            'table' => $table,
            'type' => 'cross',
            'wheres' => [],
            'bindings' => [],
        ];

        return $this;
    }

    public function crossJoinSub(Builder|Closure|string $query, string $as): static
    {
        if ($query instanceof Closure) {
            $builder = new static($this->connection);
            $query($builder);
            $query = $builder;
        }

        if ($query instanceof Builder) {
            $sql = $query->toSql();
            $bindings = $query->getBindings();
        } else {
            $sql = $query;
            $bindings = [];
        }

        $this->joins[] = [
            'table' => new Expression('('.$sql.') as '.$this->getGrammar()->wrap($as)),
            'type' => 'cross',
            'wheres' => [],
            'bindings' => $bindings,
        ];

        return $this;
    }

    /* ---------------------------------------------------------------------
     * GROUP / HAVING / ORDER / LIMIT
     * ------------------------------------------------------------------ */

    public function groupBy(string|Expression ...$columns): static
    {
        foreach ($columns as $column) {
            $this->groups[] = $column;
        }

        return $this;
    }

    public function groupByRaw(string $sql, array $bindings = []): static
    {
        $this->groups[] = new Expression($sql);
        $this->bindings['group'] = array_merge($this->bindings['group'], $bindings);

        return $this;
    }

    public function having(string $column, string $operator, mixed $value, string $boolean = 'and'): static
    {
        $this->havings[] = [
            'type' => 'basic',
            'column' => $column,
            'operator' => $operator,
            'value' => $value,
            'boolean' => $boolean,
            'bindings' => [$value],
        ];

        return $this;
    }

    public function havingRaw(string $sql, array $bindings = [], string $boolean = 'and'): static
    {
        $this->havings[] = [
            'type' => 'raw',
            'sql' => $sql,
            'boolean' => $boolean,
            'bindings' => $bindings,
        ];

        return $this;
    }

    public function orHaving(string $column, string $operator, mixed $value): static
    {
        return $this->having($column, $operator, $value, 'or');
    }

    public function orHavingRaw(string $sql, array $bindings = []): static
    {
        return $this->havingRaw($sql, $bindings, 'or');
    }

    public function havingBetween(string $column, array $values, string $boolean = 'and', bool $not = false): static
    {
        $values = array_values($values);

        $this->havings[] = [
            'type' => 'between',
            'column' => $column,
            'values' => $values,
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => $values,
        ];

        return $this;
    }

    public function orderBy(string|Expression $column, string $direction = 'asc'): static
    {
        if ($column instanceof Expression) {
            $this->orders[] = [
                'type' => 'raw',
                'sql' => $column->value,
            ];

            return $this;
        }

        $this->orders[] = [
            'column' => $column,
            'direction' => strtolower($direction) === 'desc' ? 'desc' : 'asc',
        ];

        return $this;
    }

    public function orderByRaw(string $sql, array $bindings = []): static
    {
        $this->orders[] = [
            'type' => 'raw',
            'sql' => $sql,
        ];
        $this->bindings['order'] = array_merge($this->bindings['order'], $bindings);

        return $this;
    }

    public function orderByDesc(string $column): static
    {
        return $this->orderBy($column, 'desc');
    }

    public function latest(string $column = 'created_at'): static
    {
        return $this->orderByDesc($column);
    }

    public function oldest(string $column = 'created_at'): static
    {
        return $this->orderBy($column, 'asc');
    }

    public function limit(?int $value): static
    {
        $this->limit = $value;

        return $this;
    }

    public function take(int $value): static
    {
        return $this->limit($value);
    }

    public function offset(?int $value): static
    {
        $this->offset = $value;

        return $this;
    }

    public function skip(int $value): static
    {
        return $this->offset($value);
    }

    public function forPage(int $page, int $perPage): static
    {
        return $this->offset(max(0, ($page - 1) * $perPage))->limit($perPage);
    }

    public function forPageBeforeId(int $perPage = 15, mixed $lastId = null, string $column = 'id'): static
    {
        if ($lastId !== null) {
            $this->where($column, '<', $lastId);
        }

        return $this->orderBy($column, 'desc')->limit($perPage);
    }

    public function forPageAfterId(int $perPage = 15, mixed $lastId = null, string $column = 'id'): static
    {
        if ($lastId !== null) {
            $this->where($column, '>', $lastId);
        }

        return $this->orderBy($column, 'asc')->limit($perPage);
    }

    public function inRandomOrder(): static
    {
        $this->orders[] = [
            'type' => 'raw',
            'sql' => $this->getGrammar()->randomFunction(),
        ];

        return $this;
    }

    public function reorder(?string $column = null, string $direction = 'asc'): static
    {
        $this->orders = [];
        $this->bindings['order'] = [];

        if ($column !== null) {
            $this->orderBy($column, $direction);
        }

        return $this;
    }

    public function union(Builder|Closure $query, bool $all = false): static
    {
        if ($query instanceof Closure) {
            $builder = new static($this->connection);
            $query($builder);
            $query = $builder;
        }

        $this->unions[] = [
            'query' => $query,
            'all' => $all,
        ];

        return $this;
    }

    public function unionAll(Builder|Closure $query): static
    {
        return $this->union($query, true);
    }

    public function lock(string $value): static
    {
        $this->lock = $value;

        return $this;
    }

    public function lockForUpdate(): static
    {
        return $this->lock('for update');
    }

    public function sharedLock(): static
    {
        return $this->lock('for share');
    }

    /* ---------------------------------------------------------------------
     * Eager loading
     * ------------------------------------------------------------------ */

    public function with(array|string $relations): static
    {
        foreach ((array) $relations as $relation) {
            $this->eagerLoad[] = $relation;
        }

        return $this;
    }

    /* ---------------------------------------------------------------------
     * Relationship existence / aggregates
     * ------------------------------------------------------------------ */

    public function whereHas(string $relation, ?Closure $callback = null, string $boolean = 'and'): static
    {
        $query = $this->relationExistenceQuery($relation, $callback);

        return $this->whereRaw('exists ('.$query->toSql().')', $query->getBindings(), $boolean);
    }

    public function orWhereHas(string $relation, ?Closure $callback = null): static
    {
        return $this->whereHas($relation, $callback, 'or');
    }

    public function whereDoesntHave(string $relation, ?Closure $callback = null, string $boolean = 'and'): static
    {
        $query = $this->relationExistenceQuery($relation, $callback);

        return $this->whereRaw('not exists ('.$query->toSql().')', $query->getBindings(), $boolean);
    }

    public function has(string $relation, string $operator = '>=', int $count = 1, string $boolean = 'and'): static
    {
        $allowed = ['>=', '>', '=', '!=', '<', '<='];

        if (!in_array($operator, $allowed, true)) {
            throw new \InvalidArgumentException('Invalid has() operator ['.$operator.'].');
        }

        $query = $this->relationExistenceQuery($relation);
        $query->columns = [];
        $query->selectRaw('count(*)');

        return $this->whereRaw(
            '('.$query->toSql().') '.$operator.' ?',
            array_merge($query->getBindings(), [$count]),
            $boolean,
        );
    }

    public function orHas(string $relation, string $operator = '>=', int $count = 1): static
    {
        return $this->has($relation, $operator, $count, 'or');
    }

    public function doesntHave(string $relation, ?Closure $callback = null, string $boolean = 'and'): static
    {
        $query = $this->relationExistenceQuery($relation, $callback);
        $query->columns = [];
        $query->selectRaw('count(*)');

        return $this->whereRaw('('.$query->toSql().') = 0', $query->getBindings(), $boolean);
    }

    public function orDoesntHave(string $relation, ?Closure $callback = null): static
    {
        return $this->doesntHave($relation, $callback, 'or');
    }

    public function whereRelation(string $relation, string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        if (func_num_args() === 3) {
            $value = $operator;
            $operator = '=';
        }

        return $this->whereHas($relation, static function (Builder $query) use ($column, $operator, $value): void {
            $query->where($column, $operator, $value);
        }, $boolean);
    }

    public function orWhereRelation(string $relation, string $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 3) {
            $value = $operator;
            $operator = '=';
        }

        return $this->whereRelation($relation, $column, $operator, $value, 'or');
    }

    public function whereBelongsTo(Model|string $related, ?string $relationshipName = null, string $boolean = 'and'): static
    {
        if (is_string($related)) {
            $related = new $related();
        }

        $relationshipName ??= Str::snake(basename(str_replace('\\', '/', $related::class)));

        return $this->where($relationshipName.'_'.$related->getKeyName(), '=', $related->getKey(), $boolean);
    }

    public function whereKey(mixed $id): static
    {
        $key = $this->model?->getKeyName() ?? 'id';

        if (is_array($id)) {
            return $this->whereIn($key, $id);
        }

        return $this->where($key, '=', $id);
    }

    public function whereKeyNot(mixed $id): static
    {
        $key = $this->model?->getKeyName() ?? 'id';

        if (is_array($id)) {
            return $this->whereNotIn($key, $id);
        }

        return $this->where($key, '!=', $id);
    }

    public function withExists(string $relation, ?Closure $callback = null, string $boolean = 'and'): static
    {
        $query = $this->relationExistenceQuery($relation, $callback);
        $alias = Str::snake($relation).'_exists';

        $this->columns[] = new Expression('exists ('.$query->toSql().') as '.$alias);
        $this->bindings['select'] = array_merge($this->bindings['select'], $query->getBindings());

        return $this;
    }

    public function withAggregate(string|array $relations, string $column, string $function = 'count'): static
    {
        $relation = is_array($relations) ? (string) reset($relations) : $relations;
        $query = $this->relationExistenceQuery($relation);
        $query->columns = [new Expression($function.'('.$this->getGrammar()->wrap($column).')')];
        $alias = Str::snake($relation.'_'.$function.'_'.$column);

        $this->columns[] = new Expression('('.$query->toSql().') as '.$alias);
        $this->bindings['select'] = array_merge($this->bindings['select'], $query->getBindings());

        return $this;
    }

    public function withCount(string $relation, ?Closure $callback = null): static
    {
        $query = $this->relationExistenceQuery($relation, $callback);
        $query->columns = [];
        $query->selectRaw('count(*)');

        $alias = Str::snake($relation).'_count';
        $this->columns[] = new Expression('('.$query->toSql().') as '.$alias);
        $this->bindings['select'] = array_merge($this->bindings['select'], $query->getBindings());

        return $this;
    }

    protected function relationExistenceQuery(string $relationName, ?Closure $callback = null): Builder
    {
        if ($this->model === null) {
            throw new \RuntimeException('Relationship queries require a model query.');
        }

        $relation = $this->model->getRelationForEagerLoad($relationName);

        if ($relation instanceof MorphTo) {
            throw new \RuntimeException('whereHas()/withCount() do not support MorphTo relations.');
        }

        $query = clone $relation->getQuery();
        $relatedModel = $query->getModel();

        if ($relatedModel === null) {
            throw new \RuntimeException('Unable to resolve the related model for ['.$relationName.'].');
        }

        $parentTable = $this->model->getTable();
        $relatedTable = $relatedModel->getTable();

        $query->select($relatedTable.'.'.$relatedModel->getKeyName());

        if ($relation instanceof BelongsToMany) {
            $query->whereColumn(
                $relation->getPivotTable().'.'.$relation->getForeignPivotKey(),
                '=',
                $parentTable.'.'.Str::unqualify($relation->getParentKey()),
            );
        } elseif ($relation instanceof HasManyThrough) {
            $query->whereColumn(
                $relation->getThroughTable().'.'.$relation->getFirstKey(),
                '=',
                $parentTable.'.'.Str::unqualify($relation->getLocalKey()),
            );
        } elseif ($relation instanceof BelongsTo) {
            $query->whereColumn(
                $relatedTable.'.'.Str::unqualify($relation->getLocalKey()),
                '=',
                $parentTable.'.'.Str::unqualify($relation->getForeignKey()),
            );
        } else {
            $query->whereColumn(
                $relatedTable.'.'.Str::unqualify($relation->getForeignKey()),
                '=',
                $parentTable.'.'.Str::unqualify($relation->getLocalKey()),
            );
        }

        if ($callback !== null) {
            $callback($query);
        }

        return $query;
    }

    /**
     * Return plain rows instead of model instances (lowest memory mode).
     */
    public function asArray(): static
    {
        $this->hydrate = false;
        $this->mapClass = null;
        $this->dtoRelations = [];

        return $this;
    }

    /**
     * Map rows directly into a declared-property class using PDO::FETCH_CLASS.
     *
     * The class should expose public properties and must not require
     * constructor arguments. Nested relations are supported through the map:
     *
     *     ->with(['posts.comments'])
     *     ->asClass(UserDto::class, [
     *         'posts' => PostDto::class,
     *         'posts.comments' => CommentDto::class,
     *     ])
     *
     * @param class-string $className
     * @param array<string, class-string> $relations relation path => DTO class
     */
    public function asClass(string $className, array $relations = []): static
    {
        $this->mapClass = $className;
        $this->dtoRelations = $relations;
        $this->hydrate = true;

        if ($this->columns === ['*']) {
            $columns = $this->dtoColumns($className, array_keys($relations));

            if ($columns !== []) {
                $this->columns = $columns;
            }
        }

        return $this;
    }

    /* ---------------------------------------------------------------------
     * Bindings
     * ------------------------------------------------------------------ */

    public function getWhereBindings(): array
    {
        if ($this->whereBindingsOverride !== null) {
            return $this->whereBindingsOverride;
        }

        $bindings = [];

        foreach ($this->wheres as $where) {
            if (!empty($where['bindings'])) {
                $bindings = array_merge($bindings, $where['bindings']);
            }
        }

        return $bindings;
    }

    public function getJoinBindings(): array
    {
        $bindings = [];

        foreach ($this->joins as $join) {
            if (!empty($join['bindings'])) {
                $bindings = array_merge($bindings, $join['bindings']);
            }
        }

        return $bindings;
    }

    public function getHavingBindings(): array
    {
        $bindings = [];

        foreach ($this->havings as $having) {
            if (!empty($having['bindings'])) {
                $bindings = array_merge($bindings, $having['bindings']);
            }
        }

        return $bindings;
    }

    public function getBindings(): array
    {
        return array_merge(
            $this->bindings['select'],
            $this->bindings['from'],
            $this->getJoinBindings(),
            $this->getWhereBindings(),
            $this->bindings['group'],
            $this->getHavingBindings(),
            $this->bindings['order'],
            $this->getUnionBindings(),
        );
    }

    public function getUnionBindings(): array
    {
        $bindings = [];

        foreach ($this->unions as $union) {
            $bindings = array_merge($bindings, $union['query']->getBindings());
        }

        return $bindings;
    }

    public function getRawBindings(): array
    {
        return [
            'select' => $this->bindings['select'],
            'from' => $this->bindings['from'],
            'join' => $this->getJoinBindings(),
            'where' => $this->getWhereBindings(),
            'group' => $this->bindings['group'],
            'having' => $this->getHavingBindings(),
            'order' => $this->bindings['order'],
            'union' => $this->getUnionBindings(),
        ];
    }

    public function setBindings(array $bindings, string $type = 'where'): static
    {
        if ($type === 'where') {
            $this->whereBindingsOverride = array_values($bindings);

            return $this;
        }

        if (in_array($type, ['select', 'from', 'group', 'order'], true)) {
            $this->bindings[$type] = array_values($bindings);
        }

        return $this;
    }

    public function addBinding(mixed $value, string $type = 'where'): static
    {
        if ($type === 'where') {
            $this->whereBindingsOverride ??= $this->getWhereBindings();
            $this->whereBindingsOverride[] = $value;

            return $this;
        }

        if (in_array($type, ['select', 'from', 'group', 'order'], true)) {
            $this->bindings[$type][] = $value;
        }

        return $this;
    }

    /* ---------------------------------------------------------------------
     * Execution
     * ------------------------------------------------------------------ */

    public function toSql(): string
    {
        $this->applyScopes();

        return $this->getGrammar()->compileSelect($this);
    }

    public function runSelect(): array
    {
        return $this->getConnection()->select($this->toSql(), $this->getBindings());
    }

    public function get(array|string|null $columns = null): Collection
    {
        if ($columns !== null) {
            $this->select($columns);
        }

        if ($this->mapClass !== null) {
            $objects = $this->getConnection()->selectInto($this->toSql(), $this->getBindings(), $this->mapClass);

            if ($objects !== []) {
                $this->loadDtoRelations($objects);
            }

            return new Collection($objects);
        }

        $results = $this->hydrate($this->runSelect());

        if ($results !== [] && $this->eagerLoad !== [] && $this->model !== null && $this->hydrate) {
            Model::eagerLoadRelations($results, $this->eagerLoad);
        }

        return new Collection($results);
    }

    public function first(array|string|null $columns = null): mixed
    {
        if ($columns !== null) {
            $this->select($columns);
        }

        $this->take(1);

        if ($this->mapClass !== null) {
            $objects = $this->getConnection()->selectInto($this->toSql(), $this->getBindings(), $this->mapClass);
            $object = $objects[0] ?? null;

            if ($object !== null) {
                $this->loadDtoRelations([$object]);
            }

            return $object;
        }

        $row = $this->getConnection()->selectOne($this->toSql(), $this->getBindings());

        if ($row === null) {
            return null;
        }

        if ($this->model === null || !$this->hydrate) {
            return $row;
        }

        $model = $this->model->newFromBuilder($row);

        if ($this->eagerLoad !== []) {
            Model::eagerLoadRelations([$model], $this->eagerLoad);
        }

        return $model;
    }

    public function firstWhere(string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): mixed
    {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        return $this->where($column, $operator, $value, $boolean)->first();
    }

    public function firstOrFail(array|string|null $columns = null): mixed
    {
        $result = $this->first($columns);

        if ($result === null) {
            $class = $this->model !== null ? $this->model::class : 'records';

            throw new ModelNotFoundException('No query results for model ['.$class.'].');
        }

        return $result;
    }

    public function find(mixed $id, array|string|null $columns = null): mixed
    {
        if (is_array($id)) {
            return $this->findMany($id, $columns);
        }

        $key = $this->model?->getKeyName() ?? 'id';

        return $this->where($key, '=', $id)->first($columns);
    }

    public function findOrFail(mixed $id, array|string|null $columns = null): mixed
    {
        if (is_array($id)) {
            $results = $this->findMany($id, $columns);

            if ($results->isEmpty()) {
                $class = $this->model !== null ? $this->model::class : 'records';

                throw new ModelNotFoundException('No query results for model ['.$class.'].');
            }

            return $results;
        }

        $result = $this->find($id, $columns);

        if ($result === null) {
            $class = $this->model !== null ? $this->model::class : 'records';

            throw new ModelNotFoundException('No query results for model ['.$class.'].');
        }

        return $result;
    }

    public function findMany(array|Arrayable|\Traversable $ids, array|string|null $columns = null): Collection
    {
        $key = $this->model?->getKeyName() ?? 'id';

        return $this->whereIn($key, $ids)->get($columns);
    }

    public function value(string $column): mixed
    {
        $row = $this->first([$column]);

        if ($row === null) {
            return null;
        }

        $name = Str::unqualify($column);

        if ($row instanceof Model) {
            return $row->getAttribute($name);
        }

        return $row[$name] ?? $row[$column] ?? null;
    }

    /**
     * Get a collection of one column's values, optionally keyed by another
     * column (same contract as Laravel's Builder::pluck()).
     *
     * @return BaseCollection<array-key, mixed>
     */
    public function pluck(string $column, ?string $key = null): BaseCollection
    {
        $columns = $key !== null ? [$column, $key] : [$column];
        $results = $this->get($columns);

        $out = [];
        $valueName = Str::unqualify($column);
        $keyName = $key !== null ? Str::unqualify($key) : null;

        foreach ($results as $row) {
            $value = $row instanceof Model ? $row->getAttribute($valueName) : ($row[$valueName] ?? null);

            if ($keyName === null) {
                $out[] = $value;
            } else {
                $keyValue = $row instanceof Model ? $row->getAttribute($keyName) : ($row[$keyName] ?? null);
                $out[$keyValue] = $value;
            }
        }

        return new BaseCollection($out);
    }

    public function aggregate(string $function, string $column = '*'): mixed
    {
        $clone = clone $this;
        $clone->orders = [];
        $clone->limit = null;
        $clone->offset = null;
        $clone->bindings['select'] = [];

        $grammar = $clone->getGrammar();
        $expression = $function === 'count' && $column === '*'
            ? 'count(*)'
            : $function.'('.$grammar->wrap($column).')';

        $clone->columns = [$expression];

        $row = $clone->runSelect()[0] ?? null;

        if ($row === null) {
            return $function === 'count' ? 0 : null;
        }

        $value = array_values($row)[0];

        if ($function === 'count') {
            return (int) $value;
        }

        if (is_int($value) || is_float($value) || !is_numeric($value)) {
            return $value;
        }

        // Numeric strings (MySQL/Postgres drivers): keep integers as int.
        return preg_match('/^-?\d+$/', (string) $value) === 1 ? (int) $value : (float) $value;
    }

    public function count(string $column = '*'): int
    {
        return (int) $this->aggregate('count', $column);
    }

    public function sum(string $column): float|int
    {
        // Laravel: an empty set sums to 0, never null.
        return $this->aggregate('sum', $column) ?? 0;
    }

    public function avg(string $column): float|int|null
    {
        return $this->aggregate('avg', $column);
    }

    public function min(string $column): mixed
    {
        return $this->aggregate('min', $column);
    }

    public function max(string $column): mixed
    {
        return $this->aggregate('max', $column);
    }

    public function exists(): bool
    {
        $clone = clone $this;
        $clone->columns = [new Expression('1')];
        $clone->orders = [];
        $clone->limit = 1;
        $clone->offset = null;

        return $clone->runSelect() !== [];
    }

    public function doesntExist(): bool
    {
        return !$this->exists();
    }

    public function sole(array|string|null $columns = null): mixed
    {
        $results = $this->take(2)->get($columns);

        if ($results->count() === 0) {
            $class = $this->model !== null ? $this->model::class : 'records';

            throw new ModelNotFoundException('No query results for model ['.$class.'].');
        }

        if ($results->count() > 1) {
            throw new MultipleRecordsFoundException('Multiple records found.');
        }

        return $results->first();
    }

    public function getOrFail(array|string|null $columns = null): Collection
    {
        $results = $this->get($columns);

        if ($results->isEmpty()) {
            $class = $this->model !== null ? $this->model::class : 'records';

            throw new ModelNotFoundException('No query results for model ['.$class.'].');
        }

        return $results;
    }

    public function existsOr(callable $callback): mixed
    {
        return $this->exists() ? true : $callback();
    }

    public function doesntExistOr(callable $callback): mixed
    {
        return $this->doesntExist() ? true : $callback();
    }

    public function soleValue(string $column): mixed
    {
        $row = $this->sole([$column]);
        $name = Str::unqualify($column);

        if ($row instanceof Model) {
            return $row->getAttribute($name);
        }

        return $row[$name] ?? $row[$column] ?? null;
    }

    /* ---------------------------------------------------------------------
     * Write operations
     * ------------------------------------------------------------------ */

    public function insert(array $values): bool
    {
        if ($values === []) {
            return true;
        }

        [$sql, $bindings] = $this->compileInsert($values);
        $this->getConnection()->affectingStatement($sql, $bindings);

        return true;
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    protected function compileInsert(array $values): array
    {
        if (!array_is_list($values) || !is_array($values[0] ?? null)) {
            $values = [$values];
        }

        $columns = array_keys($values[0]);
        $grammar = $this->getGrammar();
        $rows = [];
        $bindings = [];

        foreach ($values as $row) {
            $cells = [];

            foreach ($columns as $column) {
                $value = $row[$column] ?? null;

                if ($value instanceof Expression) {
                    $cells[] = $value->value;
                } else {
                    $cells[] = '?';
                    $bindings[] = $value;
                }
            }

            $rows[] = '('.implode(', ', $cells).')';
        }

        $sql = 'insert into '.$grammar->wrapTable($this->table ?? '')
            .' ('.$grammar->columnize($columns).') values '.implode(', ', $rows);

        return [$sql, $bindings];
    }

    public function insertOrIgnore(array $values): int
    {
        if ($values === []) {
            return 0;
        }

        [$sql, $bindings] = $this->compileInsert($values);
        $sql = $this->compileInsertIgnoreSql($sql);

        return $this->getConnection()->affectingStatement($sql, $bindings);
    }

    protected function compileInsertIgnoreSql(string $sql): string
    {
        $driver = $this->getConnection()->driver();

        if ($driver === 'mysql' || $driver === 'sqlite') {
            return preg_replace('/^insert\s+/i', 'insert or ignore ', $sql, 1) ?? $sql;
        }

        if ($driver === 'pgsql') {
            return $sql.' on conflict do nothing';
        }

        return $sql;
    }

    public function insertUsing(array $columns, Builder|Closure $query): int
    {
        $sub = $this->resolveSubQuery($query);
        $grammar = $this->getGrammar();
        $sql = 'insert into '.$grammar->wrapTable($this->table ?? '')
            .' ('.$grammar->columnize($columns).') '.$sub->toSql();

        return $this->getConnection()->affectingStatement($sql, $sub->getBindings());
    }

    public function insertOrIgnoreUsing(array $columns, Builder|Closure $query): int
    {
        $sub = $this->resolveSubQuery($query);
        $grammar = $this->getGrammar();
        $sql = 'insert into '.$grammar->wrapTable($this->table ?? '')
            .' ('.$grammar->columnize($columns).') '.$sub->toSql();

        return $this->getConnection()->affectingStatement($this->compileInsertIgnoreSql($sql), $sub->getBindings());
    }

    protected function resolveSubQuery(Builder|Closure $query): Builder
    {
        if ($query instanceof Builder) {
            return $query;
        }

        $builder = new static($this->connection);
        $query($builder);

        return $builder;
    }

    public function upsert(array $values, array $uniqueBy, ?array $update = null): int
    {
        if ($values === []) {
            return 0;
        }

        if (!array_is_list($values) || !is_array($values[0] ?? null)) {
            $values = [$values];
        }

        $columns = array_keys($values[0]);
        $update ??= array_values(array_diff($columns, $uniqueBy));

        $grammar = $this->getGrammar();
        $rowPlaceholder = '('.implode(', ', array_fill(0, count($columns), '?')).')';
        $rows = [];
        $bindings = [];

        foreach ($values as $row) {
            $rows[] = $rowPlaceholder;

            foreach ($columns as $column) {
                $bindings[] = $row[$column] ?? null;
            }
        }

        $table = $grammar->wrapTable($this->table ?? '');
        $columnList = $grammar->columnize($columns);
        $insert = 'insert into '.$table.' ('.$columnList.') values '.implode(', ', $rows);

        if ($this->getConnection()->driver() === 'mysql') {
            $sets = [];

            foreach ($update as $column) {
                $sets[] = $grammar->wrap($column).' = values('.$grammar->wrap($column).')';
            }

            $sql = $insert.' on duplicate key update '.implode(', ', $sets);
        } else {
            $sets = [];

            foreach ($update as $column) {
                $sets[] = $grammar->wrap($column).' = excluded.'.$grammar->wrap($column);
            }

            $sql = $insert.' on conflict ('.$grammar->columnize($uniqueBy).') '
                .($update === [] ? 'do nothing' : 'do update set '.implode(', ', $sets));
        }

        return $this->getConnection()->affectingStatement($sql, $bindings);
    }

    public function insertGetId(array $values, ?string $sequence = null): mixed
    {
        $this->insert($values);

        $id = $this->getConnection()->lastInsertId($sequence);

        if ($id === '' || $id === null) {
            return null;
        }

        return ctype_digit($id) ? (int) $id : $id;
    }

    public function update(array $values): int
    {
        $this->applyScopes();

        $grammar = $this->getGrammar();
        $sets = [];
        $bindings = [];

        foreach ($values as $column => $value) {
            if ($value instanceof Expression) {
                $sets[] = $grammar->wrap($column).' = '.$value->value;
            } else {
                $sets[] = $grammar->wrap($column).' = ?';
                $bindings[] = $value;
            }
        }

        $sql = 'update '.$grammar->wrapTable($this->table ?? '')
            .' set '.implode(', ', $sets)
            .$grammar->compileWheres($this->wheres);

        $bindings = array_merge($bindings, $this->getWhereBindings());

        return $this->getConnection()->affectingStatement($sql, $bindings);
    }

    /**
     * Delete matching records; like Laravel, a given $id restricts the delete
     * to that primary key instead of being silently ignored.
     */
    public function delete(mixed $id = null): int
    {
        if ($id !== null) {
            $key = $this->model?->getKeyName() ?? 'id';
            $qualifier = is_string($this->table)
                ? (preg_split('/\s+as\s+/i', $this->table)[1] ?? $this->table).'.'
                : '';
            $this->where($qualifier.$key, '=', $id);
        }

        $this->applyScopes();

        $grammar = $this->getGrammar();
        $sql = 'delete from '.$grammar->wrapTable($this->table ?? '')
            .$grammar->compileWheres($this->wheres);

        return $this->getConnection()->affectingStatement($sql, $this->getWhereBindings());
    }

    public function increment(string $column, int|float $amount = 1, array $extra = []): int
    {
        $expression = new Expression(
            $this->getGrammar()->wrap($column).' + '.$this->getConnection()->quote($amount)
        );

        return $this->update(array_merge($extra, [$column => $expression]));
    }

    public function decrement(string $column, int|float $amount = 1, array $extra = []): int
    {
        $expression = new Expression(
            $this->getGrammar()->wrap($column).' - '.$this->getConnection()->quote($amount)
        );

        return $this->update(array_merge($extra, [$column => $expression]));
    }

    public function incrementEach(array $columns, array $extra = []): int
    {
        $grammar = $this->getGrammar();
        $connection = $this->getConnection();
        $updates = [];

        foreach ($columns as $column => $amount) {
            $updates[$column] = new Expression($grammar->wrap($column).' + '.$connection->quote($amount));
        }

        return $this->update(array_merge($extra, $updates));
    }

    public function decrementEach(array $columns, array $extra = []): int
    {
        $grammar = $this->getGrammar();
        $connection = $this->getConnection();
        $updates = [];

        foreach ($columns as $column => $amount) {
            $updates[$column] = new Expression($grammar->wrap($column).' - '.$connection->quote($amount));
        }

        return $this->update(array_merge($extra, $updates));
    }

    public function deleteById(mixed $id): int
    {
        $key = $this->model?->getKeyName() ?? 'id';

        if (is_array($id)) {
            return $this->whereIn($key, $id)->delete();
        }

        return $this->where($key, '=', $id)->delete();
    }

    public function truncate(): void
    {
        $this->getConnection()->statement($this->getGrammar()->compileTruncate($this));
    }

    public function forceDelete(): int
    {
        return $this->delete();
    }

    public function updateOrInsert(array $attributes, array $values = []): bool
    {
        $query = (clone $this)->where($attributes);

        if ($query->exists()) {
            $query->update($values);

            return true;
        }

        return $this->insert(array_merge($attributes, $values));
    }

    /* ---------------------------------------------------------------------
     * Pagination / streaming
     * ------------------------------------------------------------------ */

    public function paginate(int $perPage = 15, ?int $page = null): Paginator
    {
        $page = $page ?? 1;
        $total = $this->count();
        $items = $this->forPage($page, $perPage)->get();

        return new Paginator($items, $total, $perPage, $page);
    }

    public function chunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        $column ??= $this->model?->getKeyName() ?? 'id';
        $alias ??= $column;
        $lastId = null;
        $page = 1;

        do {
            $query = clone $this;

            if ($lastId !== null) {
                $query->where($column, '>', $lastId);
            }

            $results = $query->orderBy($column)->limit($count)->get();

            if ($results->isEmpty()) {
                return true;
            }

            if ($callback($results, $page) === false) {
                return false;
            }

            $lastId = $this->resultAttribute($results->last(), $alias, $column);

            if ($lastId === null) {
                return true;
            }

            $page++;
        } while ($results->count() === $count);

        return true;
    }

    protected function resultAttribute(mixed $item, string $alias, string $column): mixed
    {
        $key = Str::unqualify($alias);

        if ($item instanceof Model) {
            return $item->getAttribute($key);
        }

        if (is_array($item)) {
            return $item[$key] ?? $item[Str::unqualify($column)] ?? null;
        }

        if (is_object($item) && property_exists($item, $key)) {
            return $item->{$key};
        }

        return null;
    }

    public function chunk(int $count, callable $callback): bool
    {
        $page = 1;

        do {
            $results = (clone $this)->forPage($page, $count)->get();

            if ($results->isEmpty()) {
                return true;
            }

            if ($callback($results, $page) === false) {
                return false;
            }

            $page++;
        } while ($results->count() === $count);

        return true;
    }

    /**
     * Stream results one model at a time. Uses a fresh statement so it never
     * disturbs the shared prepared-statement cache while iterating.
     *
     * @return LazyCollection<int, Model|array>
     */
    public function cursor(): LazyCollection
    {
        return new LazyCollection(function (): \Generator {
            $statement = $this->getConnection()->run($this->toSql(), $this->getBindings(), true);

            try {
                while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                    yield $this->model !== null ? $this->model->newFromBuilder($row) : $row;
                }
            } finally {
                $statement->closeCursor();
            }
        });
    }

    /**
     * @return LazyCollection<int, Model|array>
     */
    public function lazy(int $chunkSize = 1000): LazyCollection
    {
        return $this->cursor();
    }

    /**
     * @return LazyCollection<int, Model|array>
     */
    public function lazyById(int $chunkSize = 1000, ?string $column = null, ?string $alias = null): LazyCollection
    {
        return new LazyCollection(function () use ($chunkSize, $column, $alias): \Generator {
            $column ??= $this->model?->getKeyName() ?? 'id';
            $alias ??= $column;
            $lastId = null;

            do {
                $query = clone $this;

                if ($lastId !== null) {
                    $query->where($column, '>', $lastId);
                }

                $results = $query->orderBy($column)->limit($chunkSize)->get();

                if ($results->isEmpty()) {
                    return;
                }

                foreach ($results as $item) {
                    yield $item;
                }

                $lastId = $this->resultAttribute($results->last(), $alias, $column);
            } while ($results->count() === $chunkSize && $lastId !== null);
        });
    }

    /**
     * @return LazyCollection<int, Model|array>
     */
    public function lazyByIdDesc(int $chunkSize = 1000, ?string $column = null, ?string $alias = null): LazyCollection
    {
        return new LazyCollection(function () use ($chunkSize, $column, $alias): \Generator {
            $column ??= $this->model?->getKeyName() ?? 'id';
            $alias ??= $column;
            $lastId = null;

            do {
                $query = clone $this;

                if ($lastId !== null) {
                    $query->where($column, '<', $lastId);
                }

                $results = $query->orderByDesc($column)->limit($chunkSize)->get();

                if ($results->isEmpty()) {
                    return;
                }

                foreach ($results as $item) {
                    yield $item;
                }

                $lastId = $this->resultAttribute($results->last(), $alias, $column);
            } while ($results->count() === $chunkSize && $lastId !== null);
        });
    }

    public function chunkByIdDesc(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        $column ??= $this->model?->getKeyName() ?? 'id';
        $alias ??= $column;
        $lastId = null;
        $page = 1;

        do {
            $query = clone $this;

            if ($lastId !== null) {
                $query->where($column, '<', $lastId);
            }

            $results = $query->orderByDesc($column)->limit($count)->get();

            if ($results->isEmpty()) {
                return true;
            }

            if ($callback($results, $page) === false) {
                return false;
            }

            $lastId = $this->resultAttribute($results->last(), $alias, $column);

            if ($lastId === null) {
                return true;
            }

            $page++;
        } while ($results->count() === $count);

        return true;
    }

    public function orderedChunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null, bool $descending = false): bool
    {
        return $descending
            ? $this->chunkByIdDesc($count, $callback, $column, $alias)
            : $this->chunkById($count, $callback, $column, $alias);
    }

    public function each(callable $callback, int $count = 1000): bool
    {
        return $this->chunk($count, static function ($items) use ($callback): bool {
            foreach ($items as $item) {
                if ($callback($item) === false) {
                    return false;
                }
            }

            return true;
        });
    }

    public function chunkMap(callable $callback, int $count = 1000): Collection
    {
        $results = new Collection();

        $this->chunk($count, static function ($items) use ($results, $callback): void {
            foreach ($items->map($callback) as $item) {
                $results->push($item);
            }
        });

        return $results;
    }

    public function raw(mixed $value): Expression
    {
        return $value instanceof Expression ? $value : new Expression((string) $value);
    }

    public function dump(): static
    {
        var_dump($this->toSql(), $this->getBindings());

        return $this;
    }

    public function dd(): never
    {
        var_dump($this->toSql(), $this->getBindings());
        exit(1);
    }

    public function toRawSql(): string
    {
        $sql = $this->toSql();
        $bindings = $this->getBindings();
        $index = 0;

        return preg_replace_callback('/\?/', function () use (&$index, $bindings): string {
            if (!array_key_exists($index, $bindings)) {
                return '?';
            }

            $value = $bindings[$index++];

            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            }

            if ($value === null) {
                return 'null';
            }

            if (is_bool($value)) {
                return $value ? '1' : '0';
            }

            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }

            return $this->getConnection()->quote((string) $value);
        }, $sql) ?? $sql;
    }

    public function cloneWithout(array $properties): static
    {
        $clone = clone $this;

        foreach ($properties as $property) {
            $clone->{$property} = match ($property) {
                'columns' => ['*'],
                'distinct' => false,
                'wheres', 'joins', 'groups', 'havings', 'orders', 'unions', 'eagerLoad' => [],
                'limit', 'offset', 'lock', 'table' => null,
                'bindings' => ['select' => [], 'from' => [], 'group' => [], 'order' => []],
                'whereBindingsOverride' => null,
                default => $clone->{$property} ?? null,
            };
        }

        return $clone;
    }

    public function cloneWithoutBindings(array $except): static
    {
        $clone = clone $this;

        foreach (['select', 'from', 'group', 'order'] as $type) {
            if (!in_array($type, $except, true)) {
                $clone->bindings[$type] = [];
            }
        }

        if (!in_array('where', $except, true)) {
            $clone->whereBindingsOverride = [];
        }

        if (!in_array('union', $except, true)) {
            $clone->unions = [];
        }

        return $clone;
    }

    /* ---------------------------------------------------------------------
     * Hydration
     * ------------------------------------------------------------------ */

    /**
     * Resolve the columns declared by a DTO, excluding relation properties.
     *
     * @param class-string $className
     * @param list<string> $relationPaths
     *
     * @return list<string>
     */
    protected function dtoColumns(string $className, array $relationPaths): array
    {
        static $cache = [];

        $relationProperties = [];

        foreach ($relationPaths as $path) {
            $relationProperties[explode('.', $path, 2)[0]] = true;
        }

        $cacheKey = $className.'|'.implode(',', array_keys($relationProperties));

        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        if (!class_exists($className)) {
            return $cache[$cacheKey] = [];
        }

        $reflection = new \ReflectionClass($className);
        $columns = [];

        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || isset($relationProperties[$property->getName()])) {
                continue;
            }

            $columns[] = $property->getName();
        }

        return $cache[$cacheKey] = $columns;
    }

    /**
     * @param list<object> $objects
     */
    protected function loadDtoRelations(array $objects): void
    {
        if ($this->model === null) {
            throw new \RuntimeException('asClass() relations require a model query, not DB::table().');
        }

        $relations = $this->eagerLoad !== [] ? $this->eagerLoad : array_keys($this->dtoRelations);

        if ($relations === []) {
            return;
        }

        Model::eagerLoadDtoRelations($objects, $relations, $this->dtoRelations, $this->model);
    }

    protected function hydrate(array $rows): array
    {
        if ($this->model === null || !$this->hydrate) {
            return $rows;
        }

        // One method call for the whole result set; Model::hydrateRows() loops
        // internally with a cloned prototype to avoid a constructor per row.
        return $this->model->hydrateRows($rows);
    }

    /* ---------------------------------------------------------------------
     * Dynamic where + scopes
     * ------------------------------------------------------------------ */

    /**
     * Accept arrays, collections (Arrayable) and other iterables as a value
     * list, like Laravel does for whereIn()/findMany().
     *
     * @return array<array-key, mixed>
     */
    protected function valuesToArray(array|Arrayable|\Traversable $values): array
    {
        if (is_array($values)) {
            return $values;
        }

        return $values instanceof Arrayable ? $values->toArray() : iterator_to_array($values, false);
    }

    public function __call(string $method, array $parameters): mixed
    {
        if (str_starts_with($method, 'where') && strlen($method) > 5) {
            $column = Str::snake(substr($method, 5));

            return $this->where($column, '=', ...$parameters);
        }

        if ($this->model !== null) {
            $scope = 'scope'.ucfirst($method);

            if (method_exists($this->model, $scope)) {
                $result = $this->model->{$scope}($this, ...$parameters);

                return $result ?? $this;
            }
        }

        throw new \BadMethodCallException(sprintf('Method %s::%s does not exist.', static::class, $method));
    }

    /**
     * @param array<int, mixed> $columns
     *
     * @return list<string>
     */
    protected function flatten(array $columns): array
    {
        $out = [];

        foreach ($columns as $column) {
            if (is_array($column)) {
                foreach ($column as $item) {
                    $out[] = $item;
                }
            } else {
                $out[] = $column;
            }
        }

        return $out;
    }
}
