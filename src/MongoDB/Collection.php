<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB;

use Ryra\Core\Database\Collection as BaseCollection;
use Ryra\Core\MongoDB\Model\Model;

/**
 * Collection returned by MongoDB query builders.
 */
class Collection extends BaseCollection
{
    public function find(mixed $id, ?string $key = null): mixed
    {
        $key ??= '_id';
        $item = $this->firstWhere($key, $id);

        if ($item !== null) {
            return $item;
        }

        // ObjectId values are objects; allow finding them by their hex string.
        foreach ($this->all() as $candidate) {
            $value = match (true) {
                $candidate instanceof Model => $candidate->getAttribute($key),
                is_array($candidate) => $candidate[$key] ?? null,
                $candidate instanceof \ArrayAccess => $candidate[$key] ?? null,
                default => null,
            };

            if (
                is_object($value)
                && (method_exists($value, '__toString') || $value instanceof \Stringable)
                && (string) $value === (string) $id
            ) {
                return $candidate;
            }
        }

        return null;
    }

    protected function itemToArray(mixed $item): mixed
    {
        if ($item instanceof Model) {
            return $item->toArray();
        }

        return parent::itemToArray($item);
    }
}
