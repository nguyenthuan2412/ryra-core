<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Relations;

use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Support\Str;

/**
 * Has-many-through relation (e.g. User -> Post -> Comment).
 *
 * The intermediate key is selected as `laravel_through_key` and then moved into
 * Model::$pivot so it never leaks into the serialized output.
 */
class HasManyThrough extends Relation
{
    protected string $throughTable;

    protected string $firstKey;

    protected string $secondKey;

    protected string $secondLocalKey;

    protected string $relatedTable;

    public function getThroughTable(): string
    {
        return $this->throughTable;
    }

    public function getFirstKey(): string
    {
        return $this->firstKey;
    }

    public function getSecondKey(): string
    {
        return $this->secondKey;
    }

    public function getSecondLocalKey(): string
    {
        return $this->secondLocalKey;
    }

    public function getRelatedTable(): string
    {
        return $this->relatedTable;
    }

    public function __construct(
        Builder $query,
        Model $parent,
        string $throughTable,
        string $firstKey,
        string $secondKey,
        string $localKey,
        string $secondLocalKey,
    ) {
        parent::__construct($query, $parent, $firstKey, $localKey);

        $this->throughTable = $throughTable;
        $this->firstKey = $firstKey;
        $this->secondKey = $secondKey;
        $this->secondLocalKey = $secondLocalKey;
        $this->relatedTable = $query->getModel()?->getTable() ?? (string) $query->table;

        $this->addConstraints();
    }

    private function addConstraints(): void
    {
        $this->query
            ->select($this->relatedTable.'.*')
            ->addSelect($this->throughTable.'.'.$this->firstKey.' as laravel_through_key')
            ->join(
                $this->throughTable,
                $this->throughTable.'.'.$this->secondLocalKey,
                '=',
                $this->relatedTable.'.'.$this->secondKey,
            );
    }

    public function getResults(Model $parent): mixed
    {
        $value = $parent->getAttribute(Str::unqualify($this->localKey));

        if ($value === null) {
            return new Collection();
        }

        return $this->hydrateThrough(
            $this->query->where($this->throughTable.'.'.$this->firstKey, '=', $value)->get()
        );
    }

    public function addEagerConstraints(array $models): void
    {
        $this->whereInKeys($this->throughTable.'.'.$this->firstKey, $this->getKeys($models));
    }

    public function getEager(): Collection
    {
        return $this->hydrateThrough(parent::getEager());
    }

    public function match(array $models, Collection $results, string $relation): void
    {
        $dictionary = [];

        foreach ($results as $result) {
            $key = $result->pivot['laravel_through_key'] ?? null;

            if ($key !== null) {
                $dictionary[$key][] = $result;
            }
        }

        $local = Str::unqualify($this->localKey);

        foreach ($models as $model) {
            $model->setRelation(
                $relation,
                new Collection($this->fromDictionary($dictionary, $model->getAttribute($local)) ?? []),
            );
        }
    }

    protected function hydrateThrough(Collection $results): Collection
    {
        // Always models: the related query is a model query and asClass()
        // rejects through-relations.
        foreach ($results as $result) {
            $attributes = $result->getAttributes();

            if (array_key_exists('laravel_through_key', $attributes)) {
                $result->pivot = ['laravel_through_key' => $attributes['laravel_through_key']];
                unset($attributes['laravel_through_key']);
                $result->setRawAttributes($attributes, true);
            }
        }

        return $results;
    }
}
