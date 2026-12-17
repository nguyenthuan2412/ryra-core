<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Relations;

use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Support\Str;

class MorphMany extends Relation
{
    protected string $morphType;

    protected string $morphClass;

    public function __construct(
        Builder $query,
        Model $parent,
        string $foreignKey,
        string $localKey,
        string $morphType,
        string $morphClass,
    ) {
        parent::__construct($query, $parent, $foreignKey, $localKey);

        $this->morphType = $morphType;
        $this->morphClass = $morphClass;

        $this->query->where($this->morphType, '=', $this->morphClass);
    }

    public function getResults(Model $parent): mixed
    {
        $value = $parent->getAttribute(Str::unqualify($this->localKey));

        if ($value === null) {
            return new Collection();
        }

        return $this->query->where($this->foreignKey, '=', $value)->get();
    }

    public function addEagerConstraints(array $models): void
    {
        $this->whereInKeys($this->foreignKey, $this->getKeys($models));
    }

    public function match(array $models, Collection $results, string $relation): void
    {
        $foreign = Str::unqualify($this->foreignKey);
        $dictionary = [];

        foreach ($results as $result) {
            $key = $this->attributeOf($result, $foreign);

            if ($key !== null) {
                $dictionary[$key][] = $result;
            }
        }

        $local = Str::unqualify($this->localKey);

        foreach ($models as $model) {
            $this->setRelationOn(
                $model,
                $relation,
                new Collection($this->fromDictionary($dictionary, $this->attributeOf($model, $local)) ?? []),
            );
        }
    }
}
