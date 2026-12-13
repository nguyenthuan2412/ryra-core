<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use IteratorAggregate;
use JsonSerializable;
use Traversable;

/**
 * Lightweight paginator returned by Builder::paginate().
 *
 * @implements IteratorAggregate<int|string, mixed>
 */
final class Paginator implements IteratorAggregate, JsonSerializable
{
    public function __construct(
        public readonly Collection $items,
        public readonly int $total,
        public readonly int $perPage,
        public readonly int $currentPage,
    ) {
    }

    public function count(): int
    {
        return $this->items->count();
    }

    public function lastPage(): int
    {
        if ($this->perPage <= 0) {
            return 1;
        }

        return max(1, (int) ceil($this->total / $this->perPage));
    }

    public function hasMorePages(): bool
    {
        return $this->currentPage < $this->lastPage();
    }

    public function isEmpty(): bool
    {
        return $this->items->isEmpty();
    }

    public function getIterator(): Traversable
    {
        return $this->items->getIterator();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'data' => $this->items->toArray(),
            'total' => $this->total,
            'per_page' => $this->perPage,
            'current_page' => $this->currentPage,
            'last_page' => $this->lastPage(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
