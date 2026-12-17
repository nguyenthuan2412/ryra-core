<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Relations;

use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Support\Str;

final class MorphTo extends Relation
{
    /** @var list<Model|object> */
    private array $eagerModels = [];

    public function __construct(Model $parent, string $foreignKey, string $ownerKey, private readonly string $morphType)
    {
        parent::__construct($parent->newQuery(), $parent, $foreignKey, $ownerKey);
    }

    public function getResults(Model $parent): ?Model
    {
        $class = $parent->getAttribute($this->morphType);
        $id = $parent->getAttribute(Str::unqualify($this->foreignKey));

        if ($id === null || !self::isModelClass($class)) {
            return null;
        }

        $instance = new $class();

        return $instance->newQuery()
            ->where($instance->getTable().'.'.$this->localKey, '=', $id)
            ->first();
    }

    public function addEagerConstraints(array $models): void
    {
        $this->eagerModels = $models;
    }

    public function getEager(): Collection
    {
        $grouped = [];

        foreach ($this->eagerModels as $model) {
            $class = $this->attributeOf($model, $this->morphType);
            $id = $this->attributeOf($model, Str::unqualify($this->foreignKey));

            if ($id !== null && self::isModelClass($class)) {
                $grouped[$class][$id] = true;
            }
        }

        $results = [];

        foreach ($grouped as $class => $ids) {
            $instance = new $class();
            $related = $instance->newQuery()
                ->whereIn($instance->getTable().'.'.$this->localKey, array_keys($ids))
                ->get();

            foreach ($related as $row) {
                $results[] = $row;
            }
        }

        return new Collection($results);
    }

    public function match(array $models, Collection $results, string $relation): void
    {
        $dictionary = [];

        foreach ($results as $result) {
            $key = $result::class.'|'.$this->attributeOf($result, $this->localKey);
            $dictionary[$key] = $result;
        }

        foreach ($models as $model) {
            $class = $this->attributeOf($model, $this->morphType);
            $id = $this->attributeOf($model, Str::unqualify($this->foreignKey));
            $this->setRelationOn($model, $relation, $dictionary[$class.'|'.$id] ?? null);
        }
    }

    /**
     * The type column comes from the database: only instantiate it when it
     * names a Model subclass, never an arbitrary class.
     */
    private static function isModelClass(mixed $class): bool
    {
        return is_string($class) && $class !== '' && class_exists($class) && is_subclass_of($class, Model::class);
    }

    public function getQuery(): Builder
    {
        throw new \RuntimeException('MorphTo relations do not support query constraints.');
    }
}
