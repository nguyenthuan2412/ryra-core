<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Relations;

use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Support\Str;

final class HasOne extends Relation
{
    public function getResults(Model $parent): ?Model
    {
        $value = $parent->getAttribute(Str::unqualify($this->localKey));

        if ($value === null) {
            return null;
        }

        return $this->query->where($this->foreignKey, '=', $value)->first();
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

            if ($key !== null && !array_key_exists($key, $dictionary)) {
                $dictionary[$key] = $result;
            }
        }

        $local = Str::unqualify($this->localKey);

        foreach ($models as $model) {
            $this->setRelationOn($model, $relation, $this->fromDictionary($dictionary, $this->attributeOf($model, $local)) ?? null);
        }
    }
}
