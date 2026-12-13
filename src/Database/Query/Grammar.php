<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Query;

use InvalidArgumentException;

/**
 * Compiles a Builder into a parameterized SQL string.
 *
 * Values are NEVER interpolated: every clause leaves a `?` placeholder and the
 * matching bindings are collected in getBindings() in the exact same order the
 * SQL is produced. This makes the prepared-statement cache effective.
 */
class Grammar
{
    protected string $quote = '"';

    public function __construct(protected string $driver = 'generic')
    {
    }

    public function getDriver(): string
    {
        return $this->driver;
    }

    /* ---------------------------------------------------------------------
     * Identifier wrapping
     * ------------------------------------------------------------------ */

    public function wrapTable(string $table): string
    {
        if (preg_match('/\s+as\s+/i', $table)) {
            [$real, $alias] = preg_split('/\s+as\s+/i', $table, 2);

            return $this->wrap($real).' as '.$this->wrap($alias);
        }

        return $this->wrap($table);
    }

    public function wrap(string $value): string
    {
        if ($value === '*') {
            return '*';
        }

        if (preg_match('/\s+as\s+/i', $value)) {
            [$real, $alias] = preg_split('/\s+as\s+/i', $value, 2);

            return $this->wrap($real).' as '.$this->wrap($alias);
        }

        // Raw expressions / function calls are passed through untouched.
        if (str_contains($value, '(')) {
            return $value;
        }

        if (str_contains($value, '.')) {
            $segments = explode('.', $value);
            $last = array_pop($segments);

            $wrapped = array_map(fn (string $segment): string => $this->quoteIdentifier($segment), $segments);
            $wrapped[] = $last === '*' ? '*' : $this->quoteIdentifier($last);

            return implode('.', $wrapped);
        }

        // Anything with whitespace that is not an alias is treated as raw.
        if (str_contains($value, ' ')) {
            return $value;
        }

        return $this->quoteIdentifier($value);
    }

    protected function quoteIdentifier(string $value): string
    {
        return $this->quote.str_replace($this->quote, $this->quote.$this->quote, $value).$this->quote;
    }

    /**
     * @param list<string> $columns
     */
    public function columnize(array $columns): string
    {
        $parts = [];

        foreach ($columns as $column) {
            $parts[] = $column instanceof Expression ? $column->value : $this->wrap($column);
        }

        return implode(', ', $parts);
    }

    /* ---------------------------------------------------------------------
     * SELECT
     * ------------------------------------------------------------------ */

    public function compileSelect(Builder $query): string
    {
        $columns = $query->columns === [] ? ['*'] : $query->columns;

        $sql = ($query->distinct ? 'select distinct ' : 'select ')
            .$this->columnize($columns)
            .' from '.$this->wrapTable((string) $query->table);

        $sql .= $this->compileJoins($query->joins);
        $sql .= $this->compileWheres($query->wheres);
        $sql .= $this->compileGroups($query->groups);
        $sql .= $this->compileHavings($query->havings);
        $sql .= $this->compileOrders($query->orders);
        $sql .= $this->compileLimit($query->limit);
        $sql .= $this->compileOffset($query->offset);

        return $sql;
    }

    public function compileWheres(array $wheres): string
    {
        $clauses = $this->whereClauses($wheres);

        return $clauses === '' ? '' : ' where '.$clauses;
    }

    public function whereClauses(array $wheres): string
    {
        $parts = [];

        foreach (array_values($wheres) as $index => $where) {
            $piece = $this->compileWhere($where);

            if ($piece === '') {
                continue;
            }

            $parts[] = $index === 0 ? $piece : (($where['boolean'] ?? 'and').' '.$piece);
        }

        return implode(' ', $parts);
    }

    protected function compileWhere(array $where): string
    {
        return match ($where['type']) {
            'basic' => $this->wrap($where['column']).' '.$where['operator'].' ?',
            'in' => $this->compileIn($where),
            'null' => $this->wrap($where['column']).' is '.($where['not'] ? 'not null' : 'null'),
            'between' => $this->wrap($where['column']).($where['not'] ? ' not between ' : ' between ').'? and ?',
            'column' => $this->wrap($where['first']).' '.$where['operator'].' '.$this->wrap($where['second']),
            'raw' => $where['sql'],
            'nested' => $this->compileNested($where),
            'exists' => ($where['not'] ? 'not exists ' : 'exists ').'('.$this->compileSelect($where['query']).')',
            default => throw new InvalidArgumentException('Unknown where type: '.$where['type']),
        };
    }

    protected function compileIn(array $where): string
    {
        if ($where['values'] === []) {
            return $where['not'] ? '1 = 1' : '1 = 0';
        }

        return $this->wrap($where['column'])
            .($where['not'] ? ' not in ' : ' in ')
            .'('.$this->parameterize($where['values']).')';
    }

    protected function compileNested(array $where): string
    {
        $clauses = $this->whereClauses($where['query']->wheres);

        if ($clauses === '') {
            $clauses = '1 = 1';
        }

        return '('.($where['not'] ? 'not ' : '').$clauses.')';
    }

    /**
     * @param list<mixed> $values
     */
    protected function parameterize(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    protected function compileJoins(array $joins): string
    {
        $sql = '';

        foreach ($joins as $join) {
            $clauses = [];

            foreach (array_values($join['wheres']) as $index => $where) {
                $second = array_key_exists('value', $where) ? '?' : $this->wrap($where['second']);
                $clause = $this->wrap($where['first']).' '.$where['operator'].' '.$second;
                $clauses[] = $index === 0 ? $clause : (($where['boolean'] ?? 'and').' '.$clause);
            }

            $sql .= ' '.$join['type'].' join '.$this->wrapTable($join['table']).' on '.implode(' ', $clauses);
        }

        return $sql;
    }

    protected function compileGroups(array $groups): string
    {
        return $groups === [] ? '' : ' group by '.$this->columnize($groups);
    }

    protected function compileHavings(array $havings): string
    {
        if ($havings === []) {
            return '';
        }

        $parts = [];

        foreach (array_values($havings) as $index => $having) {
            $clause = ($having['type'] ?? 'basic') === 'raw'
                ? $having['sql']
                : $this->wrap($having['column']).' '.$having['operator'].' ?';
            $parts[] = $index === 0 ? $clause : (($having['boolean'] ?? 'and').' '.$clause);
        }

        return ' having '.implode(' ', $parts);
    }

    protected function compileOrders(array $orders): string
    {
        if ($orders === []) {
            return '';
        }

        $parts = [];

        foreach ($orders as $order) {
            $parts[] = ($order['type'] ?? 'basic') === 'raw'
                ? $order['sql']
                : $this->wrap($order['column']).' '.$order['direction'];
        }

        return ' order by '.implode(', ', $parts);
    }

    protected function compileLimit(?int $limit): string
    {
        return $limit === null ? '' : ' limit '.$limit;
    }

    protected function compileOffset(?int $offset): string
    {
        return $offset === null ? '' : ' offset '.$offset;
    }
}
