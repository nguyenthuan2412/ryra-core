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

    public function getEager(): Collection
    {
        return $this->query->get();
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
    protected function getKeys(array $models): array
    {
        $key = Str::unqualify($this->localKey);
        $values = [];

        foreach ($models as $model) {
            $value = $this->attributeOf($model, $key);

            if ($value !== null) {
                $values[$value] = true;
            }
        }

        return array_keys($values);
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
