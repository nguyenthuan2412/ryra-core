<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Relations;

use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Support\Str;

final class HasMany extends Relation
{
    public function getResults(Model $parent): Collection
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
