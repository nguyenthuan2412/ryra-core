<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Model;

use ArrayAccess;
use ArrayIterator;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use IteratorAggregate;
use JsonSerializable;
use ReflectionClass;
use Ryra\Core\MongoDB\Collection;
use Ryra\Core\MongoDB\Connection;
use Ryra\Core\MongoDB\DB;
use Ryra\Core\MongoDB\Metadata\Metadata;
use Ryra\Core\MongoDB\Metadata\MetadataCache;
use Ryra\Core\MongoDB\Query\Builder;
use Ryra\Core\MongoDB\Schema\Schema as SchemaHelper;
use Ryra\Core\MongoDB\Support\Bson;
use Ryra\Core\MongoDB\Validation\ValidationException;
use Ryra\Core\MongoDB\Validation\Validator;
use Stringable;
use Throwable;
use Traversable;

/**
 * MongoDB model with a Mongoose-like schema declaration and validation.
 *
 * Schema is declared with #[Schema([...])] (or a static $schema array).
 * Every save()/create()/insert()/update() validates against the schema before
 * touching MongoDB; invalid data throws ValidationException.
 *
 * @implements ArrayAccess<string, mixed>
 * @implements IteratorAggregate<string, mixed>
 */
abstract class Model implements ArrayAccess, IteratorAggregate, JsonSerializable
{
    /** @var array<string, mixed> */
    protected array $attributes = [];

    /** @var array<string, mixed> */
    protected array $original = [];

    protected bool $exists = false;

    /** @var array<string, list<string>> */
    protected array $validationErrors = [];

    /** @var array<class-string, Metadata> */
    protected static array $resolvedMetadata = [];

    /**
     * @param array<string, mixed> $attributes
     */
    public function __construct(array $attributes = [])
    {
        if ($attributes !== []) {
            $this->fill($attributes);
        }

        $this->applyDefaults();
    }

    /* ---------------------------------------------------------------------
     * Metadata / connection
     * ------------------------------------------------------------------ */

    public static function metadata(): Metadata
    {
        return static::$resolvedMetadata[static::class] ??= MetadataCache::get(static::class);
    }

    public static function flushMetadata(): void
    {
        static::$resolvedMetadata = [];
        MetadataCache::flush();
    }

    public static function getCollectionName(): string
    {
        return static::metadata()->collection;
    }

    public function getCollection(): string
    {
        return static::getCollectionName();
    }

    public static function getConnectionName(): ?string
    {
        return static::metadata()->connection;
    }

    public static function getConnection(): Connection
    {
        return DB::connection(static::getConnectionName());
    }

    public static function getKeyName(): string
    {
        return static::metadata()->primaryKey;
    }

    public function getKey(): mixed
    {
        return $this->getAttribute(static::getKeyName());
    }

    public function exists(): bool
    {
        return $this->exists;
    }

    /* ---------------------------------------------------------------------
     * Attributes / mass assignment
     * ------------------------------------------------------------------ */

    /**
     * @param array<string, mixed> $attributes
     */
    public function fill(array $attributes): static
    {
        foreach ($attributes as $key => $value) {
            if ($this->isFillable($key)) {
                $this->setAttribute($key, $value);
            }
        }

        return $this;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function forceFill(array $attributes): static
    {
        foreach ($attributes as $key => $value) {
            $this->setAttribute($key, $value);
        }

        return $this;
    }

    protected function isFillable(string $key): bool
    {
        $meta = static::metadata();

        if ($meta->fillableSet !== []) {
            return isset($meta->fillableSet[$key]);
        }

        if (isset($meta->guardedSet[$key]) || isset($meta->guardedSet['*'])) {
            return false;
        }

        return true;
    }

    public function getAttribute(string $key): mixed
    {
        $meta = static::metadata();

        if (isset($meta->accessors[$key])) {
            $method = $meta->accessors[$key];

            return $this->{$method}($this->attributes[$key] ?? null);
        }

        return $this->attributes[$key] ?? null;
    }

    public function setAttribute(string $key, mixed $value): static
    {
        $meta = static::metadata();

        // Mongoose strict mode ignores paths not declared in the schema.
        if ($meta->strict && $key !== $meta->primaryKey && !isset($meta->schemaSet[$key])) {
            return $this;
        }

        if (isset($meta->mutators[$key])) {
            $method = $meta->mutators[$key];
            $value = $this->{$method}($value);
        }

        $rule = $meta->schema[$key] ?? null;

        if (is_array($rule)) {
            $value = SchemaHelper::castValue($value, $rule);
        }

        $this->attributes[$key] = $value;

        return $this;
    }

    public function hasAttribute(string $key): bool
    {
        return array_key_exists($key, $this->attributes);
    }

    public function removeAttribute(string $key): static
    {
        unset($this->attributes[$key]);

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function setRawAttributes(array $attributes, bool $sync = false): static
    {
        $this->attributes = $attributes;

        if ($sync) {
            $this->original = $attributes;
        }

        return $this;
    }

    public function getOriginal(?string $key = null): mixed
    {
        if ($key === null) {
            return $this->original;
        }

        return $this->original[$key] ?? null;
    }

    public function syncOriginal(): static
    {
        $this->original = $this->attributes;

        return $this;
    }

    public function isDirty(?string $key = null): bool
    {
        if ($key !== null) {
            return $this->getDirty() !== [] && array_key_exists($key, $this->getDirty());
        }

        return $this->getDirty() !== [];
    }

    public function isClean(?string $key = null): bool
    {
        return !$this->isDirty($key);
    }

    /**
     * @return array<string, mixed>
     */
    public function getDirty(): array
    {
        $dirty = [];

        foreach ($this->attributes as $key => $value) {
            if (!array_key_exists($key, $this->original) || $this->original[$key] != $value) {
                $dirty[$key] = $value;
            }
        }

        return $dirty;
    }

    /**
     * Apply schema defaults (scalar, array or Closure) to missing fields.
     */
    protected function applyDefaults(): void
    {
        $meta = static::metadata();

        foreach ($meta->schema as $field => $rule) {
            if (array_key_exists($field, $this->attributes) || !array_key_exists('default', $rule)) {
                continue;
            }

            $default = $rule['default'];

            if ($default instanceof Closure) {
                $default = $default($this);
            }

            if (is_array($rule['type'] ?? null) && in_array('null', $rule['type'], true) && $default === null) {
                $this->attributes[$field] = null;
                continue;
            }

            $this->attributes[$field] = SchemaHelper::castValue($default, $rule);
        }
    }

    /* ---------------------------------------------------------------------
     * Validation
     * ------------------------------------------------------------------ */

    public function validate(?array $only = null): bool
    {
        try {
            $this->validateOrFail($only);

            return true;
        } catch (ValidationException $exception) {
            $this->validationErrors = $exception->errors();

            return false;
        }
    }

    public function isValid(?array $only = null): bool
    {
        return $this->validate($only);
    }

    /**
     * @throws ValidationException
     */
    public function validateOrFail(?array $only = null): void
    {
        $this->validationErrors = [];
        $meta = static::metadata();

        if (!$this->exists) {
            $this->applyDefaults();
        }

        $document = $this->castAttributesForValidation($this->attributes, $meta);

        if ($meta->strict) {
            $document = SchemaHelper::filterStrictDocument($document, $meta->schema, true);
        }

        Validator::validateDocument($document, $meta, $only);
    }

    /**
     * @return array<string, list<string>>
     */
    public function validationErrors(): array
    {
        return $this->validationErrors;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    protected function castAttributesForValidation(array $attributes, Metadata $meta): array
    {
        foreach ($meta->schema as $field => $rule) {
            if (array_key_exists($field, $attributes)) {
                $attributes[$field] = SchemaHelper::castValue($attributes[$field], $rule);
            }
        }

        return $attributes;
    }

    /* ---------------------------------------------------------------------
     * Persistence
     * ------------------------------------------------------------------ */

    public function save(): bool
    {
        $meta = static::metadata();
        $connection = static::getConnection();

        if (!$this->exists) {
            $this->applyDefaults();
            $this->applyTimestamps(true);

            $domain = $this->castAttributesForValidation($this->attributes, $meta);
            $domain = SchemaHelper::filterStrictDocument($domain, $meta->schema, $meta->strict);

            if (array_key_exists($meta->primaryKey, $domain) && $domain[$meta->primaryKey] === null) {
                unset($domain[$meta->primaryKey]);
            }

            Validator::validateDocument($domain, $meta);

            $document = $this->toBsonDocument($domain, $meta);
            $result = $connection->insertOne($meta->collection, $document);
            $insertedId = Bson::resultValue($result, 'getInsertedId');

            if ($insertedId !== null && !array_key_exists($meta->primaryKey, $domain)) {
                $primaryRule = $meta->schema[$meta->primaryKey] ?? null;
                $domain[$meta->primaryKey] = is_array($primaryRule)
                    ? SchemaHelper::castValue($insertedId, $primaryRule)
                    : $insertedId;
            }

            $this->attributes = $domain;
            $this->exists = true;
            $this->syncOriginal();

            return true;
        }

        $this->applyTimestamps(false);
        $dirty = $this->getDirty();

        if ($meta->strict) {
            $dirty = array_intersect_key($dirty, $meta->schemaSet);
        }

        if (array_key_exists($meta->primaryKey, $dirty) && array_key_exists($meta->primaryKey, $this->original)) {
            if ($this->original[$meta->primaryKey] != $dirty[$meta->primaryKey]) {
                throw new ValidationException([
                    $meta->primaryKey => ["The {$meta->primaryKey} field is immutable."],
                ]);
            }

            unset($dirty[$meta->primaryKey]);
        }

        if ($dirty === []) {
            $this->syncOriginal();

            return true;
        }

        foreach ($dirty as $field => $value) {
            if (isset($meta->schema[$field]) && is_array($meta->schema[$field])) {
                $dirty[$field] = SchemaHelper::castValue($value, $meta->schema[$field]);
            }
        }

        Validator::validateDocument($dirty, $meta, array_keys($dirty));

        $id = $this->original[$meta->primaryKey] ?? $this->attributes[$meta->primaryKey] ?? null;

        if ($id === null) {
            throw new ValidationException([
                $meta->primaryKey => ["The {$meta->primaryKey} field is required for an update."],
            ]);
        }

        $idRule = $meta->schema[$meta->primaryKey] ?? ['type' => 'objectId'];
        $set = $this->toBsonDocument($dirty, $meta);

        $connection->updateOne($meta->collection, [$meta->primaryKey => SchemaHelper::toBsonValue($id, $idRule)], ['$set' => $set]);

        $this->syncOriginal();

        return true;
    }

    public function delete(): bool
    {
        if (!$this->exists) {
            return false;
        }

        $meta = static::metadata();
        $id = $this->original[$meta->primaryKey] ?? $this->attributes[$meta->primaryKey] ?? null;

        if ($id === null) {
            return false;
        }

        $idRule = $meta->schema[$meta->primaryKey] ?? ['type' => 'objectId'];
        $result = static::getConnection()->deleteOne($meta->collection, [$meta->primaryKey => SchemaHelper::toBsonValue($id, $idRule)]);
        $deleted = (int) Bson::resultValue($result, 'getDeletedCount', 0);

        $this->exists = false;

        return $deleted > 0;
    }

    public function deleteQuietly(): bool
    {
        return $this->delete();
    }

    /**
     * Update this document only (Laravel: Model::update()); false when the
     * model does not exist yet.
     *
     * @param array<string, mixed> $attributes
     */
    public function update(array $attributes = []): bool
    {
        if (!$this->exists) {
            return false;
        }

        return $this->fill($attributes)->save();
    }

    /**
     * @param array<string, mixed> $extra
     */
    protected function increment(string $column, int|float $amount = 1, array $extra = []): int
    {
        return $this->incrementOrDecrement($column, $amount, $extra);
    }

    /**
     * @param array<string, mixed> $extra
     */
    protected function decrement(string $column, int|float $amount = 1, array $extra = []): int
    {
        return $this->incrementOrDecrement($column, -$amount, $extra);
    }

    /**
     * On an existing model only this document changes (and the in-memory
     * value is updated); otherwise the call runs against the query, like Laravel.
     *
     * @param array<string, mixed> $extra
     */
    protected function incrementOrDecrement(string $column, int|float $amount, array $extra): int
    {
        if (!$this->exists) {
            return $this->newQuery()->increment($column, $amount, $extra);
        }

        $meta = static::metadata();
        $id = $this->original[$meta->primaryKey] ?? $this->attributes[$meta->primaryKey] ?? null;

        if ($id === null) {
            return 0;
        }

        if ($meta->timestamps && !array_key_exists($meta->updatedAt, $extra)) {
            $extra[$meta->updatedAt] = new DateTimeImmutable();
        }

        $update = ['$inc' => [$column => $amount]];

        if ($extra !== []) {
            $update['$set'] = $this->toBsonDocument($extra, $meta);
        }

        $idRule = $meta->schema[$meta->primaryKey] ?? ['type' => 'objectId'];
        $result = static::getConnection()->updateOne(
            $meta->collection,
            [$meta->primaryKey => SchemaHelper::toBsonValue($id, $idRule)],
            $update,
        );

        $this->attributes[$column] = ($this->attributes[$column] ?? 0) + $amount;

        foreach ($extra as $key => $value) {
            $this->attributes[$key] = $value;
        }

        foreach (array_merge([$column], array_keys($extra)) as $key) {
            $this->original[$key] = $this->attributes[$key];
        }

        return (int) Bson::resultValue($result, 'getModifiedCount', 0);
    }

    public function fresh(): ?static
    {
        if (!$this->exists) {
            return null;
        }

        $id = $this->original[static::getKeyName()] ?? $this->attributes[static::getKeyName()] ?? null;

        if ($id === null) {
            return null;
        }

        return static::find($id);
    }

    public function refresh(): static
    {
        $fresh = $this->fresh();

        if ($fresh !== null) {
            $this->attributes = $fresh->getAttributes();
            $this->original = $fresh->getOriginal();
            $this->exists = true;
        }

        return $this;
    }

    protected function applyTimestamps(bool $insert): void
    {
        $meta = static::metadata();

        if (!$meta->timestamps) {
            return;
        }

        $now = new DateTimeImmutable();

        if ($insert && !array_key_exists($meta->createdAt, $this->attributes)) {
            $this->setAttribute($meta->createdAt, $now);
        }

        $this->setAttribute($meta->updatedAt, $now);
    }

    /**
     * @param array<string, mixed> $domain
     * @return array<string, mixed>
     */
    protected function toBsonDocument(array $domain, Metadata $meta): array
    {
        $document = [];

        foreach ($domain as $field => $value) {
            $rule = $meta->schema[$field] ?? null;
            $document[$field] = is_array($rule)
                ? SchemaHelper::toBsonValue($value, $rule)
                : SchemaHelper::toBsonValue($value);
        }

        return $document;
    }

    /* ---------------------------------------------------------------------
     * Query / static helpers
     * ------------------------------------------------------------------ */

    public function newQuery(): Builder
    {
        return new Builder(static::getConnection(), static::getCollectionName(), $this);
    }

    public static function query(): Builder
    {
        return (new static())->newQuery();
    }

    public static function all(array $projection = []): Collection
    {
        return static::query()->get($projection);
    }

    public static function find(mixed $id, array $projection = []): ?static
    {
        return static::query()->find($id, $projection);
    }

    public static function findOrFail(mixed $id, array $projection = []): static
    {
        return static::query()->findOrFail($id, $projection);
    }

    public static function first(array $projection = []): ?static
    {
        return static::query()->first($projection);
    }

    public static function firstOrFail(array $projection = []): static
    {
        return static::query()->firstOrFail($projection);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public static function create(array $attributes = []): static
    {
        $model = new static($attributes);
        $model->save();

        return $model;
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $values
     */
    public static function firstOrCreate(array $attributes, array $values = []): static
    {
        $model = static::query()->where($attributes)->first();

        if ($model !== null) {
            return $model;
        }

        return static::create(array_merge($attributes, $values));
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $values
     */
    public static function updateOrCreate(array $attributes, array $values = []): static
    {
        $model = static::query()->where($attributes)->first();

        if ($model !== null) {
            $model->fill($values);
            $model->save();

            return $model;
        }

        return static::create(array_merge($attributes, $values));
    }

    public static function destroy(mixed $ids): int
    {
        if (is_array($ids)) {
            return static::query()->whereIn(static::getKeyName(), $ids)->delete();
        }

        return static::query()->where(static::getKeyName(), $ids)->delete();
    }

    /**
     * Validate/cast/default a raw document and return its BSON write payload.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public static function prepareInsertDocument(array $attributes): array
    {
        $meta = static::metadata();
        $reflection = new ReflectionClass(static::class);
        /** @var static $model */
        $model = $reflection->newInstanceWithoutConstructor();
        $model->attributes = [];
        $model->original = [];
        $model->exists = false;

        foreach ($attributes as $field => $value) {
            if ($meta->strict && $field !== $meta->primaryKey && !isset($meta->schemaSet[$field])) {
                continue;
            }

            $rule = $meta->schema[$field] ?? null;
            $model->attributes[$field] = is_array($rule)
                ? SchemaHelper::castValue($value, $rule)
                : $value;
        }

        $model->applyDefaults();
        $model->applyTimestamps(true);

        $domain = $model->castAttributesForValidation($model->attributes, $meta);
        $domain = SchemaHelper::filterStrictDocument($domain, $meta->schema, $meta->strict);

        if (array_key_exists($meta->primaryKey, $domain) && $domain[$meta->primaryKey] === null) {
            unset($domain[$meta->primaryKey]);
        }

        Validator::validateDocument($domain, $meta);

        return $model->toBsonDocument($domain, $meta);
    }

    /**
     * Bulk insert documents after validating each one against the schema.
     *
     * @param array<int|string, mixed> $documents
     */
    public static function insert(array $documents): int
    {
        return static::query()->insert($documents);
    }

    public static function count(array $filter = []): int
    {
        return static::query()->where($filter)->count();
    }

    /**
     * Create every index declared with #[Indexes].
     */
    public static function createIndexes(): mixed
    {
        $meta = static::metadata();

        if ($meta->indexes === []) {
            return [];
        }

        return static::getConnection()->createIndexes($meta->collection, $meta->indexes);
    }

    /* ---------------------------------------------------------------------
     * Serialization / array access / iteration
     * ------------------------------------------------------------------ */

    /**
     * @param array<string, mixed> $document
     */
    public static function newFromBuilder(array $document): static
    {
        $meta = static::metadata();
        $reflection = new ReflectionClass(static::class);
        /** @var static $model */
        $model = $reflection->newInstanceWithoutConstructor();
        $model->attributes = [];
        $model->original = [];
        $model->exists = true;

        foreach (Bson::toArray($document) as $field => $value) {
            if (isset($meta->schema[$field]) && is_array($meta->schema[$field])) {
                $value = SchemaHelper::castValue($value, $meta->schema[$field]);
            }

            $model->attributes[$field] = $value;
        }

        $model->original = $model->attributes;

        return $model;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<static>
     */
    public static function hydrateRows(array $rows): array
    {
        $models = [];

        foreach ($rows as $row) {
            $models[] = static::newFromBuilder($row);
        }

        return $models;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $meta = static::metadata();
        $result = [];

        foreach ($this->attributes as $key => $_) {
            if (isset($meta->hiddenSet[$key]) || in_array($key, $meta->hidden, true)) {
                continue;
            }

            $result[$key] = $this->serializeValue($this->getAttribute($key));
        }

        foreach ($meta->appends as $append) {
            if (array_key_exists($append, $result)) {
                continue;
            }

            $result[$append] = $this->serializeValue($this->getAttribute($append));
        }

        return $result;
    }

    public function toJson(int $options = 0): string
    {
        return json_encode($this->toArray(), $options) ?: '{}';
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    protected function serializeValue(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_object($value) && method_exists($value, 'toDateTime')) {
            $date = $value->toDateTime();

            return $date instanceof DateTimeInterface ? $date->format('Y-m-d H:i:s') : $value;
        }

        if (is_object($value) && $value instanceof Stringable) {
            return (string) $value;
        }

        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        if (is_array($value)) {
            $result = [];

            foreach ($value as $key => $item) {
                $result[$key] = $this->serializeValue($item);
            }

            return $result;
        }

        return $value;
    }

    public function __get(string $key): mixed
    {
        return $this->getAttribute($key);
    }

    public function __set(string $key, mixed $value): void
    {
        $this->setAttribute($key, $value);
    }

    public function __isset(string $key): bool
    {
        return isset($this->attributes[$key]);
    }

    public function __unset(string $key): void
    {
        unset($this->attributes[$key]);
    }

    public function __call(string $method, array $parameters): mixed
    {
        // Like Laravel: increment/decrement are protected so that instance
        // calls hit this document and static calls reach the query.
        if ($method === 'increment' || $method === 'decrement') {
            return $this->{$method}(...$parameters);
        }

        return $this->newQuery()->{$method}(...$parameters);
    }

    public static function __callStatic(string $method, array $parameters): mixed
    {
        return static::query()->{$method}(...$parameters);
    }

    public function getIterator(): Traversable
    {
        $items = [];

        foreach (array_keys($this->attributes) as $key) {
            $items[$key] = $this->getAttribute($key);
        }

        return new ArrayIterator($items);
    }

    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists((string) $offset, $this->attributes);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->getAttribute((string) $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->setAttribute((string) $offset, $value);
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->attributes[(string) $offset]);
    }
}
