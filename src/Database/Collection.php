<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use DateTimeInterface;
use JsonSerializable;
use Ryra\Core\Collection\Collection as BaseCollection;

/**
 * Collection used for query results and relations.
 *
 * Built on top of the core collection so models, relations and plain arrays
 * all share the same fluent API. Only database-specific conveniences live here.
 *
 * @extends BaseCollection<int|string, mixed>
 */
class Collection extends BaseCollection
{
    /**
     * Find the first item matching the given key/value pair.
     */
    public function find(mixed $id, ?string $key = null): mixed
    {
        return $this->firstWhere($key ?? 'id', $id);
    }

    /**
     * Determine if the collection contains the given value.
     *
     * Single values keep the strict comparison the old database collection
     * used; a key/value pair falls back to the fluent lookup behaviour.
     */
    public function contains(mixed $key, mixed $value = null, bool $strict = false): bool
    {
        if (\func_num_args() === 1) {
            if (\is_callable($key)) {
                return parent::contains($key);
            }

            return \in_array($key, $this->all(), true);
        }

        return parent::contains($key, $value, $strict);
    }

    /**
     * Keep the database collection type when a fresh instance is requested.
     */
    public function collect(): static
    {
        return new static($this->all());
    }

    /**
     * Get the array representation of the collection.
     *
     * @return array<int|string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Recursively convert a single item to an array-safe value.
     */
    protected function itemToArray(mixed $item): mixed
    {
        if ($item instanceof Model) {
            return $item->toArray();
        }

        if ($item instanceof JsonSerializable) {
            return $item->jsonSerialize();
        }

        if ($item instanceof DateTimeInterface) {
            return $item->format('Y-m-d H:i:s');
        }

        return parent::itemToArray($item);
    }
}
