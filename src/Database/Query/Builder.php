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
use Ryra\Core\Pagination\Cursor;
use Ryra\Core\Pagination\CursorPaginator;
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

    /** When true, delete() removes soft-deleted models instead of trashing them. */
    protected bool $forceDeleting = false;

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

        if (is_string($operator)) {
            $lower = strtolower(trim($operator));

            if ($lower === 'in' && is_array($value)) {
                return $this->whereIn($column, $value, $boolean);
            }

            if (($lower === 'not in' || $lower === 'notin') && is_array($value)) {
                return $this->whereNotIn($column, $value, $boolean);
            }

            if ($lower === 'between' && is_array($value) && count($value) === 2) {
                return $this->whereBetween($column, $value, $boolean);
            }
        }

        if ($value === null) {
            $lower = is_string($operator) ? strtolower(trim($operator)) : null;

            return match ($lower) {
                '=', 'is' => $this->whereNull($column, $boolean),
                '!=', '<>', 'not', 'is not' => $this->whereNull($column, $boolean, true),
                default => throw new \InvalidArgumentException('Illegal operator and value combination.'),
            };
        }

        $operator = Operators::validate($operator);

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
            'operator' => Operators::validate($operator),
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

    protected function resolveQuery(Builder|Closure $query): Builder
    {
        if ($query instanceof Builder) {
            return $query;
        }

        $builder = new static($this->connection);
        $query($builder);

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
        $binding = $this->getGrammar()->prepareLikeBinding($value, $caseSensitive);

        $this->wheres[] = [
            'type' => 'like',
            'column' => $column,
            'value' => $value,
            'case_sensitive' => $caseSensitive,
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => [$binding],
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
            'operator' => Operators::validate($operator),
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
        $this->wheres[] = [
            'type' => 'json_contains',
            'column' => $column,
            'value' => $value,
            'path' => $path,
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => $this->getGrammar()->prepareJsonContainsBindings($value, $path),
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
        // Two-argument form: whereJsonLength('col', 3). With named arguments
        // (whereJsonLength('col', 3, path: 'a')) func_num_args() also counts
        // the skipped parameters, so fall back to checking for a missing value.
        if ($argc === 2 || ($value === null && !in_array($operator, ['=', '<', '>', '<=', '>=', '<>', '!='], true))) {
            $value = $operator;
            $operator = '=';
        }

        $this->wheres[] = [
            'type' => 'json_length',
            'column' => $column,
            'operator' => Operators::validate($operator),
            'value' => $value,
            'path' => $path,
            'boolean' => $boolean,
            'bindings' => [$value],
        ];

        return $this;
    }

    public function whereJsonOverlaps(string $column, mixed $value, string $boolean = 'and', bool $not = false): static
    {
        $values = $this->getGrammar()->prepareJsonOverlapsBindings($value);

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

    public function whereFullText(array|string $columns, string $value, ?array $options = null, string $boolean = 'and'): static
    {
        $columns = array_values((array) $columns);
        $bindings = $this->getGrammar()->prepareFullTextBindings($columns, $value, $options ?? []);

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
            'operator' => Operators::validate($operator),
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

    /**
     * Apply the model's global scopes (once, right before compiling).
     *
     * Scope constraints must hold for every row, so they can never be
     * bypassed by an "or" in the caller's wheres: when the caller's wheres
     * contain a top-level "or", they are wrapped in parentheses, and so are
     * the wheres each global scope adds. The result is
     *
     *     <scoped wheres (soft deletes)> and (<caller wheres>) and (<scope wheres>)...
     *
     * Binding order is preserved because every where carries its own bindings
     * and the relative order of caller and scope wheres does not change.
     */
    public function applyScopes(): static
    {
        if ($this->scopesApplied) {
            return $this;
        }

        $this->scopesApplied = true;

        $scoped = [];
        $user = [];

        foreach ($this->wheres as $where) {
            if (($where['scope'] ?? null) !== null) {
                $scoped[] = $where;
            } else {
                $user[] = $where;
            }
        }

        $this->wheres = [];

        if ($this->model !== null) {
            foreach ($this->globalScopes as $name => $scope) {
                if (isset($this->removedGlobalScopes[$name])) {
                    continue;
                }

                $before = count($this->wheres);

                if ($scope instanceof Scope) {
                    $scope->apply($this, $this->model);
                } else {
                    $scope($this);
                }

                $added = array_splice($this->wheres, $before);
                array_push($this->wheres, ...$this->groupWheresIfNeeded($added));
            }
        }

        $scopeWheres = $this->wheres;
        $hasConstraints = $scoped !== [] || $scopeWheres !== [];

        $this->wheres = array_merge(
            $scoped,
            $hasConstraints ? $this->groupWheresIfNeeded($user) : $user,
            $scopeWheres,
        );

        return $this;
    }

    /**
     * Wrap a list of wheres in one nested "(...)" group when it contains a
     * top-level "or", so it can be safely and-ed with other constraints.
     *
     * @param list<array<string, mixed>> $wheres
     *
     * @return list<array<string, mixed>>
     */
    protected function groupWheresIfNeeded(array $wheres): array
    {
        $hasOr = false;

        foreach ($wheres as $index => $where) {
            if ($index > 0 && ($where['boolean'] ?? 'and') === 'or') {
                $hasOr = true;
                break;
            }
        }

        if (!$hasOr) {
            return $wheres;
        }

        $group = new static($this->connection);
        $group->wheres = $wheres;
        $bindings = [];

        foreach ($wheres as $where) {
            if (!empty($where['bindings'])) {
                array_push($bindings, ...$where['bindings']);
            }
        }

        return [[
            'type' => 'nested',
            'query' => $group,
            'boolean' => 'and',
            'not' => false,
            'bindings' => $bindings,
        ]];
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

    public function join(string|Expression $table, string|Closure $first, ?string $operator = null, ?string $second = null, string $type = 'inner'): static
    {
        if ($first instanceof Closure) {
            $clause = new JoinClause($table instanceof Expression ? $table->value : $table, $type);
            $first($clause);
            $join = $clause->toArray();
            $join['table'] = $table;
            $this->joins[] = $join;

            return $this;
        }

        // join('posts', 'posts.user_id', 'users.id')
        if ($second === null) {
            $second = $operator;
            $operator = '=';
        }

        if ($second === null) {
            throw new \InvalidArgumentException('join() needs the column to join on.');
        }

        $this->joins[] = [
            'table' => $table,
            'type' => JoinClause::validateType($type),
            'wheres' => [[
                'first' => $first,
                'operator' => Operators::validate($operator ?? '='),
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

    public function joinWhere(string|Expression $table, string $first, string $operator, mixed $second, string $type = 'inner'): static
    {
        $this->joins[] = [
            'table' => $table,
            'type' => JoinClause::validateType($type),
            'wheres' => [[
                'first' => $first,
                'operator' => Operators::validate($operator),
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

        $table = new Expression('('.$sql.') as '.$this->getGrammar()->wrapTable($as));
        $type = JoinClause::validateType($type);

        if ($first instanceof Closure) {
            $clause = new JoinClause($as, $type);
            $first($clause);
            $join = $clause->toArray();
            $join['table'] = $table;
            $join['bindings'] = array_merge($bindings, $join['bindings']);
            $this->joins[] = $join;

            return $this;
        }

        if ($second === null && !$where) {
            $second = $operator;
            $operator = '=';
        }

        $wheres = [[
            'first' => $first,
            'operator' => Operators::validate($operator ?? '='),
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
            'operator' => Operators::validate($operator),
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
            'direction' => self::validateDirection($direction),
        ];

        return $this;
    }

    protected static function validateDirection(string $direction): string
    {
        $direction = strtolower(trim($direction));

        if ($direction !== 'asc' && $direction !== 'desc') {
            throw new \InvalidArgumentException('Order direction must be "asc" or "desc".');
        }

        return $direction;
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

    /**
     * Constrain to parents that have a number of related rows. The common
     * cases ("at least one", "none") compile to EXISTS / NOT EXISTS, which
     * stops at the first match instead of counting every related row.
     */
    public function has(string $relation, string $operator = '>=', int $count = 1, string $boolean = 'and', ?Closure $callback = null): static
    {
        $operator = Operators::validate($operator);

        if (!in_array($operator, ['>=', '>', '=', '!=', '<>', '<', '<='], true)) {
            throw new \InvalidArgumentException('Invalid has() operator ['.$operator.'].');
        }

        $query = $this->relationExistenceQuery($relation, $callback);

        $exists = ($operator === '>=' && $count === 1) || ($operator === '>' && $count === 0);
        $notExists = ($operator === '<' && $count === 1) || ($operator === '<=' && $count === 0) || ($operator === '=' && $count === 0);

        if ($exists || $notExists) {
            return $this->whereRaw(
                ($notExists ? 'not exists (' : 'exists (').$query->toSql().')',
                $query->getBindings(),
                $boolean,
            );
        }

        $query->columns = [new Expression('count(*)')];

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
        return $this->has($relation, '<', 1, $boolean, $callback);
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

        $parentTable = $this->parentReference();
        $relatedTable = $relatedModel->getTable();

        // A self-referencing relation (parent/children on one table) needs an
        // alias, otherwise "docs.id = docs.parent_id" compares a row with
        // itself instead of correlating the subquery with the outer row.
        $relatedRef = $relatedTable;

        if ($relatedTable === $parentTable) {
            $relatedRef = 'ryra_reserved_'.self::$aliasCounter++;
            $query->from($relatedTable.' as '.$relatedRef);
        }

        $query->select($relatedRef.'.'.$relatedModel->getKeyName());

        if ($callback !== null) {
            $callback($query);
        }

        // Resolve scopes, then parenthesize the relation's own wheres so an
        // "or" in the callback cannot escape the correlation added below.
        $query->applyScopes();
        $query->wheres = $query->groupWheresIfNeeded($query->wheres);

        if ($relatedRef !== $relatedTable) {
            // Scopes (soft deletes, tenant filters) are written against the
            // table name: point them at the alias.
            $query->aliasTableReferences($relatedTable, $relatedRef);
        }

        [$first, $second] = match (true) {
            $relation instanceof BelongsToMany => [
                $relation->getPivotTable().'.'.$relation->getForeignPivotKey(),
                Str::unqualify($relation->getParentKey()),
            ],
            $relation instanceof HasManyThrough => [
                $relation->getThroughTable().'.'.$relation->getFirstKey(),
                Str::unqualify($relation->getLocalKey()),
            ],
            $relation instanceof BelongsTo => [
                $relatedRef.'.'.Str::unqualify($relation->getLocalKey()),
                Str::unqualify($relation->getForeignKey()),
            ],
            default => [
                $relatedRef.'.'.Str::unqualify($relation->getForeignKey()),
                Str::unqualify($relation->getLocalKey()),
            ],
        };

        $query->whereColumn($first, '=', $parentTable.'.'.$second);

        return $query;
    }

    private static int $aliasCounter = 0;

    /**
     * The name the outer query's rows are referenced by (its alias, if any).
     */
    protected function parentReference(): string
    {
        if (is_string($this->table) && preg_match('/\s+as\s+(.+)$/i', $this->table, $match) === 1) {
            return trim($match[1]);
        }

        return $this->model?->getTable() ?? (string) $this->table;
    }

    /**
     * Rewrite "table.column" references to "alias.column" in the selected
     * columns, wheres (recursively) and joins.
     */
    protected function aliasTableReferences(string $table, string $alias): void
    {
        $prefix = $table.'.';
        $swap = static function (mixed $column) use ($prefix, $alias): mixed {
            return is_string($column) && str_starts_with($column, $prefix)
                ? $alias.'.'.substr($column, strlen($prefix))
                : $column;
        };

        $this->columns = array_map($swap, $this->columns);

        foreach ($this->wheres as $index => $where) {
            if (isset($where['column'])) {
                $where['column'] = $swap($where['column']);
            }

            if (($where['type'] ?? null) === 'column') {
                $where['first'] = $swap($where['first']);
                $where['second'] = $swap($where['second']);
            }

            if (($where['type'] ?? null) === 'nested') {
                $nested = clone $where['query'];
                $nested->aliasTableReferences($table, $alias);
                $where['query'] = $nested;
            }

            $this->wheres[$index] = $where;
        }

        foreach ($this->joins as $index => $join) {
            foreach ($join['wheres'] as $i => $clause) {
                $join['wheres'][$i]['first'] = $swap($clause['first']);

                if (!array_key_exists('value', $clause)) {
                    $join['wheres'][$i]['second'] = $swap($clause['second']);
                }
            }

            $this->joins[$index] = $join;
        }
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
        if (!class_exists($className)) {
            throw new \InvalidArgumentException('asClass() target class ['.$className.'] does not exist.');
        }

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
        $scoped = $this->scopedQuery();

        if ($scoped !== $this) {
            return $scoped->getBindings();
        }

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
        return $this->getGrammar()->compileSelect($this->scopedQuery());
    }

    /**
     * The query with its scopes applied, as a copy: toSql()/getBindings() must
     * not change the builder. Applying in place would mark the scopes as done,
     * and an orWhere() added afterwards would then escape them
     * ("deleted_at is null and a = ? or b = ?").
     */
    protected function scopedQuery(): static
    {
        if ($this->scopesApplied) {
            return $this;
        }

        $query = clone $this;
        $query->applyScopes();

        return $query;
    }

    public function runSelect(): array
    {
        return $this->getConnection()->select($this->toSql(), $this->getBindings());
    }

    public function get(array|string|null $columns = null): Collection
    {
        // The columns apply to this call only (pluck(), value(), find() must
        // not leave the builder selecting their columns).
        if ($columns !== null) {
            return (clone $this)->select($columns)->get();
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
            return (clone $this)->select($columns)->first();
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

    /**
     * Run an aggregate function over the query.
     *
     * A plain query aggregates directly. A grouped, HAVING, DISTINCT or UNION
     * query is first run as a derived table, so the aggregate covers its
     * result rows: count() of a grouped query is the number of groups, a
     * union's sum() covers every member, and so on.
     */
    public function aggregate(string $function, string|Expression $column = '*'): mixed
    {
        $function = strtolower($function);

        if (!in_array($function, ['count', 'sum', 'avg', 'min', 'max'], true)) {
            throw new \InvalidArgumentException('Unsupported aggregate function ['.$function.'].');
        }

        $query = clone $this;
        $query->applyScopes();
        $query->lock = null;
        $query->eagerLoad = [];

        $grammar = $query->getGrammar();

        if ($query->groups === [] && $query->havings === [] && !$query->distinct && $query->unions === []) {
            $query->columns = [new Expression($function.'('.($column === '*' ? '*' : $grammar->wrap($column)).') as aggregate')];
            $query->bindings['select'] = [];
            $query->orders = [];
            $query->bindings['order'] = [];
            $query->limit = null;
            $query->offset = null;

            return $this->normalizeAggregate($function, $query->asArray()->runSelect()[0]['aggregate'] ?? null);
        }

        if ($query->unions === []) {
            // Ordering and paging do not change which rows are aggregated.
            $query->orders = [];
            $query->bindings['order'] = [];
            $query->limit = null;
            $query->offset = null;
        }

        if ($query->columns === ['*'] && $query->groups !== []) {
            // "select *" with GROUP BY is rejected by PostgreSQL and strict
            // MySQL: select the group keys, plus the per-group aggregate that
            // the outer query combines (sum of sums, max of maxes, ...).
            $query->columns = $query->groups;
            $query->bindings['select'] = [];

            if ($function === 'count') {
                $column = '*';
            } elseif ($column !== '*') {
                $name = $column instanceof Expression ? 'aggregate_value' : Str::unqualify($column);
                $query->columns[] = new Expression($function.'('.$grammar->wrap($column).') as '.$grammar->wrap($name));
                $column = $name;
            }
        } elseif ($column !== '*' && $query->columns !== ['*']) {
            // count('col') on "select distinct a, b": aggregate over the rows.
            $column = $function === 'count' ? '*' : $column;
        }

        $outer = (new static($query->getConnection()))->asArray()->fromSub($query, 'aggregate_table');
        $target = $column === '*' ? '*' : $grammar->wrap($column instanceof Expression ? $column : Str::unqualify($column));
        $outer->columns = [new Expression($function.'('.$target.') as aggregate')];

        return $this->normalizeAggregate($function, $outer->runSelect()[0]['aggregate'] ?? null);
    }

    protected function normalizeAggregate(string $function, mixed $value): mixed
    {
        if ($function === 'count') {
            return (int) $value;
        }

        if ($value === null || is_int($value) || is_float($value) || !is_numeric($value)) {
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
        $query = clone $this;
        $query->applyScopes();
        $query->lock = null;

        if ($query->unions !== []) {
            // Keep the union intact and ask whether it yields any row.
            $outer = (new static($query->getConnection()))->asArray()->fromSub($query, 'exists_table');
            $outer->columns = [new Expression('1 as found')];

            return $outer->limit(1)->runSelect() !== [];
        }

        $query->columns = [new Expression('1 as found')];
        $query->bindings['select'] = [];
        $query->distinct = false;
        $query->orders = [];
        $query->bindings['order'] = [];
        $query->limit = 1;

        return $query->runSelect() !== [];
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

    /**
     * Insert one row (associative array) or many rows (list of arrays).
     */
    public function insert(array $values): bool
    {
        $rows = $this->normalizeRows($values);

        if ($rows === []) {
            return true;
        }

        [$sql, $bindings] = $this->getGrammar()->compileInsert($this, $rows);
        $this->getConnection()->affectingStatement($sql, $bindings);

        return true;
    }

    /**
     * Rows of a multi-row insert must share one column list. Rows with
     * different keys are aligned on the union of all keys (missing cells
     * become NULL) instead of silently dropping the extra columns.
     *
     * @return list<array<string, mixed>>
     */
    protected function normalizeRows(array $values): array
    {
        if ($values === []) {
            return [];
        }

        if (!array_is_list($values) || !is_array($values[0] ?? null)) {
            $values = [$values];
        }

        $columns = [];
        $uniform = true;
        $first = array_keys($values[0]);

        foreach ($values as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('Every inserted row must be an array of column => value.');
            }

            if ($uniform && array_keys($row) !== $first) {
                $uniform = false;
            }

            foreach ($row as $column => $_) {
                $columns[$column] = true;
            }
        }

        if ($uniform) {
            return $values;
        }

        $template = array_fill_keys(array_keys($columns), null);
        $rows = [];

        foreach ($values as $row) {
            $rows[] = array_replace($template, $row);
        }

        return $rows;
    }

    /**
     * Insert, skipping rows that violate a unique constraint. Returns the
     * number of rows actually inserted.
     */
    public function insertOrIgnore(array $values): int
    {
        $rows = $this->normalizeRows($values);

        if ($rows === []) {
            return 0;
        }

        [$sql, $bindings] = $this->getGrammar()->compileInsertOrIgnore($this, $rows);

        return $this->getConnection()->affectingStatement($sql, $bindings);
    }

    public function insertUsing(array $columns, Builder|Closure $query): int
    {
        $sub = $this->resolveSubQuery($query);
        $sql = $this->getGrammar()->compileInsertUsing($this, $columns, $sub->toSql());

        return $this->getConnection()->affectingStatement($sql, $sub->getBindings());
    }

    public function insertOrIgnoreUsing(array $columns, Builder|Closure $query): int
    {
        $sub = $this->resolveSubQuery($query);
        $sql = $this->getGrammar()->compileInsertOrIgnoreUsing($this, $columns, $sub->toSql());

        return $this->getConnection()->affectingStatement($sql, $sub->getBindings());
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

    /**
     * Insert rows, updating the given columns of rows that conflict on
     * $uniqueBy. $update defaults to every inserted column not in $uniqueBy;
     * an empty array only inserts missing rows. Entries may also be
     * column => value or column => Expression.
     *
     * The affected-row count follows the driver: MySQL counts an updated row
     * twice, PostgreSQL and SQLite once.
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null): int
    {
        $rows = $this->normalizeRows($values);

        if ($rows === []) {
            return 0;
        }

        $uniqueBy = (array) $uniqueBy;
        $update ??= array_values(array_diff(array_keys($rows[0]), $uniqueBy));

        [$sql, $bindings] = $this->getGrammar()->compileUpsert($this, $rows, $uniqueBy, $update);

        return $this->getConnection()->affectingStatement($sql, $bindings);
    }

    /**
     * Insert a row and return its auto-generated key. $sequence names the
     * key column (PostgreSQL "returning" column; defaults to "id"), as in
     * Laravel.
     */
    public function insertGetId(array $values, ?string $sequence = null): mixed
    {
        $grammar = $this->getGrammar();
        $connection = $this->getConnection();

        [$sql, $bindings] = $grammar->compileInsertGetId($this, $values, $sequence);

        if ($grammar->returnsInsertedId()) {
            $row = $connection->selectOne($sql, $bindings);
            $id = $row === null ? null : reset($row);
        } else {
            $connection->affectingStatement($sql, $bindings);
            $id = $connection->lastInsertId();
        }

        if ($id === '' || $id === null || $id === false) {
            return null;
        }

        return is_string($id) && ctype_digit($id) ? (int) $id : $id;
    }

    /**
     * Update matching rows. Joins, orderBy() and limit() are honored on every
     * driver (PostgreSQL and SQLite through a row-id subquery).
     */
    public function update(array $values): int
    {
        if ($values === []) {
            return 0;
        }

        $query = clone $this;
        $query->applyScopes();

        [$sql, $bindings] = $query->getGrammar()->compileUpdate($query, $values);

        return $query->getConnection()->affectingStatement($sql, $bindings);
    }

    /**
     * Delete matching rows; a given $id restricts the delete to that primary
     * key (like Laravel). On a soft-deleting model this sets the deleted-at
     * column instead; use forceDelete() to remove the rows.
     */
    public function delete(mixed $id = null): int
    {
        if ($id !== null) {
            $this->where($this->qualifyColumn($this->model?->getKeyName() ?? 'id'), '=', $id);
        }

        if ($this->model !== null && $this->model::metadata()->softDeletes && !$this->forceDeleting) {
            return $this->softDeleteRows();
        }

        $query = clone $this;
        $query->applyScopes();

        [$sql, $bindings] = $query->getGrammar()->compileDelete($query);

        return $query->getConnection()->affectingStatement($sql, $bindings);
    }

    /**
     * Permanently delete matching rows, even for soft-deleting models.
     */
    public function forceDelete(mixed $id = null): int
    {
        $query = clone $this;
        $query->forceDeleting = true;

        return $query->delete($id);
    }

    protected function softDeleteRows(): int
    {
        $meta = $this->model::metadata();
        $now = $this->model->freshTimestampString();
        $values = [$meta->deletedAt => $now];

        if ($meta->timestamps) {
            $values[$meta->updatedAt] = $now;
        }

        return $this->update($values);
    }

    /**
     * Qualify a column with the query's table (or its alias).
     */
    public function qualifyColumn(string $column): string
    {
        if (str_contains($column, '.') || !is_string($this->table)) {
            return $column;
        }

        $parts = preg_split('/\s+as\s+/i', $this->table);

        return trim((string) ($parts[1] ?? $parts[0])).'.'.$column;
    }

    public function increment(string $column, int|float $amount = 1, array $extra = []): int
    {
        return $this->incrementEach([$column => $amount], $extra);
    }

    public function decrement(string $column, int|float $amount = 1, array $extra = []): int
    {
        return $this->decrementEach([$column => $amount], $extra);
    }

    public function incrementEach(array $columns, array $extra = []): int
    {
        return $this->update(array_merge($extra, $this->stepExpressions($columns, '+')));
    }

    public function decrementEach(array $columns, array $extra = []): int
    {
        return $this->update(array_merge($extra, $this->stepExpressions($columns, '-')));
    }

    /**
     * "column = column +/- amount" expressions. The amount is validated as a
     * number and inlined (it is not user SQL), keeping the column's type.
     *
     * @param array<string, int|float> $columns
     *
     * @return array<string, Expression>
     */
    protected function stepExpressions(array $columns, string $sign): array
    {
        $grammar = $this->getGrammar();
        $updates = [];

        foreach ($columns as $column => $amount) {
            if (!is_int($amount) && !is_float($amount)) {
                throw new \InvalidArgumentException('Non-numeric value passed to increment/decrement for ['.$column.'].');
            }

            if (is_float($amount) && !is_finite($amount)) {
                throw new \InvalidArgumentException('Increment/decrement amount must be finite.');
            }

            $literal = is_int($amount) ? (string) $amount : $this->floatLiteral($amount);
            $updates[$column] = new Expression($grammar->wrap($column).' '.$sign.' '.$literal);
        }

        return $updates;
    }

    protected function floatLiteral(float $value): string
    {
        $literal = var_export($value, true);

        return str_contains($literal, '.') || str_contains($literal, 'E') ? $literal : $literal.'.0';
    }

    public function deleteById(mixed $id): int
    {
        $key = $this->qualifyColumn($this->model?->getKeyName() ?? 'id');

        if (is_array($id)) {
            return $this->whereIn($key, $id)->delete();
        }

        return $this->where($key, '=', $id)->delete();
    }

    /**
     * Remove every row and reset the auto-increment counter.
     */
    public function truncate(): void
    {
        $connection = $this->getConnection();

        foreach ($this->getGrammar()->compileTruncate($this) as $sql => $bindings) {
            $connection->statement($sql, $bindings);
        }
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
        $page = max(1, $page ?? 1);
        $perPage = max(1, $perPage);
        $total = $this->count();
        $items = $total === 0 ? new Collection() : $this->forPage($page, $perPage)->get();

        return new Paginator($items, $total, $perPage, $page);
    }

    /**
     * Keyset ("cursor") pagination: "where (a, b) > (last a, last b) order by
     * a, b limit n+1". No COUNT(*) and no OFFSET, so every page costs the same
     * however deep it is. The ordering must be unique (end it with the key).
     *
     * $cursor is the encoded cursor (from next_cursor / prev_cursor); when
     * null it is read from the request's ?{$cursorName}=. $column is the
     * ordering used when the query has none (default: the model key or "id").
     */
    public function cursorPaginate(int $perPage = 15, string $cursorName = 'cursor', Cursor|string|null $cursor = null, ?string $column = null): CursorPaginator
    {
        $perPage = max(1, $perPage);

        if ($cursor === null) {
            $cursor = self::cursorFromRequest($cursorName);
        }

        if (is_string($cursor)) {
            $cursor = Cursor::fromEncoded($cursor);
        }

        $query = clone $this;

        if ($query->orders === []) {
            $query->orderBy($column ?? ($query->model !== null ? $query->qualifyColumn($query->model->getKeyName()) : 'id'));
        }

        $orders = [];

        foreach ($query->orders as $order) {
            if (($order['type'] ?? 'basic') === 'raw' || !is_string($order['column'] ?? null)) {
                throw new \RuntimeException('cursorPaginate() only supports orderBy() on columns, not raw orderings.');
            }

            $orders[] = ['column' => $order['column'], 'alias' => Str::unqualify($order['column']), 'direction' => $order['direction']];
        }

        $backwards = $cursor !== null && $cursor->pointsToPreviousItems();

        if ($cursor !== null) {
            $parameters = $cursor->parameters();

            foreach ($orders as $order) {
                if (!array_key_exists($order['alias'], $parameters)) {
                    throw new \InvalidArgumentException('The cursor does not match the query ordering.');
                }

                // NULL breaks keyset comparison ("col > NULL" is never true):
                // the page would silently come back empty.
                if ($parameters[$order['alias']] === null) {
                    throw new \InvalidArgumentException(
                        'Cursor pagination cannot continue from a NULL value in ['.$order['column'].']; '
                        .'order by non-null columns (append the primary key) instead.'
                    );
                }
            }

            $query->where(function (Builder $where) use ($orders, $parameters, $backwards): void {
                self::addKeysetCondition($where, $orders, $parameters, $backwards, 0);
            });
        }

        if ($backwards) {
            // Read the previous page backwards; the paginator flips it back.
            foreach ($query->orders as $index => $order) {
                $query->orders[$index]['direction'] = $order['direction'] === 'asc' ? 'desc' : 'asc';
            }
        }

        $items = $query->limit($perPage + 1)->get();

        return new CursorPaginator($items, $perPage, array_column($orders, 'alias'), $cursor, $cursorName);
    }

    /**
     * (c1 > ? or (c1 = ? and (c2 > ? or (c2 = ? and (...)))))
     *
     * @param list<array{column: string, alias: string, direction: string}> $orders
     * @param array<string, mixed> $parameters
     */
    private static function addKeysetCondition(Builder $query, array $orders, array $parameters, bool $backwards, int $index): void
    {
        $order = $orders[$index];
        $value = $parameters[$order['alias']];
        $ascending = ($order['direction'] === 'asc') !== $backwards;

        $query->where($order['column'], $ascending ? '>' : '<', $value);

        if (isset($orders[$index + 1])) {
            $query->orWhere(function (Builder $tie) use ($orders, $parameters, $backwards, $index, $order, $value): void {
                $tie->where($order['column'], '=', $value)
                    ->where(function (Builder $next) use ($orders, $parameters, $backwards, $index): void {
                        self::addKeysetCondition($next, $orders, $parameters, $backwards, $index + 1);
                    });
            });
        }
    }

    private static function cursorFromRequest(string $cursorName): ?string
    {
        if (!\Ryra\Core\App::hasService('request')) {
            return null;
        }

        try {
            $value = \Ryra\Core\App::service('request')->query($cursorName);
        } catch (\Throwable) {
            return null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Offset-based chunking needs a deterministic order, otherwise rows can be
     * skipped or repeated between pages. Model queries fall back to the
     * primary key (like Laravel); plain table queries must specify one.
     */
    protected function enforceOrderBy(): void
    {
        if ($this->orders !== []) {
            return;
        }

        if ($this->model !== null) {
            $this->orderBy($this->qualifyColumn($this->model->getKeyName()));

            return;
        }

        throw new \RuntimeException('You must specify an orderBy clause when using this function.');
    }

    /**
     * Process the query in pages of $count rows (LIMIT/OFFSET). The
     * callback's results must not change which rows match the query; use
     * chunkById() when the callback updates or deletes them.
     */
    public function chunk(int $count, callable $callback): bool
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('The chunk size must be at least 1.');
        }

        $base = clone $this;
        $base->enforceOrderBy();

        // Honor an existing limit/offset: chunk only inside that window.
        $skip = $base->offset ?? 0;
        $remaining = $base->limit;
        $page = 1;

        do {
            $size = $remaining === null ? $count : min($count, $remaining);

            if ($size <= 0) {
                break;
            }

            $query = clone $base;
            $results = $query->offset($skip + ($page - 1) * $count)->limit($size)->get();
            $fetched = $results->count();

            if ($fetched === 0) {
                break;
            }

            if ($remaining !== null) {
                $remaining -= $fetched;
            }

            if ($callback($results, $page) === false) {
                return false;
            }

            $page++;
        } while ($fetched === $size);

        return true;
    }

    /**
     * Keyset ("seek") chunking: each page is "where column > last seen value
     * order by column limit n", so it stays O(n) per page on an index and is
     * safe when the callback modifies the rows.
     *
     * Other orderings are dropped (the key order is required), and the
     * query's own wheres are parenthesized so an "or" cannot escape the key
     * condition.
     */
    public function orderedChunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null, bool $descending = false): bool
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('The chunk size must be at least 1.');
        }

        $page = 1;

        foreach ($this->keysetPages($count, $column, $alias, $descending) as $results) {
            if ($callback($results, $page) === false) {
                return false;
            }

            $page++;
        }

        return true;
    }

    public function chunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        return $this->orderedChunkById($count, $callback, $column, $alias);
    }

    public function chunkByIdDesc(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        return $this->orderedChunkById($count, $callback, $column, $alias, true);
    }

    /**
     * @return \Generator<int, Collection>
     */
    protected function keysetPages(int $count, ?string $column, ?string $alias, bool $descending): \Generator
    {
        $column ??= $this->model !== null ? $this->qualifyColumn($this->model->getKeyName()) : 'id';
        $alias ??= Str::unqualify($column);

        $base = clone $this;
        $base->applyScopes();
        $base->wheres = $base->groupWheresIfNeeded($base->wheres);
        $base->orders = [];
        $base->bindings['order'] = [];
        $base->offset = null;

        $lastId = null;

        do {
            $query = clone $base;

            if ($lastId !== null) {
                $query->where($column, $descending ? '<' : '>', $lastId);
            }

            $results = $query->orderBy($column, $descending ? 'desc' : 'asc')->limit($count)->get();
            $fetched = $results->count();

            if ($fetched === 0) {
                return;
            }

            yield $results;

            $lastId = $this->resultAttribute($results->last(), $alias);

            if ($lastId === null) {
                throw new \RuntimeException(
                    'The chunkById operation was aborted because the ['.$alias.'] column is not present in the query result.'
                );
            }
        } while ($fetched === $count);
    }

    protected function resultAttribute(mixed $item, string $alias): mixed
    {
        if ($item instanceof Model) {
            return $item->getAttribute($alias);
        }

        if (is_array($item)) {
            return $item[$alias] ?? null;
        }

        if (is_object($item) && isset($item->{$alias})) {
            return $item->{$alias};
        }

        return null;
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
     * Stream results, fetching $chunkSize rows per query, so memory stays
     * bounded by one chunk and eager loads run once per chunk.
     *
     * @return LazyCollection<int, Model|array>
     */
    public function lazy(int $chunkSize = 1000): LazyCollection
    {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size must be at least 1.');
        }

        return new LazyCollection(function () use ($chunkSize): \Generator {
            $query = clone $this;
            $query->enforceOrderBy();
            $page = 1;

            do {
                $results = (clone $query)->forPage($page++, $chunkSize)->get();

                foreach ($results as $item) {
                    yield $item;
                }
            } while ($results->count() === $chunkSize);
        });
    }

    /**
     * @return LazyCollection<int, Model|array>
     */
    public function lazyById(int $chunkSize = 1000, ?string $column = null, ?string $alias = null): LazyCollection
    {
        return $this->lazyByKey($chunkSize, $column, $alias, false);
    }

    /**
     * @return LazyCollection<int, Model|array>
     */
    public function lazyByIdDesc(int $chunkSize = 1000, ?string $column = null, ?string $alias = null): LazyCollection
    {
        return $this->lazyByKey($chunkSize, $column, $alias, true);
    }

    /**
     * @return LazyCollection<int, Model|array>
     */
    protected function lazyByKey(int $chunkSize, ?string $column, ?string $alias, bool $descending): LazyCollection
    {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size must be at least 1.');
        }

        return new LazyCollection(function () use ($chunkSize, $column, $alias, $descending): \Generator {
            foreach ($this->keysetPages($chunkSize, $column, $alias, $descending) as $results) {
                foreach ($results as $item) {
                    yield $item;
                }
            }
        });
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
        $results = [];

        $this->chunk($count, static function ($items) use (&$results, $callback): void {
            foreach ($items as $item) {
                $results[] = $callback($item);
            }
        });

        return new Collection($results);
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
                default => property_exists($clone, $property)
                    ? (new \ReflectionProperty($clone, $property))->getDefaultValue()
                    : throw new \InvalidArgumentException('Unknown query builder property ['.$property.'].'),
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

        $reflection = new \ReflectionClass($className);
        $columns = [];

        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || isset($relationProperties[$property->getName()])) {
                continue;
            }

            // Array / object properties hold relations, never a column value:
            // selecting them would fail on MySQL/PostgreSQL ("unknown column")
            // and silently select the string literal on SQLite.
            if (!self::holdsScalar($property->getType())) {
                continue;
            }

            $columns[] = $property->getName();
        }

        return $cache[$cacheKey] = $columns;
    }

    private static function holdsScalar(?\ReflectionType $type): bool
    {
        if ($type === null) {
            return true;
        }

        $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];

        foreach ($types as $named) {
            if ($named instanceof \ReflectionNamedType && in_array($named->getName(), ['int', 'float', 'string', 'bool', 'mixed'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<object> $objects
     */
    protected function loadDtoRelations(array $objects): void
    {
        $relations = $this->eagerLoad !== [] ? $this->eagerLoad : array_keys($this->dtoRelations);

        if ($relations === []) {
            return;
        }

        if ($this->model === null) {
            throw new \RuntimeException('asClass() relations require a model query, not DB::table().');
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
