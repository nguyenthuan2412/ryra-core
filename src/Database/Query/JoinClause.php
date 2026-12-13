<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Query;

/**
 * Fluent join condition builder used by closures passed to Builder::join().
 *
 * $query->join('posts', function (JoinClause $join) {
 *     $join->on('posts.user_id', '=', 'users.id')
 *          ->where('posts.published', '=', 1);
 * });
 */
final class JoinClause
{
    /** @var list<array<string, mixed>> */
    public array $wheres = [];

    /** @var list<mixed> */
    public array $bindings = [];

    public function __construct(
        public readonly string $table,
        public readonly string $type = 'inner',
    ) {
    }

    public function on(string $first, string $operator, string $second): self
    {
        $this->wheres[] = [
            'first' => $first,
            'operator' => $operator,
            'second' => $second,
            'boolean' => 'and',
        ];

        return $this;
    }

    public function orOn(string $first, string $operator, string $second): self
    {
        $this->wheres[] = [
            'first' => $first,
            'operator' => $operator,
            'second' => $second,
            'boolean' => 'or',
        ];

        return $this;
    }

    public function where(string $column, string $operator, mixed $value): self
    {
        $this->wheres[] = [
            'first' => $column,
            'operator' => $operator,
            'second' => '?',
            'boolean' => 'and',
            'value' => $value,
        ];
        $this->bindings[] = $value;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'table' => $this->table,
            'type' => $this->type,
            'wheres' => $this->wheres,
            'bindings' => $this->bindings,
        ];
    }
}
