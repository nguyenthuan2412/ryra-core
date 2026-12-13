<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Query;

use Closure;
use PDO;
use Ryra\Core\Database\Collection;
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
    public ?string $table = null;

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
    public array $bindings = ['select' => [], 'group' => [], 'order' => []];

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

    public function from(string $table, ?string $alias = null): static
    {
        $this->table = $alias !== null ? $table.' as '.$alias : $table;

        return $this;
    }

    public function select(array|string|Expression ...$columns): static
    {
        $columns = $this->flatten($columns);
        $this->columns = $columns === [] ? ['*'] : $columns;

        return $this;
    }

    public function addSelect(string|Expression ...$columns): static
    {
        if ($this->columns === ['*']) {
            $this->columns = [];
        }

        foreach ($columns as $column) {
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

    public function distinct(): static
    {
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

    public function whereIn(string $column, array $values, string $boolean = 'and', bool $not = false): static
    {
        $values = array_values($values);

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

    public function whereNotIn(string $column, array $values, string $boolean = 'and'): static
    {
        return $this->whereIn($column, $values, $boolean, true);
    }

    public function orWhereIn(string $column, array $values): static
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

    public function whereColumn(string $first, string $operator, string $second, string $boolean = 'and'): static
    {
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

        $this->wheres[] = [
            'type' => 'nested',
            'query' => $query,
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => $query->getWhereBindings(),
        ];

        return $this;
    }

    public function whereExists(Closure $callback, string $boolean = 'and', bool $not = false): static
    {
        $query = new static($this->connection);
        $callback($query);

        $this->wheres[] = [
            'type' => 'exists',
            'query' => $query,
            'boolean' => $boolean,
            'not' => $not,
            'bindings' => $query->getBindings(),
        ];

        return $this;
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

    public function has(string $relation, string $operator = '>=', int $count = 1): static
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
        );
    }

    public function doesntHave(string $relation, ?Closure $callback = null): static
    {
        $query = $this->relationExistenceQuery($relation, $callback);
        $query->columns = [];
        $query->selectRaw('count(*)');

        return $this->whereRaw('('.$query->toSql().') = 0', $query->getBindings());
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
            $this->getJoinBindings(),
            $this->getWhereBindings(),
            $this->bindings['group'],
            $this->getHavingBindings(),
            $this->bindings['order'],
        );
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

    public function find(mixed $id, array|string|null $columns = null): mixed
    {
        if (is_array($id)) {
            return $this->findMany($id, $columns);
        }

        $key = $this->model?->getKeyName() ?? 'id';

        return $this->where($key, '=', $id)->first($columns);
    }

    public function findMany(array $ids, array|string|null $columns = null): Collection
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

    public function pluck(string $column, ?string $key = null): array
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

        return $out;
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

        return is_numeric($value) ? (float) $value : $value;
    }

    public function count(string $column = '*'): int
    {
        return (int) $this->aggregate('count', $column);
    }

    public function sum(string $column): float|int|null
    {
        return $this->aggregate('sum', $column);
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
        $clone->columns = ['1'];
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

    /* ---------------------------------------------------------------------
     * Write operations
     * ------------------------------------------------------------------ */

    public function insert(array $values): bool
    {
        if ($values === []) {
            return true;
        }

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

        $sql = 'insert into '.$grammar->wrapTable((string) $this->table)
            .' ('.$grammar->columnize($columns).') values '.implode(', ', $rows);

        $this->getConnection()->affectingStatement($sql, $bindings);

        return true;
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

        $table = $grammar->wrapTable((string) $this->table);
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

        $sql = 'update '.$grammar->wrapTable((string) $this->table)
            .' set '.implode(', ', $sets)
            .$grammar->compileWheres($this->wheres);

        $bindings = array_merge($bindings, $this->getWhereBindings());

        return $this->getConnection()->affectingStatement($sql, $bindings);
    }

    public function delete(): int
    {
        $this->applyScopes();

        $grammar = $this->getGrammar();
        $sql = 'delete from '.$grammar->wrapTable((string) $this->table)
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
     * @return \Generator<int, Model|array>
     */
    public function cursor(): \Generator
    {
        $statement = $this->getConnection()->run($this->toSql(), $this->getBindings(), true);

        try {
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                yield $this->model !== null ? $this->model->newFromBuilder($row) : $row;
            }
        } finally {
            $statement->closeCursor();
        }
    }

    /**
     * @return \Generator<int, Model|array>
     */
    public function lazy(): \Generator
    {
        yield from $this->cursor();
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
