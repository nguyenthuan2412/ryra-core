<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Relations;

use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Support\Str;

/**
 * Base relation. Relations own a pre-configured Builder and know how to:
 *   - lazily fetch results for a single parent (getResults),
 *   - constrain a batch query for eager loading (addEagerConstraints),
 *   - distribute batch results back onto parents (match).
 */
abstract class Relation
{
    protected Builder $query;

    protected Model $parent;

    protected string $foreignKey;

    protected string $localKey;

    public function __construct(Builder $query, Model $parent, string $foreignKey, string $localKey)
    {
        $this->query = $query;
        $this->parent = $parent;
        $this->foreignKey = $foreignKey;
        $this->localKey = $localKey;
    }

    abstract public function getResults(Model $parent): mixed;

    /**
     * @param list<Model> $models
     */
    abstract public function addEagerConstraints(array $models): void;

    /**
     * @param list<Model> $models
     */
    abstract public function match(array $models, Collection $results, string $relation): void;

    /**
     * Set by whereInKeys() when the parents have no key to look up: the
     * eager query would match nothing, so it is not run at all.
     */
    protected bool $eagerKeysEmpty = false;

    /**
     * True when addEagerConstraints() found no parent key: the eager query
     * must not run (it would have no key constraint at all).
     */
    public function hasNoEagerKeys(): bool
    {
        return $this->eagerKeysEmpty;
    }

    public function getEager(): Collection
    {
        if ($this->eagerKeysEmpty) {
            return new Collection();
        }

        return $this->query->get();
    }

    /**
     * Constrain the eager query to the given keys. Integer keys are inlined
     * (whereIntegerInRaw): a large eager load would otherwise exceed the
     * engine's bound-parameter limit (65535 on MySQL/PostgreSQL, 32766 on
     * SQLite) and integers cannot carry SQL.
     *
     * @param list<mixed> $keys
     */
    protected function whereInKeys(string $column, array $keys): void
    {
        if ($keys === []) {
            $this->eagerKeysEmpty = true;

            return;
        }

        foreach ($keys as $key) {
            if (!is_int($key)) {
                $this->query->whereIn($column, $keys);

                return;
            }
        }

        $this->query->whereIntegerInRaw($column, $keys);
    }

    public function getQuery(): Builder
    {
        return $this->query;
    }

    public function getForeignKey(): string
    {
        return $this->foreignKey;
    }

    public function getLocalKey(): string
    {
        return $this->localKey;
    }

    public function getParent(): Model
    {
        return $this->parent;
    }

    /**
     * Collect unique parent key values for whereIn() during eager loading.
     *
     * @param list<Model> $models
     *
     * @return list<mixed>
     */
    protected function getKeys(array $models, ?string $attribute = null): array
    {
        $key = Str::unqualify($attribute ?? $this->localKey);
        $values = [];

        foreach ($models as $model) {
            $value = $this->attributeOf($model, $key);

            // Keep the original value (array keys would turn "5" into 5).
            if ($value !== null && (is_int($value) || is_string($value))) {
                $values[$value] ??= $value;
            } elseif ($value !== null) {
                $values[(string) $value] ??= $value;
            }
        }

        return array_values($values);
    }

    /**
     * Look up matched results by a parent's key; a null key matches nothing.
     *
     * @param array<array-key, mixed> $dictionary
     */
    protected function fromDictionary(array $dictionary, mixed $key): mixed
    {
        if ($key === null || is_array($key) || (is_object($key) && !$key instanceof \Stringable)) {
            return null;
        }

        return $dictionary[is_int($key) ? $key : (string) $key] ?? null;
    }

    /**
     * Read an attribute from either a Model or a typed DTO.
     */
    protected function attributeOf(mixed $item, string $key): mixed
    {
        if ($item instanceof Model) {
            return $item->getAttribute($key);
        }

        if (is_object($item) && property_exists($item, $key)) {
            return isset($item->{$key}) ? $item->{$key} : null;
        }

        return null;
    }

    /**
     * Assign a relation onto a Model or a typed DTO.
     */
    protected function setRelationOn(object $item, string $relation, mixed $value): void
    {
        if ($item instanceof Model) {
            $item->setRelation($relation, $value);

            return;
        }

        if (!property_exists($item, $relation)) {
            throw new \RuntimeException(
                'DTO '.$item::class.' must declare a public $'.$relation.' property for the relation.'
            );
        }

        if ($value instanceof Collection) {
            $value = $value->all();
        }

        $item->{$relation} = $value;
    }
}
