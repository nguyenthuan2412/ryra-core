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
 *
 * Operators are validated against the Operators whitelist because they are
 * written into the SQL verbatim.
 */
final class JoinClause
{
    /** @var list<array<string, mixed>> */
    public array $wheres = [];

    /** @var list<mixed> */
    public array $bindings = [];

    public readonly string $type;

    public function __construct(
        public readonly string $table,
        string $type = 'inner',
    ) {
        $this->type = self::validateType($type);
    }

    public static function validateType(string $type): string
    {
        $normalized = strtolower(trim($type));

        if (!in_array($normalized, ['inner', 'left', 'right', 'cross', 'full', 'full outer', 'left outer', 'right outer'], true)) {
            throw new \InvalidArgumentException('Illegal join type ['.$type.'].');
        }

        return $normalized;
    }

    /**
     * on('a.id', '=', 'b.a_id') or on('a.id', 'b.a_id').
     */
    public function on(string $first, string $operator, ?string $second = null, string $boolean = 'and'): self
    {
        if ($second === null) {
            $second = $operator;
            $operator = '=';
        }

        $this->wheres[] = [
            'first' => $first,
            'operator' => Operators::validate($operator),
            'second' => $second,
            'boolean' => $boolean === 'or' ? 'or' : 'and',
        ];

        return $this;
    }

    public function orOn(string $first, string $operator, ?string $second = null): self
    {
        return $this->on($first, $operator, $second, 'or');
    }

    /**
     * where('posts.published', '=', 1) or where('posts.published', 1).
     */
    public function where(string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): self
    {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        $this->wheres[] = [
            'first' => $column,
            'operator' => Operators::validate($operator),
            'second' => '?',
            'boolean' => $boolean === 'or' ? 'or' : 'and',
            'value' => $value,
        ];
        $this->bindings[] = $value;

        return $this;
    }

    public function orWhere(string $column, mixed $operator, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            return $this->where($column, '=', $operator, 'or');
        }

        return $this->where($column, $operator, $value, 'or');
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
