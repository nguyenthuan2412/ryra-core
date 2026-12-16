<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Query;

use Closure;
use InvalidArgumentException;
use Ryra\Core\Collection\Collection as BaseCollection;
use Ryra\Core\Collection\LazyCollection;
use Ryra\Core\Database\Paginator;
use Ryra\Core\MongoDB\Collection;
use Ryra\Core\MongoDB\Connection;
use Ryra\Core\MongoDB\Exceptions\ModelNotFoundException;
use Ryra\Core\MongoDB\Model\Model;
use Ryra\Core\MongoDB\Schema\Schema as SchemaHelper;
use Ryra\Core\MongoDB\Support\Bson;
use Ryra\Core\MongoDB\Validation\ValidationException;
use Ryra\Core\MongoDB\Validation\Validator;
use Traversable;

/**
 * MongoDB fluent query builder with optional model/schema integration.
 *
 * Query filter values are cast through the model schema before hitting the
 * driver (Mongoose-like query casting). Writes validate against the schema
 * before every insert/update and throw ValidationException on failure.
 */
class Builder
{
    /** @var list<array{boolean: 'and'|'or', filter: array<string|int, mixed>}> */
    protected array $conditions = [];

    /** @var array<string, int> */
    protected array $projection = [];

    /** @var array<string, int> */
    protected array $sorts = [];

    protected ?int $limit = null;

    protected ?int $skip = null;

    /** @var array<string, mixed> */
    protected array $options = [];

    protected ?string $collectionName;

    public function __construct(
        protected Connection $connection,
        ?string $collection = null,
        protected ?Model $model = null,
    ) {
        if ($collection === null && $model !== null) {
            $collection = $model::getCollectionName();
        }

        $this->collectionName = $collection;
    }

    public function getCollectionName(): string
    {
        if ($this->collectionName === null || $this->collectionName === '') {
            throw new InvalidArgumentException('MongoDB collection name is not set.');
        }

        return $this->collectionName;
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    public function getModel(): ?Model
    {
        return $this->model;
    }

    protected function getMetadata(): ?\Ryra\Core\MongoDB\Metadata\Metadata
    {
        return $this->model !== null ? $this->model::metadata() : null;
    }

    protected function newNested(): static
    {
        return new static($this->connection, $this->collectionName, $this->model);
    }

    /* ---------------------------------------------------------------------
     * Where clauses
     * ------------------------------------------------------------------ */

    public function where(string|array|Closure $field, mixed $operator = null, mixed $value = null): static
    {
        return $this->addWhere('and', $field, $operator, $value, func_num_args());
    }

    public function orWhere(string|array|Closure $field, mixed $operator = null, mixed $value = null): static
    {
        return $this->addWhere('or', $field, $operator, $value, func_num_args());
    }

    protected function addWhere(
        string $boolean,
        string|array|Closure $field,
        mixed $operator,
        mixed $value,
        int $argc,
    ): static {
        if ($field instanceof Closure) {
            $nested = $this->newNested();
            $field($nested);
            $filter = $nested->getRawFilter();

            if ($filter !== []) {
                $this->addCondition($boolean, $filter);
            }

            return $this;
        }

        if (is_array($field)) {
            if ($field !== []) {
                $this->addCondition($boolean, $field);
            }

            return $this;
        }

        if ($argc <= 2) {
            $this->addFieldCondition($boolean, $field, $operator);

            return $this;
        }

        $this->addFieldCondition($boolean, $field, $this->buildOperatorCondition($operator, $value));

        return $this;
    }

    protected function buildOperatorCondition(mixed $operator, mixed $value): mixed
    {
        if (!is_string($operator)) {
            throw new InvalidArgumentException('MongoDB query operator must be a string.');
        }

        $key = strtolower(trim($operator));

        return match ($key) {
            '=', '==', 'eq' => $value,
            '!=', '<>', 'ne', 'not equal' => ['$ne' => $value],
            '>', 'gt' => ['$gt' => $value],
            '>=', 'gte' => ['$gte' => $value],
            '<', 'lt' => ['$lt' => $value],
            '<=', 'lte' => ['$lte' => $value],
            'in' => ['$in' => $this->toList($value)],
            'not in', 'not_in', 'nin' => ['$nin' => $this->toList($value)],
            'like' => $this->likeCondition((string) $value, false, false),
            'not like', 'not_like' => $this->likeCondition((string) $value, false, true),
            'regex' => ['$regex' => $value],
            'exists' => ['$exists' => (bool) $value],
            'all' => ['$all' => $this->toList($value)],
            'size' => ['$size' => (int) $value],
            'elem match', 'elem_match', 'elemmatch' => ['$elemMatch' => $value],
            'not' => ['$not' => $value],
            'type' => ['$type' => $value],
            'mod' => ['$mod' => $value],
            default => str_starts_with($operator, '$')
                ? [$operator => $value]
                : throw new InvalidArgumentException("Unsupported MongoDB query operator [{$operator}]."),
        };
    }

    protected function addFieldCondition(string $boolean, string $field, mixed $condition): static
    {
        $this->addCondition($boolean, [$field => $condition]);

        return $this;
    }

    /**
     * @param array<string|int, mixed> $filter
     */
    protected function addCondition(string $boolean, array $filter): void
    {
        if ($filter === []) {
            return;
        }

        $this->conditions[] = [
            'boolean' => $boolean === 'or' ? 'or' : 'and',
            'filter' => $filter,
        ];
    }

    public function whereIn(string $field, array|Traversable $values): static
    {
        $list = $this->toList($values);
        $this->addFieldCondition('and', $field, $list === [] ? ['$in' => []] : ['$in' => $list]);

        return $this;
    }

    public function orWhereIn(string $field, array|Traversable $values): static
    {
        $list = $this->toList($values);
        $this->addFieldCondition('or', $field, ['$in' => $list]);

        return $this;
    }

    public function whereNotIn(string $field, array|Traversable $values): static
    {
        $list = $this->toList($values);
        $this->addFieldCondition('and', $field, ['$nin' => $list]);

        return $this;
    }

    public function orWhereNotIn(string $field, array|Traversable $values): static
    {
        $list = $this->toList($values);
        $this->addFieldCondition('or', $field, ['$nin' => $list]);

        return $this;
    }

    public function whereNull(string $field): static
    {
        $this->addFieldCondition('and', $field, ['$eq' => null]);

        return $this;
    }

    public function orWhereNull(string $field): static
    {
        $this->addFieldCondition('or', $field, ['$eq' => null]);

        return $this;
    }

    public function whereNotNull(string $field): static
    {
        $this->addFieldCondition('and', $field, ['$ne' => null]);

        return $this;
    }

    public function orWhereNotNull(string $field): static
    {
        $this->addFieldCondition('or', $field, ['$ne' => null]);

        return $this;
    }

    /**
     * @param array{0: mixed, 1: mixed} $values
     */
    public function whereBetween(string $field, array $values): static
    {
        $this->addFieldCondition('and', $field, [
            '$gte' => $values[0] ?? null,
            '$lte' => $values[1] ?? null,
        ]);

        return $this;
    }

    /**
     * @param array{0: mixed, 1: mixed} $values
     */
    public function orWhereBetween(string $field, array $values): static
    {
        $this->addFieldCondition('or', $field, [
            '$gte' => $values[0] ?? null,
            '$lte' => $values[1] ?? null,
        ]);

        return $this;
    }

    /**
     * @param array{0: mixed, 1: mixed} $values
     */
    public function whereNotBetween(string $field, array $values): static
    {
        $this->addCondition('and', [
            '$or' => [
                [$field => ['$lt' => $values[0] ?? null]],
                [$field => ['$gt' => $values[1] ?? null]],
            ],
        ]);

        return $this;
    }

    /**
     * @param array{0: mixed, 1: mixed} $values
     */
    public function orWhereNotBetween(string $field, array $values): static
    {
        $this->addCondition('or', [
            '$or' => [
                [$field => ['$lt' => $values[0] ?? null]],
                [$field => ['$gt' => $values[1] ?? null]],
            ],
        ]);

        return $this;
    }

    public function whereExists(string $field, bool $exists = true): static
    {
        $this->addFieldCondition('and', $field, ['$exists' => $exists]);

        return $this;
    }

    public function orWhereExists(string $field, bool $exists = true): static
    {
        $this->addFieldCondition('or', $field, ['$exists' => $exists]);

        return $this;
    }

    public function whereLike(string $field, string $value, bool $caseSensitive = false): static
    {
        $this->addFieldCondition('and', $field, $this->likeCondition($value, $caseSensitive, false));

        return $this;
    }

    public function orWhereLike(string $field, string $value, bool $caseSensitive = false): static
    {
        $this->addFieldCondition('or', $field, $this->likeCondition($value, $caseSensitive, false));

        return $this;
    }

    public function whereNotLike(string $field, string $value, bool $caseSensitive = false): static
    {
        $this->addFieldCondition('and', $field, $this->likeCondition($value, $caseSensitive, true));

        return $this;
    }

    public function orWhereNotLike(string $field, string $value, bool $caseSensitive = false): static
    {
        $this->addFieldCondition('or', $field, $this->likeCondition($value, $caseSensitive, true));

        return $this;
    }

    public function whereRegex(string $field, string $pattern, string $options = '', bool $not = false): static
    {
        $condition = ['$regex' => $pattern];

        if ($options !== '') {
            $condition['$options'] = $options;
        }

        $this->addFieldCondition('and', $field, $not ? ['$not' => $condition] : $condition);

        return $this;
    }

    /**
     * @param list<mixed>|Traversable<mixed> $values
     */
    public function whereAll(string $field, array|Traversable $values): static
    {
        $this->addFieldCondition('and', $field, ['$all' => $this->toList($values)]);

        return $this;
    }

    public function whereSize(string $field, int $size): static
    {
        $this->addFieldCondition('and', $field, ['$size' => $size]);

        return $this;
    }

    public function whereElemMatch(string $field, array|Closure $value): static
    {
        if ($value instanceof Closure) {
            $nested = $this->newNested();
            $value($nested);
            $value = $nested->getRawFilter();
        }

        $this->addFieldCondition('and', $field, ['$elemMatch' => $value]);

        return $this;
    }

    /**
     * @param array<string|int, mixed>|object $filter
     */
    public function whereRaw(array|object $filter): static
    {
        $this->addCondition('and', (array) Bson::toArray($filter));

        return $this;
    }

    /**
     * @param array<string|int, mixed>|object $filter
     */
    public function orWhereRaw(array|object $filter): static
    {
        $this->addCondition('or', (array) Bson::toArray($filter));

        return $this;
    }

    protected function likeCondition(string $value, bool $caseSensitive, bool $not): array
    {
        $pattern = preg_quote($value, '/');
        $pattern = str_replace(['%', '_'], ['.*', '.'], $pattern);
        $condition = ['$regex' => '^'.$pattern.'$'];

        if (!$caseSensitive) {
            $condition['$options'] = 'i';
        }

        return $not ? ['$not' => $condition] : $condition;
    }

    /* ---------------------------------------------------------------------
     * Projection / sorting / options
     * ------------------------------------------------------------------ */

    /**
     * @param array<int, string|array<string, int>>|string ...$fields
     */
    public function select(array|string ...$fields): static
    {
        $this->projection = [];

        return $this->addSelect(...$fields);
    }

    /**
     * @param array<int, string|array<string, int>>|string ...$fields
     */
    public function addSelect(array|string ...$fields): static
    {
        foreach ($fields as $field) {
            if (is_array($field)) {
                foreach ($field as $key => $value) {
                    if (is_int($key)) {
                        $this->addProjectionField((string) $value);
                    } else {
                        $this->projection[$key] = (int) $value;
                    }
                }
            } else {
                $this->addProjectionField($field);
            }
        }

        return $this;
    }

    protected function addProjectionField(string $field): void
    {
        if (str_starts_with($field, '-')) {
            $this->projection[substr($field, 1)] = 0;

            return;
        }

        $this->projection[$field] = 1;
    }

    /**
     * @param array<string, int> $projection
     */
    public function project(array $projection): static
    {
        $this->projection = $projection;

        return $this;
    }

    public function exclude(string|array ...$fields): static
    {
        foreach ($fields as $field) {
            $items = is_array($field) ? $field : [$field];

            foreach ($items as $item) {
                $this->projection[(string) $item] = 0;
            }
        }

        return $this;
    }

    public function orderBy(string|array $field, string|int $direction = 'asc'): static
    {
        if (is_array($field)) {
            foreach ($field as $column => $dir) {
                $this->orderBy((string) $column, $dir);
            }

            return $this;
        }

        $this->sorts[$field] = $this->normalizeDirection($direction);

        return $this;
    }

    public function orderByDesc(string $field): static
    {
        return $this->orderBy($field, 'desc');
    }

    public function latest(string $column = 'created_at'): static
    {
        return $this->orderBy($column, 'desc');
    }

    public function oldest(string $column = 'created_at'): static
    {
        return $this->orderBy($column, 'asc');
    }

    protected function normalizeDirection(string|int $direction): int
    {
        if (is_int($direction)) {
            return $direction < 0 ? -1 : 1;
        }

        return strtolower($direction) === 'desc' ? -1 : 1;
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

    public function skip(int $value): static
    {
        $this->skip = max(0, $value);

        return $this;
    }

    public function offset(int $value): static
    {
        return $this->skip($value);
    }

    public function forPage(int $page, int $perPage = 15): static
    {
        $page = max(1, $page);

        return $this->skip(($page - 1) * $perPage)->limit($perPage);
    }

    public function option(string $key, mixed $value): static
    {
        $this->options[$key] = $value;

        return $this;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function options(array $options): static
    {
        $this->options = array_merge($this->options, $options);

        return $this;
    }

    public function hint(array|string $index): static
    {
        return $this->option('hint', $index);
    }

    public function collation(array $collation): static
    {
        return $this->option('collation', $collation);
    }

    /* ---------------------------------------------------------------------
     * Filter compilation
     * ------------------------------------------------------------------ */

    /**
     * @return array<string|int, mixed>
     */
    public function getRawFilter(): array
    {
        if ($this->conditions === []) {
            return [];
        }

        $branches = [];
        $currentAnd = [];

        foreach ($this->conditions as $condition) {
            if ($condition['boolean'] === 'or') {
                if ($currentAnd !== []) {
                    $branches[] = $this->mergeAndFilters($currentAnd);
                    $currentAnd = [];
                }

                $currentAnd[] = $condition['filter'];
                continue;
            }

            $currentAnd[] = $condition['filter'];
        }

        if ($currentAnd !== []) {
            $branches[] = $this->mergeAndFilters($currentAnd);
        }

        if ($branches === []) {
            return [];
        }

        return count($branches) === 1 ? $branches[0] : ['$or' => $branches];
    }

    /**
     * Cast query values through the model schema.
     *
     * @return array<string|int, mixed>
     */
    public function getFilter(): array
    {
        return Validator::castFilter($this->getRawFilter(), $this->getMetadata());
    }

    /**
     * @param list<array<string|int, mixed>> $filters
     * @return array<string|int, mixed>
     */
    protected function mergeAndFilters(array $filters): array
    {
        $result = [];

        foreach ($filters as $filter) {
            if ($filter === []) {
                continue;
            }

            $result = $this->mergeTwoAnd($result, $filter);
        }

        return $result;
    }

    /**
     * @param array<string|int, mixed> $left
     * @param array<string|int, mixed> $right
     * @return array<string|int, mixed>
     */
    protected function mergeTwoAnd(array $left, array $right): array
    {
        if ($left === []) {
            return $right;
        }

        if ($right === []) {
            return $left;
        }

        $merged = $left;

        foreach ($right as $key => $value) {
            if (!array_key_exists($key, $merged)) {
                $merged[$key] = $value;
                continue;
            }

            if (is_string($key) && str_starts_with($key, '$')) {
                return ['$and' => [$left, $right]];
            }

            $combined = $this->mergeFieldConditions($merged[$key], $value);

            if ($combined === null) {
                return ['$and' => [$left, $right]];
            }

            $merged[$key] = $combined;
        }

        return $merged;
    }

    protected function mergeFieldConditions(mixed $left, mixed $right): mixed
    {
        $leftOps = $this->toOperatorMap($left);
        $rightOps = $this->toOperatorMap($right);

        if ($leftOps === null || $rightOps === null) {
            return null;
        }

        foreach ($rightOps as $operator => $value) {
            if (array_key_exists($operator, $leftOps)) {
                return null;
            }

            $leftOps[$operator] = $value;
        }

        return $leftOps;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function toOperatorMap(mixed $value): ?array
    {
        if (is_array($value)) {
            if ($value === [] || !array_is_list($value)) {
                $isOperators = true;

                foreach (array_keys($value) as $key) {
                    if (!is_string($key) || !str_starts_with($key, '$')) {
                        $isOperators = false;
                        break;
                    }
                }

                if ($isOperators) {
                    return $value;
                }
            }

            return ['$eq' => $value];
        }

        return ['$eq' => $value];
    }

    /**
     * @param array<int, string|array<string, int>>|array{} $projection
     * @return array<string, int>
     */
    protected function normalizeProjection(array $projection): array
    {
        if ($projection === []) {
            return $this->projection;
        }

        if (array_is_list($projection)) {
            $result = $this->projection;

            foreach ($projection as $field) {
                if (str_starts_with((string) $field, '-')) {
                    $result[substr((string) $field, 1)] = 0;
                } else {
                    $result[(string) $field] = 1;
                }
            }

            return $result;
        }

        return array_merge($this->projection, $projection);
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildOptions(array $projection = []): array
    {
        $options = $this->options;
        $projection = $this->normalizeProjection($projection);

        if ($projection !== []) {
            $options['projection'] = $projection;
        }

        if ($this->sorts !== []) {
            $options['sort'] = $this->sorts;
        }

        if ($this->skip !== null) {
            $options['skip'] = $this->skip;
        }

        if ($this->limit !== null) {
            $options['limit'] = $this->limit;
        }

        return $options;
    }

    /* ---------------------------------------------------------------------
     * Reads
     * ------------------------------------------------------------------ */

    /**
     * Execute the query and hydrate models when a model is attached.
     *
     * @param array<int, string|array<string, int>> $projection
     */
    public function get(array $projection = []): Collection
    {
        $filter = $this->getFilter();
        $options = $this->buildOptions($projection);
        $cursor = $this->connection->find($this->getCollectionName(), $filter, $options);
        $rows = [];
        $iterable = is_array($cursor) ? $cursor : $cursor;

        if ($iterable instanceof Traversable) {
            foreach ($iterable as $document) {
                $rows[] = $this->hydrate($document);
            }
        } elseif (is_array($iterable)) {
            foreach ($iterable as $document) {
                $rows[] = $this->hydrate($document);
            }
        } elseif (is_object($iterable) && method_exists($iterable, 'toArray')) {
            foreach ((array) $iterable->toArray() as $document) {
                $rows[] = $this->hydrate($document);
            }
        }

        return new Collection($rows);
    }

    protected function hydrate(mixed $document): mixed
    {
        $array = Bson::toArray($document);

        if (!is_array($array)) {
            $array = (array) $array;
        }

        if ($this->model !== null) {
            $class = $this->model::class;

            return $class::newFromBuilder($array);
        }

        return $array;
    }

    /**
     * @param array<int, string|array<string, int>> $projection
     */
    public function first(array $projection = []): mixed
    {
        $query = clone $this;
        $query->limit(1);

        return $query->get($projection)->first();
    }

    /**
     * @param array<int, string|array<string, int>> $projection
     */
    public function firstOrFail(array $projection = []): mixed
    {
        $result = $this->first($projection);

        if ($result === null) {
            throw new ModelNotFoundException('No MongoDB document found for the query.');
        }

        return $result;
    }

    /**
     * @param array<int, string|array<string, int>> $projection
     */
    public function find(mixed $id, array $projection = []): mixed
    {
        $key = $this->model !== null ? $this->model::getKeyName() : '_id';

        return (clone $this)->where($key, $id)->first($projection);
    }

    /**
     * @param array<int, string|array<string, int>> $projection
     */
    public function findOrFail(mixed $id, array $projection = []): mixed
    {
        $result = $this->find($id, $projection);

        if ($result === null) {
            throw new ModelNotFoundException('No MongoDB document found for key ['.(string) $id.'].');
        }

        return $result;
    }

    public function value(string $field): mixed
    {
        $row = (clone $this)->first();

        return $this->readAttribute($row, $field);
    }

    /**
     * Same contract as Laravel: a Collection of the field values.
     *
     * @return BaseCollection<int|string, mixed>
     */
    public function pluck(string $field, ?string $key = null): BaseCollection
    {
        $result = [];

        foreach ((clone $this)->get() as $row) {
            $value = $this->readAttribute($row, $field);

            if ($key !== null) {
                $result[$this->readAttribute($row, $key)] = $value;
            } else {
                $result[] = $value;
            }
        }

        return new BaseCollection($result);
    }

    protected function readAttribute(mixed $row, string $field): mixed
    {
        if ($row === null) {
            return null;
        }

        if ($row instanceof Model) {
            return $row->getAttribute($field);
        }

        if (is_array($row)) {
            if (array_key_exists($field, $row)) {
                return $row[$field];
            }

            $value = $row;

            foreach (explode('.', $field) as $segment) {
                if (!is_array($value) || !array_key_exists($segment, $value)) {
                    return null;
                }

                $value = $value[$segment];
            }

            return $value;
        }

        return null;
    }

    public function count(): int
    {
        return $this->connection->countDocuments($this->getCollectionName(), $this->getFilter());
    }

    public function exists(): bool
    {
        return $this->count() > 0;
    }

    public function doesntExist(): bool
    {
        return !$this->exists();
    }

    public function paginate(int $perPage = 15, ?int $page = null): Paginator
    {
        $page = max(1, $page ?? 1);
        $total = (clone $this)->count();
        $items = (clone $this)->forPage($page, $perPage)->get();

        return new Paginator($items, $total, $perPage, $page);
    }

    /**
     * Same contract as Laravel: a LazyCollection streaming the documents.
     *
     * @return LazyCollection<int, mixed>
     */
    public function cursor(): LazyCollection
    {
        return new LazyCollection(function (): \Generator {
            $cursor = $this->connection->find($this->getCollectionName(), $this->getFilter(), $this->buildOptions());

            if (is_array($cursor)) {
                foreach ($cursor as $document) {
                    yield $this->hydrate($document);
                }

                return;
            }

            if ($cursor instanceof Traversable) {
                foreach ($cursor as $document) {
                    yield $this->hydrate($document);
                }

                return;
            }

            if (is_object($cursor) && method_exists($cursor, 'toArray')) {
                foreach ((array) $cursor->toArray() as $document) {
                    yield $this->hydrate($document);
                }
            }
        });
    }

    public function chunk(int $count, callable $callback): bool
    {
        if ($count <= 0) {
            throw new InvalidArgumentException('Chunk size must be greater than zero.');
        }

        $offset = 0;
        $page = 1;

        while (true) {
            $query = clone $this;
            $query->skip($offset)->limit($count);
            $results = $query->get();

            if ($results->isEmpty()) {
                return true;
            }

            if ($callback($results, $page) === false) {
                return false;
            }

            $fetched = $results->count();
            $offset += $count;
            $page++;

            if ($fetched < $count) {
                return true;
            }
        }
    }

    public function each(callable $callback, int $count = 1000): bool
    {
        return $this->chunk($count, static function (Collection $results) use ($callback): bool {
            foreach ($results as $item) {
                if ($callback($item) === false) {
                    return false;
                }
            }

            return true;
        });
    }

    /* ---------------------------------------------------------------------
     * Writes
     * ------------------------------------------------------------------ */

    /**
     * Insert one document or a list of documents. Each document is validated
     * against the model schema before insertMany() is called.
     *
     * @param array<string|int, mixed> $documents
     */
    public function insert(array $documents): int
    {
        if ($documents === []) {
            return 0;
        }

        $isListOfDocuments = array_is_list($documents) && is_array($documents[0] ?? null);
        $input = $isListOfDocuments ? $documents : [$documents];
        $prepared = [];

        foreach ($input as $document) {
            $document = Bson::toArray($document);

            if (!is_array($document)) {
                throw new ValidationException(['document' => ['Each inserted document must be an array.']]);
            }

            if ($this->model !== null) {
                $class = $this->model::class;
                $prepared[] = $class::prepareInsertDocument($document);
            } else {
                $prepared[] = $document;
            }
        }

        $result = $this->connection->insertMany($this->getCollectionName(), $prepared);

        return (int) Bson::resultValue($result, 'getInsertedCount', count($prepared));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): Model
    {
        if ($this->model === null) {
            throw new ValidationException(['model' => ['Cannot create a model from a query builder without a model.']]);
        }

        $class = $this->model::class;

        return $class::create($attributes);
    }

    /**
     * Update all documents matching the current filter.
     *
     * @param array<string|int, mixed>|object $values
     */
    public function update(mixed $values): int
    {
        $payload = $this->prepareUpdate($values);

        if ($payload === []) {
            return 0;
        }

        $result = $this->connection->updateMany($this->getCollectionName(), $this->getFilter(), $payload);

        return (int) Bson::resultValue($result, 'getModifiedCount', Bson::resultValue($result, 'getMatchedCount', 0));
    }

    /**
     * Update one document matching the current filter.
     *
     * @param array<string|int, mixed>|object $values
     */
    public function updateOne(mixed $values): int
    {
        $payload = $this->prepareUpdate($values);

        if ($payload === []) {
            return 0;
        }

        $result = $this->connection->updateOne($this->getCollectionName(), $this->getFilter(), $payload);

        return (int) Bson::resultValue($result, 'getModifiedCount', Bson::resultValue($result, 'getMatchedCount', 0));
    }

    /**
     * Replace all matching documents with a full document (validated).
     *
     * @param array<string, mixed> $document
     */
    public function replace(array $document): int
    {
        $payload = $this->prepareUpdate($document);

        if ($payload === []) {
            return 0;
        }

        $result = $this->connection->replaceOne($this->getCollectionName(), $this->getFilter(), $payload);

        return (int) Bson::resultValue($result, 'getModifiedCount', Bson::resultValue($result, 'getMatchedCount', 0));
    }

    protected function prepareUpdate(mixed $values): array
    {
        if (is_object($values)) {
            $values = Bson::toArray($values);
        }

        if (!is_array($values)) {
            throw new ValidationException(['update' => ['Update payload must be an array or object.']]);
        }

        $meta = $this->getMetadata();

        if ($meta !== null) {
            return Validator::validateUpdate($values, $meta);
        }

        return $values;
    }

    public function increment(string $column, int|float $amount = 1, array $extra = []): int
    {
        $update = ['$inc' => [$column => $amount]];

        if ($extra !== []) {
            $update['$set'] = $extra;
        }

        return $this->update($update);
    }

    public function decrement(string $column, int|float $amount = 1, array $extra = []): int
    {
        return $this->increment($column, -$amount, $extra);
    }

    public function delete(): int
    {
        $result = $this->connection->deleteMany($this->getCollectionName(), $this->getFilter());

        return (int) Bson::resultValue($result, 'getDeletedCount', 0);
    }

    public function deleteOne(): int
    {
        $result = $this->connection->deleteOne($this->getCollectionName(), $this->getFilter());

        return (int) Bson::resultValue($result, 'getDeletedCount', 0);
    }

    public function aggregate(array $pipeline): Collection
    {
        $cursor = $this->connection->aggregate($this->getCollectionName(), $pipeline);
        $rows = [];

        if (is_array($cursor)) {
            $iterable = $cursor;
        } elseif ($cursor instanceof Traversable) {
            $iterable = $cursor;
        } elseif (is_object($cursor) && method_exists($cursor, 'toArray')) {
            $iterable = (array) $cursor->toArray();
        } else {
            $iterable = [];
        }

        foreach ($iterable as $row) {
            $rows[] = Bson::toArray($row);
        }

        return new Collection($rows);
    }

    public function distinct(string $field, array $filter = []): array
    {
        $merged = $this->getFilter();

        if ($filter !== []) {
            $merged = $this->mergeTwoAnd($merged, Validator::castFilter($filter, $this->getMetadata()));
        }

        return $this->connection->distinct($this->getCollectionName(), $field, $merged);
    }

    /**
     * @param mixed $value
     * @return list<mixed>
     */
    protected function toList(mixed $value): array
    {
        if ($value instanceof Traversable) {
            return array_values(iterator_to_array($value));
        }

        return is_array($value) ? array_values($value) : [$value];
    }

    public function when(mixed $value, callable $callback, ?callable $default = null): static
    {
        if ($value) {
            $callback($this, $value);
        } elseif ($default !== null) {
            $default($this, $value);
        }

        return $this;
    }

    public function unless(mixed $value, callable $callback, ?callable $default = null): static
    {
        return $this->when(!$value, $callback, $default);
    }
}
