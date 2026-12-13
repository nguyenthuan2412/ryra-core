<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use ArrayAccess;
use ArrayIterator;
use Countable;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

/**
 * Minimal, allocation-light collection used for query results and relations.
 * Deliberately avoids the huge API surface (and memory footprint) of a generic
 * collection library while keeping the helpers people actually use.
 *
 * @implements ArrayAccess<int|string, mixed>
 * @implements IteratorAggregate<int|string, mixed>
 */
final class Collection implements ArrayAccess, IteratorAggregate, Countable, JsonSerializable
{
    /**
     * @param array<int|string, mixed> $items
     */
    public function __construct(private array $items = [])
    {
    }

    /**
     * @param array<int|string, mixed> $items
     */
    public static function make(array $items = []): self
    {
        return new self($items);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function all(): array
    {
        return $this->items;
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function isNotEmpty(): bool
    {
        return $this->items !== [];
    }

    public function first(?callable $callback = null): mixed
    {
        foreach ($this->items as $item) {
            if ($callback === null || $callback($item)) {
                return $item;
            }
        }

        return null;
    }

    public function last(?callable $callback = null): mixed
    {
        if ($callback === null) {
            return $this->items === [] ? null : end($this->items);
        }

        $found = null;

        foreach ($this->items as $item) {
            if ($callback($item)) {
                $found = $item;
            }
        }

        return $found;
    }

    public function firstWhere(string $key, mixed $value): mixed
    {
        return $this->first(static fn (mixed $item): bool => self::dataGetStatic($item, $key) == $value);
    }

    public function find(mixed $id, ?string $key = null): mixed
    {
        $key ??= 'id';

        return $this->first(static fn (mixed $item): bool => self::dataGetStatic($item, $key) == $id);
    }

    public function map(callable $callback): self
    {
        return new self(array_map($callback, $this->items));
    }

    public function filter(?callable $callback = null): self
    {
        return new self(array_filter($this->items, $callback));
    }

    public function each(callable $callback): self
    {
        foreach ($this->items as $key => $item) {
            if ($callback($item, $key) === false) {
                break;
            }
        }

        return $this;
    }

    public function pluck(string $value, ?string $key = null): array
    {
        $results = [];

        foreach ($this->items as $item) {
            $itemValue = self::dataGetStatic($item, $value);

            if ($key === null) {
                $results[] = $itemValue;
            } else {
                $results[self::dataGetStatic($item, $key)] = $itemValue;
            }
        }

        return $results;
    }

    public function keyBy(string $key): self
    {
        $results = [];

        foreach ($this->items as $item) {
            $results[self::dataGetStatic($item, $key)] = $item;
        }

        return new self($results);
    }

    public function contains(mixed $value): bool
    {
        return in_array($value, $this->items, true);
    }

    public function push(mixed $value): self
    {
        $this->items[] = $value;

        return $this;
    }

    /**
     * @param iterable<array-key, mixed> $items
     */
    public function merge(iterable $items): self
    {
        foreach ($items as $key => $value) {
            if (is_int($key)) {
                $this->items[] = $value;
            } else {
                $this->items[$key] = $value;
            }
        }

        return $this;
    }

    public function values(): self
    {
        return new self(array_values($this->items));
    }

    /**
     * @return list<int|string>
     */
    public function keys(): array
    {
        return array_keys($this->items);
    }

    public function sortBy(string $key, bool $descending = false): self
    {
        $items = $this->items;

        uasort($items, static function (mixed $a, mixed $b) use ($key): int {
            return self::dataGetStatic($a, $key) <=> self::dataGetStatic($b, $key);
        });

        if ($descending) {
            $items = array_reverse($items, true);
        }

        return new self($items);
    }

    public function sum(?string $key = null): float|int
    {
        $total = 0;

        foreach ($this->items as $item) {
            $total += $key === null ? (float) $item : (float) self::dataGetStatic($item, $key);
        }

        return $total;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function toArray(): array
    {
        return array_map(static function (mixed $item): mixed {
            if ($item instanceof Model) {
                return $item->toArray();
            }

            if ($item instanceof self) {
                return $item->toArray();
            }

            if ($item instanceof JsonSerializable) {
                return $item->jsonSerialize();
            }

            if ($item instanceof \DateTimeInterface) {
                return $item->format('Y-m-d H:i:s');
            }

            return $item;
        }, $this->items);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->items[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->items[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->items[] = $value;
        } else {
            $this->items[$offset] = $value;
        }
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->items[$offset]);
    }

    protected static function dataGetStatic(mixed $item, string $key): mixed
    {
        if ($item instanceof Model) {
            return $item->getAttribute($key);
        }

        if (is_array($item)) {
            return $item[$key] ?? null;
        }

        if (is_object($item)) {
            return $item->{$key} ?? null;
        }

        return null;
    }
}
