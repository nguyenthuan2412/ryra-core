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

    public function wrapTable(string|Expression $table): string
    {
        if ($table instanceof Expression) {
            return $table->value;
        }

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
     * @param list<string|Expression> $columns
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
        $table = $query->table;

        $sql = ($query->distinct ? 'select distinct ' : 'select ')
            .$this->columnize($columns)
            .' from '.($table instanceof Expression ? $table->value : $this->wrapTable((string) ($table ?? '')));

        $sql .= $this->compileJoins($query->joins);
        $sql .= $this->compileWheres($query->wheres);
        $sql .= $this->compileGroups($query->groups);
        $sql .= $this->compileHavings($query->havings);
        $sql .= $this->compileOrders($query->orders);
        $sql .= $this->compileLimit($query->limit);
        $sql .= $this->compileOffset($query->offset);
        $sql .= $this->compileUnions($query->unions ?? []);

        if (!empty($query->lock)) {
            $sql .= ' '.$query->lock;
        }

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
            'in_sub' => $this->wrap($where['column']).($where['not'] ? ' not in ' : ' in ').'('.$where['sub'].')',
            'null' => $this->wrap($where['column']).' is '.($where['not'] ? 'not null' : 'null'),
            'between' => $this->wrap($where['column']).($where['not'] ? ' not between ' : ' between ').'? and ?',
            'column' => $this->wrap($where['first']).' '.$where['operator'].' '.$this->wrap($where['second']),
            'raw' => $where['sql'],
            'nested' => $this->compileNested($where),
            'exists' => ($where['not'] ? 'not exists ' : 'exists ').'('.$this->compileSelect($where['query']).')',
            'like' => $this->compileLike($where),
            'date', 'time', 'day', 'month', 'year' => $this->compileDateWhere($where),
            'integer_in_raw' => $this->compileIntegerInRaw($where),
            'json_contains' => $this->compileJsonContains($where),
            'json_length' => $this->compileJsonLength($where),
            'json_overlaps' => $this->compileJsonOverlaps($where),
            'fulltext' => $this->compileFullText($where),
            'sub' => $this->wrap($where['column']).' '.$where['operator'].' ('.$where['sub'].')',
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

        return $where['not'] ? 'not ('.$clauses.')' : '('.$clauses.')';
    }

    protected function compileLike(array $where): string
    {
        $column = $this->wrap($where['column']);
        $caseSensitive = (bool) ($where['case_sensitive'] ?? false);
        $not = $where['not'] ? 'not ' : '';

        if ($this->driver === 'mysql') {
            return $column.' '.$not.'like'.($caseSensitive ? ' binary ' : ' ').'?';
        }

        if ($this->driver === 'pgsql') {
            return $column.' '.$not.($caseSensitive ? 'like' : 'ilike').' ?';
        }

        return $column.' '.$not.'like ?';
    }

    protected function compileDateWhere(array $where): string
    {
        $column = $this->wrap($where['column']);

        $expression = match ($this->driver) {
            'mysql' => match ($where['type']) {
                'date' => 'date('.$column.')',
                'time' => 'time('.$column.')',
                'day' => 'day('.$column.')',
                'month' => 'month('.$column.')',
                'year' => 'year('.$column.')',
            },
            'pgsql' => match ($where['type']) {
                'date' => 'cast('.$column.' as date)',
                'time' => 'cast('.$column.' as time)',
                'day' => 'extract(day from '.$column.')',
                'month' => 'extract(month from '.$column.')',
                'year' => 'extract(year from '.$column.')',
            },
            default => match ($where['type']) {
                'date' => "strftime('%Y-%m-%d', ".$column.')',
                'time' => "strftime('%H:%M:%S', ".$column.')',
                'day' => "cast(strftime('%d', ".$column.') as integer)',
                'month' => "cast(strftime('%m', ".$column.') as integer)',
                'year' => "cast(strftime('%Y', ".$column.') as integer)',
            },
        };

        return $expression.' '.$where['operator'].' ?';
    }

    protected function compileIntegerInRaw(array $where): string
    {
        $values = array_map('intval', $where['values']);

        if ($values === []) {
            return $where['not'] ? '1 = 1' : '1 = 0';
        }

        return $this->wrap($where['column'])
            .($where['not'] ? ' not in ' : ' in ')
            .'('.implode(', ', $values).')';
    }

    protected function compileJsonContains(array $where): string
    {
        $column = $this->wrap($where['column']);
        $path = $where['path'] ?? null;
        $not = $where['not'] ? 'not ' : '';

        if ($this->driver === 'mysql') {
            return $not.'json_contains('.$column.', ?'.($path !== null ? ', ?' : '').')';
        }

        if ($this->driver === 'pgsql') {
            $target = $path !== null
                ? $column."->'".str_replace("'", "''", $path)."'"
                : $column;

            return $not.'('.$target.' @> ?::jsonb)';
        }

        $subject = $path !== null
            ? "json_each({$column}, '$.{$path}')"
            : "json_each({$column})";

        if (!empty($where['values'])) {
            return $not.'exists (select 1 from '.$subject
                .' where json_each.value in ('.$this->parameterize($where['values']).'))';
        }

        return $not.'exists (select 1 from '.$subject.' where json_each.value = ?)';
    }

    protected function compileJsonLength(array $where): string
    {
        $column = $this->wrap($where['column']);
        $path = $where['path'] ?? null;

        $expression = match ($this->driver) {
            'mysql' => 'json_length('.$column.($path !== null ? ", '$.{$path}'" : '').')',
            'pgsql' => 'jsonb_array_length('.$column.'::jsonb'.($path !== null ? "->'".str_replace("'", "''", $path)."'" : '').')',
            default => 'json_array_length('.$column.($path !== null ? ", '$.{$path}'" : '').')',
        };

        return $expression.' '.$where['operator'].' ?';
    }

    protected function compileJsonOverlaps(array $where): string
    {
        $column = $this->wrap($where['column']);
        $not = $where['not'] ? 'not ' : '';

        if ($this->driver === 'mysql') {
            return $not.'json_overlaps('.$column.', ?)';
        }

        if ($this->driver === 'pgsql') {
            return $not.'exists (select 1 from jsonb_array_elements('.$column.'::jsonb) e, '
                .'jsonb_array_elements(?::jsonb) v where e = v)';
        }

        return $not.'exists (select 1 from json_each('.$column.') where json_each.value in ('
            .$this->parameterize($where['values'] ?? []).'))';
    }

    protected function compileFullText(array $where): string
    {
        $columns = array_map(fn (string $column): string => $this->wrap($column), (array) $where['columns']);
        $wrapped = implode(', ', $columns);

        if ($this->driver === 'mysql') {
            $mode = !empty($where['options']['boolean']) ? ' in boolean mode' : '';

            return 'match ('.$wrapped.') against (?'.$mode.')';
        }

        if ($this->driver === 'pgsql') {
            return 'to_tsvector('.$wrapped.') @@ plainto_tsquery(?)';
        }

        return '('.implode(' or ', array_map(
            static fn (string $column): string => $column.' like ?',
            $columns,
        )).')';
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
            $table = $join['table'];
            $tableSql = $table instanceof Expression ? $table->value : $this->wrapTable($table);

            if (($join['type'] ?? 'inner') === 'cross') {
                $sql .= ' cross join '.$tableSql;
                continue;
            }

            $clauses = [];

            foreach (array_values($join['wheres']) as $index => $where) {
                $second = array_key_exists('value', $where) ? '?' : $this->wrap($where['second']);
                $clause = $this->wrap($where['first']).' '.$where['operator'].' '.$second;
                $clauses[] = $index === 0 ? $clause : (($where['boolean'] ?? 'and').' '.$clause);
            }

            $sql .= ' '.$join['type'].' join '.$tableSql.' on '.implode(' ', $clauses);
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
            $type = $having['type'] ?? 'basic';

            $clause = match ($type) {
                'raw' => $having['sql'],
                'between' => $this->wrap($having['column'])
                    .(($having['not'] ?? false) ? ' not between ' : ' between ').'? and ?',
                default => $this->wrap($having['column']).' '.$having['operator'].' ?',
            };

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

    /**
     * @param list<array{query: Builder, all: bool}> $unions
     */
    protected function compileUnions(array $unions): string
    {
        $sql = '';

        foreach ($unions as $union) {
            $sql .= ' union'.($union['all'] ? ' all ' : ' ').$this->compileSelect($union['query']);
        }

        return $sql;
    }

    public function randomFunction(): string
    {
        return $this->driver === 'mysql' ? 'RAND()' : 'RANDOM()';
    }

    public function compileTruncate(Builder $query): string
    {
        $table = $query->table instanceof Expression
            ? $query->table->value
            : $this->wrapTable((string) ($query->table ?? ''));

        return $this->driver === 'sqlite' ? 'delete from '.$table : 'truncate table '.$table;
    }
}
