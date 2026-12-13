<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Relations;

use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Support\Str;

final class BelongsTo extends Relation
{
    public function getResults(Model $parent): ?Model
    {
        $value = $parent->getAttribute(Str::unqualify($this->foreignKey));

        if ($value === null) {
            return null;
        }

        return $this->query->where($this->localKey, '=', $value)->first();
    }

    public function addEagerConstraints(array $models): void
    {
        $foreign = Str::unqualify($this->foreignKey);
        $values = [];

        foreach ($models as $model) {
            $value = $this->attributeOf($model, $foreign);

            if ($value !== null) {
                $values[$value] = true;
            }
        }

        $this->query->whereIn($this->localKey, array_keys($values));
    }

    public function match(array $models, Collection $results, string $relation): void
    {
        $owner = Str::unqualify($this->localKey);
        $dictionary = [];

        foreach ($results as $result) {
            $dictionary[$this->attributeOf($result, $owner)] = $result;
        }

        $foreign = Str::unqualify($this->foreignKey);

        foreach ($models as $model) {
            $this->setRelationOn($model, $relation, $dictionary[$this->attributeOf($model, $foreign)] ?? null);
        }
    }
}
