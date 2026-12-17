<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Relations;

use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Support\Str;

final class HasOneThrough extends HasManyThrough
{
    public function getResults(Model $parent): ?Model
    {
        return parent::getResults($parent)->first();
    }

    public function match(array $models, Collection $results, string $relation): void
    {
        $dictionary = [];

        foreach ($results as $result) {
            $key = $result->pivot['laravel_through_key'] ?? null;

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
