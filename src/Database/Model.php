<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use ArrayAccess;
use ArrayIterator;
use Closure;
use IteratorAggregate;
use JsonSerializable;
use Traversable;
use Ryra\Core\Database\Casts\CastsAttributes;
use Ryra\Core\Database\Exceptions\ModelNotFoundException;
use Ryra\Core\Database\Exceptions\RelationNotFoundException;
use Ryra\Core\Database\Metadata\Metadata;
use Ryra\Core\Database\Metadata\MetadataCache;
use Ryra\Core\Database\Model\Traits\HasEvents;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Scopes\Scope;
use Ryra\Core\Database\Relations\BelongsTo;
use Ryra\Core\Database\Relations\BelongsToMany;
use Ryra\Core\Database\Relations\HasMany;
use Ryra\Core\Database\Relations\HasManyThrough;
use Ryra\Core\Database\Relations\HasOne;
use Ryra\Core\Database\Relations\HasOneThrough;
use Ryra\Core\Database\Relations\MorphMany;
use Ryra\Core\Database\Relations\MorphOne;
use Ryra\Core\Database\Relations\MorphTo;
use Ryra\Core\Database\Relations\Relation;
use Ryra\Core\Database\Support\Str;

/**
 * ActiveRecord-style base model.
 *
 * Configuration is declared with native PHP 8 attributes on the class:
 *
 * #[Table('users')]
 * #[PrimaryKey('id')]
 * #[Timestamps]
 * #[Casts(['id' => AsInteger::class, 'is_active' => AsBoolean::class, 'settings' => AsArray::class])]
 * #[Fillable(['name', 'email'])]
 * #[Hidden(['password'])]
 * final class User extends Model {}
 *
 * Performance notes:
 *  - metadata (attributes reflected) is resolved once per class and cached;
 *  - membership checks use hash sets, never in_array() scans;
 *  - bulk hydration clones a clean prototype instead of calling a constructor
 *    per row;
 *  - $original shares the row array via copy-on-write, so its memory cost is a
 *    zval until the model is actually mutated.
 */
abstract class Model implements ArrayAccess, IteratorAggregate, JsonSerializable
{
    use HasEvents;

    /** @var array<string, mixed> */
    protected array $attributes = [];

    /** @var array<string, mixed> */
    protected array $original = [];

    /** @var array<string, mixed> */
    protected array $relations = [];

    /** @var array<string, true> */
    protected array $visibleAttributes = [];

    /** @var array<string, true> */
    protected array $hiddenAttributes = [];

    /**
     * Attributes shown again by makeVisible() although #[Hidden] or
     * makeHidden() hides them. Kept apart from $visibleAttributes, which is
     * a whitelist: un-hiding one column must not hide all the others.
     *
     * @var array<string, true>
     */
    protected array $unhiddenAttributes = [];

    /** setHidden() replaces the #[Hidden] list for this instance. */
    protected bool $hiddenReplaced = false;

    public ?array $pivot = null;

    protected bool $exists = false;

    /** @var array<class-string, Metadata> */
    protected static array $resolvedMetadata = [];

    /** @var array<string, string> */
    protected static array $findSqlCache = [];

    /** @var array<class-string, array<string, Scope|Closure>> */
    protected static array $globalScopes = [];

    /** @var array<class-string, CastsAttributes|null> */
    private static array $casters = [];

    /**
     * @param array<string, mixed> $attributes
     */
    public function __construct(array $attributes = [])
    {
        if ($attributes !== []) {
            $this->fill($attributes);
        }
    }

    /* ---------------------------------------------------------------------
     * Metadata
     * ------------------------------------------------------------------ */

    public static function metadata(): Metadata
    {
        return static::$resolvedMetadata[static::class] ??= MetadataCache::get(static::class);
    }

    /**
     * Flush both metadata caches so attributes are reflected again.
     */
    public static function flushMetadata(): void
    {
        static::$resolvedMetadata = [];

        MetadataCache::flush();
    }

    public function getTable(): string
    {
        return static::metadata()->table;
    }

    public static function getTableName(): string
    {
        return static::metadata()->table;
    }

    public static function getKeyName(): string
    {
        return static::metadata()->primaryKey;
    }

    public static function getConnectionName(): ?string
    {
        return static::metadata()->connection;
    }

    public static function getConnection(): Connection
    {
        return DB::connection(static::metadata()->connection);
    }

    /* ---------------------------------------------------------------------
     * Global scopes
     * ------------------------------------------------------------------ */

    public static function addGlobalScope(Scope|Closure|string $scope, Scope|Closure|null $implementation = null): void
    {
        if (is_string($scope)) {
            if ($implementation === null) {
                throw new \InvalidArgumentException('A global scope implementation is required for ['.$scope.'].');
            }

            self::$globalScopes[static::class][$scope] = $implementation;

            return;
        }

        $name = $scope instanceof Scope ? $scope::class : 'closure_'.spl_object_id($scope);
        self::$globalScopes[static::class][$name] = $scope;
    }

    public static function hasGlobalScope(string $name): bool
    {
        return isset(self::$globalScopes[static::class][$name]);
    }

    public static function getGlobalScope(string $name): Scope|Closure|null
    {
        return self::$globalScopes[static::class][$name] ?? null;
    }

    public static function removeGlobalScope(string $name): void
    {
        unset(self::$globalScopes[static::class][$name]);
    }

    public static function flushGlobalScopes(): void
    {
        self::$globalScopes[static::class] = [];
    }

    /**
     * @return array<string, Scope|Closure>
     */
    public static function getGlobalScopes(): array
    {
        return self::$globalScopes[static::class] ?? [];
    }

    public function getKey(): mixed
    {
        return $this->getAttribute(static::metadata()->primaryKey);
    }

    public function exists(): bool
    {
        return $this->exists;
    }

    /* ---------------------------------------------------------------------
     * Query entry points
     * ------------------------------------------------------------------ */

    public function newQuery(): Builder
    {
        $meta = static::metadata();
        $builder = static::getConnection()->query()->setModel($this);
        $builder->from($meta->table);
        $builder->setGlobalScopes(static::getGlobalScopes());

        if ($meta->softDeletes) {
            $builder->whereNull($meta->table.'.'.$meta->deletedAt, 'and', false, 'softDeletes');
        }

        return $builder;
    }

    public static function query(): Builder
    {
        return (new static())->newQuery();
    }

    public static function with(array|string $relations): Builder
    {
        return static::query()->with($relations);
    }

    public static function all(array|string $columns = ['*']): Collection
    {
        return static::query()->get($columns);
    }

    public static function find(mixed $id, array|string $columns = ['*']): mixed
    {
        // The precompiled fast path only knows the soft-delete constraint;
        // models with global scopes go through the builder so the scopes apply.
        if (is_array($id) || static::getGlobalScopes() !== []) {
            return static::query()->find($id, $columns);
        }

        $meta = static::metadata();
        $connection = static::getConnection();
        $sql = static::findSql($meta, $connection, $columns);
        $row = $connection->selectOne($sql, [$id]);

        return $row === null ? null : static::newFromBuilder($row);
    }

    protected static function findSql(Metadata $meta, Connection $connection, array|string $columns): string
    {
        $columns = is_array($columns) ? $columns : [$columns];

        if ($columns === ['*']) {
            $cacheKey = static::class.'|'.$connection->getName().'|'.$connection->driver();

            return static::$findSqlCache[$cacheKey] ??= self::buildFindSql($meta, $connection, $columns);
        }

        return self::buildFindSql($meta, $connection, $columns);
    }

    /**
     * @param list<string> $columns
     */
    protected static function buildFindSql(Metadata $meta, Connection $connection, array $columns): string
    {
        $grammar = $connection->getQueryGrammar();

        $sql = 'select '.$grammar->columnize($columns)
            .' from '.$grammar->wrapTable($meta->table)
            .' where '.$grammar->wrap($meta->table.'.'.$meta->primaryKey).' = ?';

        if ($meta->softDeletes) {
            $sql .= ' and '.$grammar->wrap($meta->table.'.'.$meta->deletedAt).' is null';
        }

        return $sql.' limit 1';
    }

    public static function first(array|string $columns = ['*']): mixed
    {
        return static::query()->first($columns);
    }

    public static function findOrFail(mixed $id, array|string $columns = ['*']): static
    {
        $model = static::find($id, $columns);

        if (!$model instanceof static) {
            throw new ModelNotFoundException(
                'No query results for model ['.static::class.'] '.json_encode($id)
            );
        }

        return $model;
    }

    public static function firstOrFail(array|string $columns = ['*']): static
    {
        $model = static::query()->first($columns);

        if (!$model instanceof static) {
            throw new ModelNotFoundException(
                'No query results for model ['.static::class.'].'
            );
        }

        return $model;
    }

    public static function create(array $attributes = []): static
    {
        $model = new static($attributes);
        $model->save();

        return $model;
    }

    public static function firstOrCreate(array $attributes = [], array $values = []): static
    {
        $model = static::query()->where($attributes)->first();

        if ($model instanceof static) {
            return $model;
        }

        return static::create(array_merge($attributes, $values));
    }

    public static function updateOrCreate(array $attributes, array $values = []): static
    {
        $model = static::query()->where($attributes)->first() ?? new static($attributes);
        $model->fill($values);
        $model->save();

        return $model;
    }

    public static function destroy(mixed $ids): int
    {
        $ids = array_values(is_array($ids) ? $ids : func_get_args());

        if ($ids === []) {
            return 0;
        }

        $instance = new static();
        $query = static::query()->whereIn($instance->qualifyColumn($instance->getKeyName()), $ids);

        // Like Laravel, deleting through destroy() fires the model events for
        // every model. Without listeners one bulk statement does the same
        // work (soft-deleting models are trashed, not removed).
        if (!$instance->shouldFireModelEvent('deleting') && !$instance->shouldFireModelEvent('deleted')) {
            return $query->delete();
        }

        $count = 0;

        foreach ($query->get() as $model) {
            if ($model->delete()) {
                $count++;
            }
        }

        return $count;
    }

    public function qualifyColumn(string $column): string
    {
        return str_contains($column, '.') ? $column : $this->getTable().'.'.$column;
    }

    public static function withTrashed(): Builder
    {
        return static::query()->withTrashed();
    }

    public static function onlyTrashed(): Builder
    {
        return static::query()->onlyTrashed();
    }

    public function fresh(): ?static
    {
        if (!$this->exists) {
            return null;
        }

        return static::query()->withTrashed()->find($this->getKey());
    }

    public function refresh(): static
    {
        $fresh = $this->fresh();

        if ($fresh instanceof static) {
            $this->attributes = $fresh->attributes;
            $this->original = $fresh->original;
            $this->exists = true;
        }

        return $this;
    }

    /* ---------------------------------------------------------------------
     * Mass assignment
     * ------------------------------------------------------------------ */

    public function fill(array $attributes): static
    {
        foreach ($attributes as $key => $value) {
            if ($this->isFillable($key)) {
                $this->setAttribute($key, $value);
            }
        }

        return $this;
    }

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

        return !isset($meta->guardedSet[$key]) && !isset($meta->guardedSet['*']);
    }

    /* ---------------------------------------------------------------------
     * Attribute access
     * ------------------------------------------------------------------ */

    public function getAttribute(string $key): mixed
    {
        $meta = static::metadata();
        $accessor = $meta->accessors[$key] ?? null;

        if ($accessor !== null) {
            return $this->{$accessor}($this->attributes[$key] ?? null);
        }

        if (array_key_exists($key, $this->attributes)) {
            return $this->castAttribute($key, $this->attributes[$key]);
        }

        if (array_key_exists($key, $this->relations)) {
            return $this->relations[$key];
        }

        if (static::isRelationMethod($key)) {
            return $this->getRelationshipFromMethod($key);
        }

        return null;
    }

    /** @var array<class-string, array<string, bool>> */
    private static array $relationMethodCache = [];

    /**
     * Whether reading $model->{$name} may lazy-load a relation through the
     * method of that name. Only public, parameterless methods declared by the
     * application's model (never Model's own API such as delete() or save())
     * whose return type is a Relation (or undeclared) qualify, so reading a
     * missing attribute can never run an arbitrary method.
     */
    protected static function isRelationMethod(string $name): bool
    {
        return self::$relationMethodCache[static::class][$name] ??= (static function (string $class, string $name): bool {
            if (!method_exists($class, $name)) {
                return false;
            }

            $method = new \ReflectionMethod($class, $name);

            if (!$method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
                return false;
            }

            if ($method->getDeclaringClass()->getName() === self::class || method_exists(self::class, $name)) {
                return false;
            }

            $type = $method->getReturnType();

            if ($type === null) {
                return true;
            }

            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                return false;
            }

            return is_a($type->getName(), Relation::class, true);
        })(static::class, $name);
    }

    public function setAttribute(string $key, mixed $value): static
    {
        $mutator = static::metadata()->mutators[$key] ?? null;

        if ($mutator !== null) {
            $value = $this->{$mutator}($value);
        }

        $this->attributes[$key] = $this->castForStorage($key, $value);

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
            $this->syncOriginal();
        }

        return $this;
    }

    public function getOriginal(?string $key = null): mixed
    {
        return $key === null ? $this->original : ($this->original[$key] ?? null);
    }

    public function syncOriginal(): static
    {
        $this->original = $this->attributes;

        return $this;
    }

    public function isDirty(?string $key = null): bool
    {
        if ($key !== null) {
            return array_key_exists($key, $this->attributes) && !$this->originalIsEquivalent($key);
        }

        return $this->getDirty() !== [];
    }

    public function isClean(?string $key = null): bool
    {
        return !$this->isDirty($key);
    }

    public function makeVisible(array|string $attributes): static
    {
        foreach ((array) $attributes as $attribute) {
            if ($this->visibleAttributes !== []) {
                $this->visibleAttributes[$attribute] = true;
            }

            $this->unhiddenAttributes[$attribute] = true;
            unset($this->hiddenAttributes[$attribute]);
        }

        return $this;
    }

    public function makeHidden(array|string $attributes): static
    {
        foreach ((array) $attributes as $attribute) {
            $this->hiddenAttributes[$attribute] = true;
            unset($this->visibleAttributes[$attribute], $this->unhiddenAttributes[$attribute]);
        }

        return $this;
    }

    /**
     * Whitelist: only these attributes are serialized (hidden ones still not).
     *
     * @param list<string> $attributes
     */
    public function setVisible(array $attributes): static
    {
        $this->visibleAttributes = array_fill_keys($attributes, true);

        return $this;
    }

    /**
     * Replace the hidden list (including the #[Hidden] one) for this instance.
     *
     * @param list<string> $attributes
     */
    public function setHidden(array $attributes): static
    {
        $this->hiddenAttributes = array_fill_keys($attributes, true);
        $this->unhiddenAttributes = [];
        $this->hiddenReplaced = true;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getVisible(): array
    {
        return array_keys($this->visibleAttributes);
    }

    /**
     * @return list<string>
     */
    public function getHidden(): array
    {
        $hidden = $this->hiddenReplaced ? [] : static::metadata()->hiddenSet;

        return array_keys(array_diff_key($hidden + $this->hiddenAttributes, $this->unhiddenAttributes));
    }

    /**
     * @return array<string, mixed>
     */
    public function getDirty(): array
    {
        $dirty = [];

        foreach ($this->attributes as $key => $value) {
            if (!$this->originalIsEquivalent($key)) {
                $dirty[$key] = $value;
            }
        }

        return $dirty;
    }

    /**
     * Whether the current value of $key equals the value loaded from the
     * database. Comparison is strict except that equal numbers are equal in
     * any representation ("3" vs 3, "1.50" vs 1.5, true vs 1), because
     * drivers return numbers as strings. In particular null, '' and 0 are all
     * different values, so changing one into another is saved.
     */
    protected function originalIsEquivalent(string $key): bool
    {
        if (!array_key_exists($key, $this->original)) {
            return false;
        }

        $current = $this->attributes[$key] ?? null;
        $original = $this->original[$key];

        if ($current === $original) {
            return true;
        }

        if ($current === null || $original === null) {
            return false;
        }

        // Booleans are stored as 0/1 (and read back as ints or "0"/"1").
        $current = is_bool($current) ? (int) $current : $current;
        $original = is_bool($original) ? (int) $original : $original;

        if (is_numeric($current) && is_numeric($original)) {
            return $current == $original;
        }

        if (is_array($current) && is_array($original)) {
            return json_encode($current) === json_encode($original);
        }

        if ($current instanceof \DateTimeInterface && $original instanceof \DateTimeInterface) {
            return $current == $original;
        }

        return false;
    }

    /* ---------------------------------------------------------------------
     * Casting
     * ------------------------------------------------------------------ */

    protected function castAttribute(string $key, mixed $value): mixed
    {
        $cast = static::metadata()->casts[$key] ?? null;

        if ($cast === null || $value === null) {
            return $value;
        }

        return $this->castAttributeValue($cast, $key, $value);
    }

    protected function castAttributeValue(string $cast, string $key, mixed $value): mixed
    {
        $caster = self::caster($cast);

        if ($caster === null) {
            // Enum cast.
            return $value instanceof $cast ? $value : $cast::from($value);
        }

        return $caster->get($this, $key, $value, $this->attributes);
    }

    protected function castForStorage(string $key, mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        $cast = static::metadata()->casts[$key] ?? null;

        if ($cast === null) {
            return $value;
        }

        $caster = self::caster($cast);

        return $caster === null ? $value : $caster->set($this, $key, $value, $this->attributes);
    }

    /**
     * Shared cast instance for a cast class (null for enum casts). Cast
     * classes are validated when the model metadata is built.
     */
    protected static function caster(string $cast): ?CastsAttributes
    {
        if (array_key_exists($cast, self::$casters)) {
            return self::$casters[$cast];
        }

        return self::$casters[$cast] = enum_exists($cast) ? null : new $cast();
    }

    /* ---------------------------------------------------------------------
     * Relations
     * ------------------------------------------------------------------ */

    public function hasOne(string $related, ?string $foreignKey = null, ?string $localKey = null): HasOne
    {
        $instance = new $related();
        $foreignKey ??= $this->getForeignKey();
        $localKey ??= static::getKeyName();

        return new HasOne(
            $instance->newQuery(),
            $this,
            $instance->getTable().'.'.$foreignKey,
            $localKey,
        );
    }

    public function hasMany(string $related, ?string $foreignKey = null, ?string $localKey = null): HasMany
    {
        $instance = new $related();
        $foreignKey ??= $this->getForeignKey();
        $localKey ??= static::getKeyName();

        return new HasMany(
            $instance->newQuery(),
            $this,
            $instance->getTable().'.'.$foreignKey,
            $localKey,
        );
    }

    public function belongsTo(string $related, ?string $foreignKey = null, ?string $ownerKey = null): BelongsTo
    {
        $instance = new $related();
        $foreignKey ??= $instance->getForeignKey();
        $ownerKey ??= $instance->getKeyName();

        return new BelongsTo(
            $instance->newQuery(),
            $this,
            $foreignKey,
            $instance->getTable().'.'.$ownerKey,
        );
    }

    public function belongsToMany(
        string $related,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
    ): BelongsToMany {
        $instance = new $related();
        $table ??= $this->joiningTable($related);
        $foreignPivotKey ??= $this->getForeignKey();
        $relatedPivotKey ??= $instance->getForeignKey();
        $parentKey ??= static::getKeyName();
        $relatedKey ??= $instance->getKeyName();

        return new BelongsToMany(
            $instance->newQuery(),
            $this,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $parentKey,
            $relatedKey,
        );
    }

    public function hasManyThrough(
        string $related,
        string $through,
        ?string $firstKey = null,
        ?string $secondKey = null,
        ?string $localKey = null,
        ?string $secondLocalKey = null,
    ): HasManyThrough {
        $relatedInstance = new $related();
        $throughInstance = new $through();

        $firstKey ??= $this->getForeignKey();
        $secondKey ??= $throughInstance->getForeignKey();
        $localKey ??= static::getKeyName();
        $secondLocalKey ??= $throughInstance->getKeyName();

        return new HasManyThrough(
            $relatedInstance->newQuery(),
            $this,
            $throughInstance->getTable(),
            $firstKey,
            $secondKey,
            $localKey,
            $secondLocalKey,
        );
    }

    public function hasOneThrough(
        string $related,
        string $through,
        ?string $firstKey = null,
        ?string $secondKey = null,
        ?string $localKey = null,
        ?string $secondLocalKey = null,
    ): HasOneThrough {
        $relatedInstance = new $related();
        $throughInstance = new $through();

        $firstKey ??= $this->getForeignKey();
        $secondKey ??= $throughInstance->getForeignKey();
        $localKey ??= static::getKeyName();
        $secondLocalKey ??= $throughInstance->getKeyName();

        return new HasOneThrough(
            $relatedInstance->newQuery(),
            $this,
            $throughInstance->getTable(),
            $firstKey,
            $secondKey,
            $localKey,
            $secondLocalKey,
        );
    }

    public function morphOne(
        string $related,
        string $name,
        ?string $type = null,
        ?string $id = null,
        ?string $localKey = null,
    ): MorphOne {
        $instance = new $related();
        $type = $instance->getTable().'.'.($type ?? $name.'_type');
        $id = $instance->getTable().'.'.($id ?? $name.'_id');
        $localKey ??= static::getKeyName();

        return new MorphOne($instance->newQuery(), $this, $id, $localKey, $type, static::class);
    }

    public function morphMany(
        string $related,
        string $name,
        ?string $type = null,
        ?string $id = null,
        ?string $localKey = null,
    ): MorphMany {
        $instance = new $related();
        $type = $instance->getTable().'.'.($type ?? $name.'_type');
        $id = $instance->getTable().'.'.($id ?? $name.'_id');
        $localKey ??= static::getKeyName();

        return new MorphMany($instance->newQuery(), $this, $id, $localKey, $type, static::class);
    }

    public function morphTo(
        string $name,
        ?string $type = null,
        ?string $id = null,
        ?string $ownerKey = null,
    ): MorphTo {
        $type ??= $name.'_type';
        $id ??= $name.'_id';
        $ownerKey ??= 'id';

        return new MorphTo($this, $id, $ownerKey, $type);
    }

    public function morphToMany(
        string $related,
        string $name,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
    ): BelongsToMany {
        $instance = new $related();
        $table ??= Str::plural($name);
        $foreignPivotKey ??= $name.'_id';
        $relatedPivotKey ??= $instance->getForeignKey();
        $parentKey ??= static::getKeyName();
        $relatedKey ??= $instance::getKeyName();

        return new BelongsToMany(
            $instance->newQuery(),
            $this,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $parentKey,
            $relatedKey,
            $name.'_type',
            static::class,
        );
    }

    public function morphedByMany(
        string $related,
        string $name,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
    ): BelongsToMany {
        $instance = new $related();
        $table ??= Str::plural($name);
        $foreignPivotKey ??= $this->getForeignKey();
        $relatedPivotKey ??= $name.'_id';
        $parentKey ??= static::getKeyName();
        $relatedKey ??= $instance::getKeyName();

        return new BelongsToMany(
            $instance->newQuery(),
            $this,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $parentKey,
            $relatedKey,
            $name.'_type',
            $related,
        );
    }

    public function getForeignKey(): string
    {
        return Str::snake(Str::classBasename(static::class)).'_id';
    }

    protected function joiningTable(string $related): string
    {
        $parts = [
            Str::snake(Str::classBasename(static::class)),
            Str::snake(Str::classBasename($related)),
        ];
        sort($parts);

        return implode('_', $parts);
    }

    public function setRelation(string $relation, mixed $value): static
    {
        $this->relations[$relation] = $value;

        return $this;
    }

    public function getRelation(string $relation): mixed
    {
        return $this->relations[$relation] ?? null;
    }

    public function relationLoaded(string $relation): bool
    {
        return array_key_exists($relation, $this->relations);
    }

    public function unsetRelation(string $relation): static
    {
        unset($this->relations[$relation]);

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getRelations(): array
    {
        return $this->relations;
    }

    public function getRelationForEagerLoad(string $name): Relation
    {
        $relation = $this->{$name}();

        if (!$relation instanceof Relation) {
            throw new RelationNotFoundException(
                static::class.'::'.$name.'() must return a Relation instance.'
            );
        }

        return $relation;
    }

    /**
     * Lazy-load a relation. Only called by getAttribute() after
     * isRelationMethod() (public, parameterless) and after the loaded
     * relations were checked.
     */
    protected function getRelationshipFromMethod(string $method): mixed
    {
        $relation = $this->{$method}();

        if (!$relation instanceof Relation) {
            return null;
        }

        $results = $relation->getResults($this);
        $this->setRelation($method, $results);

        return $results;
    }

    /**
     * @param list<Model> $models
     * @param list<string> $relations
     */
    public static function eagerLoadRelations(array $models, array $relations): void
    {
        if ($models === [] || $relations === []) {
            return;
        }

        foreach (static::parseWithRelations($relations) as $name => $nested) {
            $relation = $models[0]->getRelationForEagerLoad($name);
            $relation->addEagerConstraints($models);

            $related = $relation->getEager();
            $relation->match($models, $related, $name);

            if ($nested !== []) {
                $collected = [];

                foreach ($models as $model) {
                    $loaded = $model->getRelation($name);

                    if ($loaded instanceof Collection) {
                        foreach ($loaded as $item) {
                            $collected[] = $item;
                        }
                    } elseif ($loaded instanceof self) {
                        $collected[] = $loaded;
                    }
                }

                static::eagerLoadRelations($collected, $nested);
            }
        }
    }

    /**
     * Eager load relations into typed DTOs.
     *
     * Supported relations: HasOne, HasMany, BelongsTo. Nested paths are
     * resolved through the DTO map passed to Builder::asClass().
     *
     * @param list<object> $objects
     * @param list<string> $relations
     * @param array<string, class-string> $dtoMap
     */
    public static function eagerLoadDtoRelations(
        array $objects,
        array $relations,
        array $dtoMap,
        Model $prototype,
        string $prefix = '',
    ): void {
        if ($objects === [] || $relations === []) {
            return;
        }

        foreach (static::parseWithRelations($relations) as $name => $nested) {
            $path = $prefix === '' ? $name : $prefix.'.'.$name;
            $relation = $prototype->getRelationForEagerLoad($name);

            if ($relation instanceof MorphTo) {
                throw new \RuntimeException('asClass() does not support MorphTo relations.');
            }

            if ($relation instanceof BelongsToMany || $relation instanceof HasManyThrough) {
                throw new \RuntimeException(
                    'asClass() supports HasOne, HasMany, BelongsTo, MorphOne and MorphMany relations only; ['.$path.'] is not supported.'
                );
            }

            $relatedDtoClass = $dtoMap[$path]
                ?? throw new \RuntimeException('Missing DTO class for relation ['.$path.'].');

            $relation->addEagerConstraints($objects);

            $subMap = [];

            foreach ($nested as $nestedName) {
                $subMap[$nestedName] = $dtoMap[$path.'.'.$nestedName]
                    ?? throw new \RuntimeException('Missing DTO class for relation ['.$path.'.'.$nestedName.'].');
            }

            // No parent key: skip the query (it would be unconstrained).
            $related = $relation->hasNoEagerKeys()
                ? new Collection()
                : $relation->getQuery()->asClass($relatedDtoClass, $subMap)->get();
            $relation->match($objects, $related, $name);

            if ($nested !== []) {
                $relatedPrototype = $relation->getQuery()->getModel();

                if ($relatedPrototype === null) {
                    throw new \RuntimeException('Unable to resolve the related model for ['.$path.'].');
                }

                $children = [];

                foreach ($objects as $object) {
                    $value = property_exists($object, $name) && isset($object->{$name})
                        ? $object->{$name}
                        : null;

                    if (is_array($value)) {
                        foreach ($value as $child) {
                            $children[] = $child;
                        }
                    } elseif (is_object($value)) {
                        $children[] = $value;
                    }
                }

                static::eagerLoadDtoRelations($children, $nested, $dtoMap, $relatedPrototype, $path);
            }
        }
    }

    /**
     * @param list<string> $relations
     *
     * @return array<string, list<string>>
     */
    protected static function parseWithRelations(array $relations): array
    {
        $parsed = [];

        foreach ($relations as $name) {
            if (str_contains($name, '.')) {
                [$head, $tail] = explode('.', $name, 2);
                $parsed[$head][] = $tail;
            } elseif (!isset($parsed[$name])) {
                $parsed[$name] = [];
            }
        }

        return $parsed;
    }

    /**
     * @param array|string $relations
     */
    public function load(array|string $relations): static
    {
        static::eagerLoadRelations([$this], (array) $relations);

        return $this;
    }

    /* ---------------------------------------------------------------------
     * Persistence
     * ------------------------------------------------------------------ */

    public function save(): bool
    {
        $this->fireModelEvent('saving');

        if ($this->exists) {
            // A clean model is not written at all: no query, no updated_at
            // bump and no updating/updated events (Laravel semantics).
            $saved = $this->isDirty() ? $this->performUpdate() : true;
        } else {
            $this->fireModelEvent('creating');
            $saved = $this->performInsert();
            $this->fireModelEvent('created');
        }

        if ($saved) {
            $this->syncOriginal();
            $this->fireModelEvent('saved');
        }

        return $saved;
    }

    /**
     * Update this record only (Laravel: Model::update()). Returns false when
     * the model does not exist yet, like Laravel.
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
    protected function increment(string $column, float|int $amount = 1, array $extra = []): int
    {
        return $this->incrementOrDecrement($column, $amount, $extra, 'increment');
    }

    /**
     * @param array<string, mixed> $extra
     */
    protected function decrement(string $column, float|int $amount = 1, array $extra = []): int
    {
        return $this->incrementOrDecrement($column, $amount, $extra, 'decrement');
    }

    /**
     * Same semantics as Laravel: on an existing model only this record is
     * changed (and the in-memory value updated); on a model that does not
     * exist the call runs against the whole query, as Laravel does.
     *
     * @param array<string, mixed> $extra
     */
    protected function incrementOrDecrement(string $column, float|int $amount, array $extra, string $method): int
    {
        if (!$this->exists) {
            return $this->newQuery()->{$method}($column, $amount, $extra);
        }

        $meta = static::metadata();

        if ($meta->timestamps && !array_key_exists($meta->updatedAt, $extra)) {
            $extra[$meta->updatedAt] = $this->freshTimestampString();
        }

        $current = $this->attributes[$column] ?? 0;
        $this->attributes[$column] = $current + ($method === 'increment' ? $amount : -$amount);

        foreach ($extra as $key => $value) {
            $this->attributes[$key] = $value;
        }

        $this->fireModelEvent('updating');

        $affected = static::getConnection()
            ->query()
            ->from($meta->table)
            ->where($meta->primaryKey, '=', $this->getKey())
            ->{$method}($column, $amount, $extra);

        foreach (array_merge([$column], array_keys($extra)) as $key) {
            $this->original[$key] = $this->attributes[$key] ?? null;
        }

        $this->fireModelEvent('updated');

        return $affected;
    }

    protected function performInsert(): bool
    {
        $meta = static::metadata();

        if ($meta->timestamps) {
            $now = $this->freshTimestampString();

            if (!array_key_exists($meta->createdAt, $this->attributes)) {
                $this->attributes[$meta->createdAt] = $now;
            }

            if (!array_key_exists($meta->updatedAt, $this->attributes)) {
                $this->attributes[$meta->updatedAt] = $now;
            }
        }

        $query = static::getConnection()->query()->from($meta->table);

        if ($meta->incrementing) {
            $id = $query->insertGetId($this->attributes, $meta->primaryKey);

            if ($id !== null && !array_key_exists($meta->primaryKey, $this->attributes)) {
                $this->attributes[$meta->primaryKey] = $id;
            }
        } else {
            if (!isset($this->attributes[$meta->primaryKey])) {
                $id = $this->newUniqueId();

                if ($id !== null) {
                    $this->attributes[$meta->primaryKey] = $id;
                }
            }

            $query->insert($this->attributes);
        }

        $this->exists = true;

        return true;
    }

    /**
     * Generate the primary key for a non-incrementing model on insert.
     *
     * Called only when #[PrimaryKey(..., incrementing: false)] and the key has
     * not been set. Override to return a UUID/ULID/etc.; returning null leaves
     * the key untouched.
     */
    public function newUniqueId(): mixed
    {
        return null;
    }

    protected function performUpdate(): bool
    {
        $meta = static::metadata();
        $key = $this->original[$meta->primaryKey] ?? $this->attributes[$meta->primaryKey] ?? null;

        if ($key === null) {
            return false;
        }

        $this->fireModelEvent('updating');

        // An explicitly assigned updated_at wins over the automatic one.
        if ($meta->timestamps && !$this->isDirty($meta->updatedAt)) {
            $this->attributes[$meta->updatedAt] = $this->freshTimestampString();
        }

        $dirty = $this->getDirty();

        if ($dirty === []) {
            return true;
        }

        // Filter by the key as loaded, so changing the key itself works.
        static::getConnection()
            ->query()
            ->from($meta->table)
            ->where($meta->primaryKey, '=', $key)
            ->update($dirty);

        $this->fireModelEvent('updated');

        return true;
    }

    public function delete(): bool
    {
        if (!$this->exists) {
            return false;
        }

        $meta = static::metadata();
        $this->fireModelEvent('deleting');

        // A soft-deleting model is only ever trashed by delete(), even when it
        // is already trashed; removing the row takes an explicit forceDelete().
        $result = $meta->softDeletes ? $this->runSoftDelete($meta) : $this->runDelete($meta);

        if ($result) {
            $this->fireModelEvent('deleted');
        }

        return $result;
    }

    protected function runDelete(Metadata $meta): bool
    {
        if (!array_key_exists($meta->primaryKey, $this->attributes)) {
            return false;
        }

        static::getConnection()
            ->query()
            ->from($meta->table)
            ->where($meta->primaryKey, '=', $this->attributes[$meta->primaryKey])
            ->delete();

        $this->exists = false;

        return true;
    }

    protected function runSoftDelete(Metadata $meta): bool
    {
        $time = $this->freshTimestampString();

        if (!array_key_exists($meta->primaryKey, $this->attributes)) {
            return false;
        }

        $this->attributes[$meta->deletedAt] = $time;

        $values = [$meta->deletedAt => $time];

        if ($meta->timestamps) {
            $this->attributes[$meta->updatedAt] = $time;
            $values[$meta->updatedAt] = $time;
        }

        static::getConnection()
            ->query()
            ->from($meta->table)
            ->where($meta->primaryKey, '=', $this->attributes[$meta->primaryKey])
            ->update($values);

        return true;
    }

    public function forceDelete(): bool
    {
        if (!$this->exists) {
            return false;
        }

        $this->fireModelEvent('forceDeleting');
        $this->fireModelEvent('deleting');

        $result = $this->runDelete(static::metadata());

        if ($result) {
            $this->fireModelEvent('deleted');
            $this->fireModelEvent('forceDeleted');
        }

        return $result;
    }

    public function restore(): bool
    {
        $meta = static::metadata();

        // Restoring a model that was never saved would INSERT it.
        if (!$meta->softDeletes || !$this->exists) {
            return false;
        }

        $this->attributes[$meta->deletedAt] = null;

        return $this->save();
    }

    public function trashed(): bool
    {
        $meta = static::metadata();

        return $meta->softDeletes && ($this->attributes[$meta->deletedAt] ?? null) !== null;
    }

    public function getDeletedAtColumn(): string
    {
        return static::metadata()->deletedAt;
    }

    public function freshTimestampString(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s');
    }

    /**
     * Hydrate a single model from a raw database row.
     *
     * @param array<string, mixed> $attributes
     */
    public static function newFromBuilder(array $attributes = []): static
    {
        $model = new static();
        $model->attributes = $attributes;
        $model->original = $attributes;
        $model->exists = true;

        if ($model->shouldFireModelEvent('retrieved')) {
            $model->fireModelEvent('retrieved');
        }

        return $model;
    }

    /**
     * Bulk hydration fast path.
     *
     * Creates one clean prototype and clones it per row. Cloning skips the
     * constructor and avoids a static method dispatch per row; $original and
     * $attributes share the row array through PHP copy-on-write.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<static>
     */
    public static function hydrateRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $prototype = new static();
        $fireRetrieved = $prototype->shouldFireModelEvent('retrieved');
        $models = [];

        foreach ($rows as $row) {
            $model = clone $prototype;
            $model->attributes = $row;
            $model->original = $row;
            $model->exists = true;

            if ($fireRetrieved) {
                $model->fireModelEvent('retrieved');
            }

            $models[] = $model;
        }

        return $models;
    }

    /* ---------------------------------------------------------------------
     * Serialization
     * ------------------------------------------------------------------ */

    /**
     * @return array<string, mixed>
     */
    public function attributesToArray(): array
    {
        $meta = static::metadata();
        $casts = $meta->casts;
        $accessors = $meta->accessors;
        $result = [];

        foreach ($this->attributes as $key => $value) {
            if (!$this->isVisibleAttribute($key, $meta)) {
                continue;
            }

            if (isset($accessors[$key])) {
                $value = $this->{$accessors[$key]}($value);
            } elseif ($value !== null && isset($casts[$key])) {
                $value = $this->castAttributeValue($casts[$key], $key, $value);
            }

            $result[$key] = is_object($value) ? $this->serializeValue($value) : $value;
        }

        foreach ($meta->appends as $key) {
            if (!$this->isVisibleAttribute($key, $meta)) {
                continue;
            }

            $result[$key] = $this->serializeValue($this->getAttribute($key));
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function relationsToArray(): array
    {
        $meta = static::metadata();
        $result = [];

        foreach ($this->relations as $name => $relation) {
            if (!$this->isVisibleAttribute($name, $meta)) {
                continue;
            }

            $result[$name] = $this->serializeValue($relation);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_merge($this->attributesToArray(), $this->relationsToArray());
    }

    protected function isVisibleAttribute(string $key, Metadata $meta): bool
    {
        // An explicit whitelist entry is shown; anything off the list is not.
        if ($this->visibleAttributes !== []) {
            return isset($this->visibleAttributes[$key]);
        }

        if (isset($this->unhiddenAttributes[$key])) {
            return true;
        }

        return !isset($this->hiddenAttributes[$key])
            && ($this->hiddenReplaced || !isset($meta->hiddenSet[$key]));
    }

    protected function serializeValue(mixed $value): mixed
    {
        if (!is_object($value)) {
            return $value;
        }

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if ($value instanceof Collection) {
            return $value->toArray();
        }

        if ($value instanceof self) {
            return $value->toArray();
        }

        return $value;
    }

    public function toJson(int $options = 0): string
    {
        return json_encode($this->toArray(), $options | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /* ---------------------------------------------------------------------
     * Magic / ArrayAccess
     * ------------------------------------------------------------------ */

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
        return array_key_exists($key, $this->attributes) || array_key_exists($key, $this->relations);
    }

    public function __unset(string $key): void
    {
        unset($this->attributes[$key], $this->relations[$key]);
    }

    public function __call(string $method, array $parameters): mixed
    {
        if (method_exists($this, $method)) {
            return $this->{$method}(...$parameters);
        }

        return $this->newQuery()->{$method}(...$parameters);
    }

    public static function __callStatic(string $method, array $parameters): mixed
    {
        return (new static())->{$method}(...$parameters);
    }

    /**
     * Iterate over the model attributes.
     *
     * Values are resolved through getAttribute(), so casts and accessors are
     * applied, making `foreach ($model as $key => $value)` behave like the
     * underlying database row.
     *
     * @return Traversable<string, mixed>
     */
    public function getIterator(): Traversable
    {
        $attributes = [];

        foreach ($this->attributes as $key => $_) {
            $attributes[$key] = $this->getAttribute($key);
        }

        return new ArrayIterator($attributes);
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->__isset((string) $offset);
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
        $this->__unset((string) $offset);
    }
}
