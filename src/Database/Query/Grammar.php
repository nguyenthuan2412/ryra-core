<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Query;

use InvalidArgumentException;
use RuntimeException;

/**
 * Compiles a Builder into parameterized SQL.
 *
 * Values are NEVER interpolated: every clause leaves a `?` placeholder and the
 * matching bindings are collected by the Builder in the order the SQL is
 * produced, which keeps the prepared-statement cache effective.
 *
 * This base class emits standard SQL. Everything that differs between engines
 * is a hook overridden by MySqlGrammar, PostgresGrammar and SqliteGrammar
 * (Strategy pattern): the Builder never checks the driver name, so supporting
 * a new engine means adding one Grammar subclass.
 *
 * Identifiers are always quoted. A string is never passed through as raw SQL;
 * use an Expression (DB::raw(), selectRaw(), whereRaw(), ...) for that.
 */
class Grammar
{
    protected string $quote = '"';

    protected string $tablePrefix = '';

    public function __construct(protected string $driver = 'generic')
    {
    }

    public function getDriver(): string
    {
        return $this->driver;
    }

    public function setTablePrefix(string $prefix): static
    {
        $this->tablePrefix = $prefix;

        return $this;
    }

    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    /* ---------------------------------------------------------------------
     * Identifier wrapping
     * ------------------------------------------------------------------ */

    /**
     * Quote a table name ("schema.table" and "table as alias" supported). The
     * connection's table prefix is added to the table and to its alias, so
     * qualified columns ("alias.column") resolve the same way.
     */
    public function wrapTable(string|Expression $table): string
    {
        if ($table instanceof Expression) {
            return $table->value;
        }

        if (preg_match('/^(.+?)\s+as\s+(.+)$/i', $table, $match) === 1) {
            return $this->wrapTable($match[1]).' as '.$this->quoteIdentifier($this->tablePrefix.trim($match[2]));
        }

        $segments = explode('.', trim($table));
        $last = array_key_last($segments);
        $segments[$last] = $this->tablePrefix.$segments[$last];

        return implode('.', array_map(fn (string $segment): string => $this->quoteIdentifier($segment), $segments));
    }

    /**
     * Quote a column reference: "column", "table.column", "table.*" or
     * "column as alias".
     */
    public function wrap(string|Expression $value): string
    {
        if ($value instanceof Expression) {
            return $value->value;
        }

        $value = trim($value);

        if ($value === '*') {
            return '*';
        }

        if (preg_match('/^(.+?)\s+as\s+(.+)$/i', $value, $match) === 1) {
            return $this->wrap($match[1]).' as '.$this->quoteIdentifier(trim($match[2]));
        }

        if (!str_contains($value, '.')) {
            return $this->quoteIdentifier($value);
        }

        $position = strrpos($value, '.');
        $column = substr($value, $position + 1);

        return $this->wrapTable(substr($value, 0, $position)).'.'
            .($column === '*' ? '*' : $this->quoteIdentifier($column));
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
        return implode(', ', array_map(fn (string|Expression $column): string => $this->wrap($column), $columns));
    }

    /**
     * Quote a string literal (for values that cannot be bound, such as JSON
     * paths and text-search configurations).
     */
    public function quoteString(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    /**
     * @param list<mixed> $values
     */
    public function parameterize(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /* ---------------------------------------------------------------------
     * SELECT
     * ------------------------------------------------------------------ */

    public function compileSelect(Builder $query): string
    {
        $sql = $this->compileSelectWithoutUnions($query);

        if ($query->unions === []) {
            return $sql;
        }

        $sql = $this->wrapUnionPart($sql, $query);

        foreach ($query->unions as $union) {
            $sql .= ' union'.($union['all'] ? ' all ' : ' ')
                .$this->wrapUnionPart($this->compileSelect($union['query']), $union['query']);
        }

        return $sql;
    }

    protected function compileSelectWithoutUnions(Builder $query): string
    {
        $columns = $query->columns === [] ? ['*'] : $query->columns;

        $sql = ($query->distinct ? 'select distinct ' : 'select ')
            .$this->columnize($columns)
            .' from '.$this->wrapTable($query->table ?? '');

        $sql .= $this->compileJoins($query->joins);
        $sql .= $this->compileWheres($query->wheres);
        $sql .= $this->compileGroups($query->groups);
        $sql .= $this->compileHavings($query->havings);
        $sql .= $this->compileOrders($query->orders);
        $sql .= $this->compileLimit($query->limit);
        $sql .= $this->compileOffset($query->offset);

        return $sql.$this->compileLock($query->lock, $query);
    }

    /**
     * A union member with its own ORDER BY / LIMIT must be parenthesized.
     */
    protected function wrapUnionPart(string $sql, Builder $query): string
    {
        return '('.$sql.')';
    }

    /**
     * @param array<string, mixed> $where
     */
    protected function compileBasicWhere(array $where): string
    {
        return $this->wrap($where['column']).' '.$where['operator'].' ?';
    }

    protected function compileLock(?string $lock, ?Builder $query = null): string
    {
        return $lock === null || $lock === '' ? '' : ' '.$lock;
    }

    public function compileWheres(array $wheres): string
    {
        $clauses = $this->whereClauses($wheres);

        return $clauses === '' ? '' : ' where '.$clauses;
    }

    public function whereClauses(array $wheres): string
    {
        $parts = [];

        foreach ($wheres as $where) {
            $piece = $this->compileWhere($where);

            if ($piece === '') {
                continue;
            }

            $parts[] = $parts === [] ? $piece : (($where['boolean'] ?? 'and').' '.$piece);
        }

        return implode(' ', $parts);
    }

    protected function compileWhere(array $where): string
    {
        return match ($where['type']) {
            'basic' => $this->compileBasicWhere($where),
            'in' => $this->compileIn($where),
            'in_sub' => $this->wrap($where['column']).($where['not'] ? ' not in ' : ' in ').'('.$where['sub'].')',
            'null' => $this->wrap($where['column']).' is '.($where['not'] ? 'not null' : 'null'),
            'between' => $this->wrap($where['column']).($where['not'] ? ' not between ' : ' between ').'? and ?',
            'column' => $this->wrap($where['first']).' '.$where['operator'].' '.$this->wrap($where['second']),
            'raw' => $where['sql'],
            'nested' => $this->compileNested($where),
            'exists' => ($where['not'] ? 'not exists ' : 'exists ').'('.$this->compileSelect($where['query']).')',
            'like' => $this->compileLike($where),
            'date', 'time', 'day', 'month', 'year' => $this->compileDatePart($where['type'], $this->wrap($where['column']))
                .' '.$where['operator'].' ?',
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

    protected function compileIntegerInRaw(array $where): string
    {
        if ($where['values'] === []) {
            return $where['not'] ? '1 = 1' : '1 = 0';
        }

        return $this->wrap($where['column'])
            .($where['not'] ? ' not in ' : ' in ')
            .'('.implode(', ', array_map('intval', $where['values'])).')';
    }

    /* ---------------------------------------------------------------------
     * Driver hooks: LIKE, dates, JSON, full text
     * ------------------------------------------------------------------ */

    /**
     * Standard LIKE; case sensitivity depends on the column collation.
     */
    protected function compileLike(array $where): string
    {
        return $this->wrap($where['column']).' '.($where['not'] ? 'not ' : '').'like ?';
    }

    /**
     * Binding for a LIKE pattern (a driver may need to rewrite it).
     */
    public function prepareLikeBinding(string $value, bool $caseSensitive): string
    {
        return $value;
    }

    /**
     * SQL expression extracting a date part ("date", "time", "day", "month",
     * "year") from an already-wrapped column.
     */
    protected function compileDatePart(string $type, string $column): string
    {
        return match ($type) {
            'date' => 'cast('.$column.' as date)',
            'time' => 'cast('.$column.' as time)',
            default => 'extract('.$type.' from '.$column.')',
        };
    }

    protected function compileJsonContains(array $where): string
    {
        throw $this->unsupported('JSON where clauses');
    }

    /**
     * @return list<mixed>
     */
    public function prepareJsonContainsBindings(mixed $value, ?string $path): array
    {
        return [json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    protected function compileJsonLength(array $where): string
    {
        throw $this->unsupported('JSON where clauses');
    }

    protected function compileJsonOverlaps(array $where): string
    {
        throw $this->unsupported('JSON where clauses');
    }

    /**
     * @return list<mixed>
     */
    public function prepareJsonOverlapsBindings(mixed $value): array
    {
        return [json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    /**
     * Portable fallback: a substring match on each column.
     */
    protected function compileFullText(array $where): string
    {
        $columns = array_map(fn (string $column): string => $this->wrap($column).' like ?', $where['columns']);

        return '('.implode(' or ', $columns).')';
    }

    /**
     * @param list<string> $columns
     * @param array<string, mixed> $options
     *
     * @return list<mixed>
     */
    public function prepareFullTextBindings(array $columns, string $value, array $options): array
    {
        return array_fill(0, count($columns), '%'.$value.'%');
    }

    /**
     * Dotted JSON path as a "$.a.b" string literal (MySQL / SQLite syntax).
     */
    protected function jsonPathLiteral(string $path): string
    {
        return $this->quoteString('$.'.$path);
    }

    /* ---------------------------------------------------------------------
     * Clauses
     * ------------------------------------------------------------------ */

    protected function compileJoins(array $joins): string
    {
        $sql = '';

        foreach ($joins as $join) {
            $table = $this->wrapTable($join['table']);

            if (($join['type'] ?? 'inner') === 'cross') {
                $sql .= ' cross join '.$table;
                continue;
            }

            $clauses = [];

            foreach ($join['wheres'] as $where) {
                $second = array_key_exists('value', $where) ? '?' : $this->wrap($where['second']);
                $clause = $this->wrap($where['first']).' '.$where['operator'].' '.$second;
                $clauses[] = $clauses === [] ? $clause : (($where['boolean'] ?? 'and').' '.$clause);
            }

            $sql .= ' '.$join['type'].' join '.$table.' on '.implode(' ', $clauses);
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

        foreach ($havings as $having) {
            $clause = match ($having['type'] ?? 'basic') {
                'raw' => $having['sql'],
                'between' => $this->wrap($having['column'])
                    .(($having['not'] ?? false) ? ' not between ' : ' between ').'? and ?',
                default => $this->wrap($having['column']).' '.$having['operator'].' ?',
            };

            $parts[] = $parts === [] ? $clause : (($having['boolean'] ?? 'and').' '.$clause);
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

    public function randomFunction(): string
    {
        return 'RANDOM()';
    }

    /* ---------------------------------------------------------------------
     * INSERT
     * ------------------------------------------------------------------ */

    /**
     * @param list<array<string, mixed>> $rows rows sharing the first row's columns
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function compileInsert(Builder $query, array $rows): array
    {
        $columns = array_keys($rows[0]);
        $values = [];
        $bindings = [];

        foreach ($rows as $row) {
            $cells = [];

            foreach ($columns as $column) {
                $value = $row[$column] ?? null;

                if ($value instanceof Expression) {
                    $cells[] = $value->value;
                } else {
                    $cells[] = '?';
                    $bindings[] = $value;
                }
            }

            $values[] = '('.implode(', ', $cells).')';
        }

        return [
            'insert into '.$this->wrapTable($query->table ?? '').' ('.$this->columnize($columns).') values '.implode(', ', $values),
            $bindings,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function compileInsertOrIgnore(Builder $query, array $rows): array
    {
        throw $this->unsupported('insertOrIgnore()');
    }

    /**
     * @param list<string> $columns
     */
    public function compileInsertUsing(Builder $query, array $columns, string $sql): string
    {
        return 'insert into '.$this->wrapTable($query->table ?? '').' ('.$this->columnize($columns).') '.$sql;
    }

    /**
     * @param list<string> $columns
     */
    public function compileInsertOrIgnoreUsing(Builder $query, array $columns, string $sql): string
    {
        throw $this->unsupported('insertOrIgnoreUsing()');
    }

    /**
     * Insert one row so that the new key can be read back. When
     * returnsInsertedId() is true the statement returns the key as a row
     * (e.g. "returning id"); otherwise PDO::lastInsertId() is used.
     *
     * @param array<string, mixed> $values
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function compileInsertGetId(Builder $query, array $values, ?string $keyColumn): array
    {
        return $this->compileInsert($query, [$values]);
    }

    public function returnsInsertedId(): bool
    {
        return false;
    }

    /**
     * Standard "on conflict" upsert (PostgreSQL and SQLite).
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $uniqueBy
     * @param array<int|string, mixed> $update column names, or column => value/Expression
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function compileUpsert(Builder $query, array $rows, array $uniqueBy, array $update): array
    {
        [$sql, $bindings] = $this->compileInsert($query, $rows);

        $sql .= ' on conflict ('.$this->columnize($uniqueBy).') ';

        if ($update === []) {
            return [$sql.'do nothing', $bindings];
        }

        $sets = [];

        foreach ($update as $key => $value) {
            if (is_int($key)) {
                $sets[] = $this->wrap($value).' = excluded.'.$this->wrap($value);
            } elseif ($value instanceof Expression) {
                $sets[] = $this->wrap($key).' = '.$value->value;
            } else {
                $sets[] = $this->wrap($key).' = ?';
                $bindings[] = $value;
            }
        }

        return [$sql.'do update set '.implode(', ', $sets), $bindings];
    }

    /* ---------------------------------------------------------------------
     * UPDATE / DELETE
     * ------------------------------------------------------------------ */

    /**
     * "update ... [join ...] set ... where ... [order by] [limit]" (MySQL
     * syntax). Engines that cannot join, order or limit an UPDATE override
     * this with compileUpdateByRowId().
     *
     * @param array<string, mixed> $values
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function compileUpdate(Builder $query, array $values): array
    {
        [$sets, $setBindings] = $this->compileUpdateColumns($values, false);

        $sql = 'update '.$this->wrapTable($query->table ?? '')
            .$this->compileJoins($query->joins)
            .' set '.$sets
            .$this->compileWheres($query->wheres)
            .$this->compileOrders($query->orders)
            .$this->compileLimit($query->limit);

        return [
            $sql,
            array_merge($query->getJoinBindings(), $setBindings, $query->getWhereBindings(), $query->bindings['order']),
        ];
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array{0: string, 1: list<mixed>}
     */
    protected function compileUpdateColumns(array $values, bool $unqualify): array
    {
        $sets = [];
        $bindings = [];

        foreach ($values as $column => $value) {
            $column = (string) $column;

            if ($unqualify && str_contains($column, '.')) {
                $column = substr($column, strrpos($column, '.') + 1);
            }

            if ($value instanceof Expression) {
                $sets[] = $this->wrap($column).' = '.$value->value;
            } else {
                $sets[] = $this->wrap($column).' = ?';
                $bindings[] = $value;
            }
        }

        return [implode(', ', $sets), $bindings];
    }

    /**
     * "delete from ... where ... [order by] [limit]"; joins are handled by
     * the engine-specific grammars.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function compileDelete(Builder $query): array
    {
        $sql = 'delete from '.$this->wrapTable($query->table ?? '')
            .$this->compileWheres($query->wheres)
            .$this->compileOrders($query->orders)
            .$this->compileLimit($query->limit);

        return [$sql, array_merge($query->getWhereBindings(), $query->bindings['order'])];
    }

    /**
     * UPDATE for engines whose UPDATE has no JOIN / ORDER BY / LIMIT
     * (PostgreSQL, SQLite): the rows are selected by their physical row id
     * ($rowId: "ctid" / "rowid") in a subquery that can use all three.
     *
     * @param array<string, mixed> $values
     *
     * @return array{0: string, 1: list<mixed>}
     */
    protected function compileUpdateByRowId(Builder $query, array $values, string $rowId): array
    {
        [$sets, $setBindings] = $this->compileUpdateColumns($values, true);
        $table = $this->wrapTable($query->table ?? '');

        if (!$this->needsRowIdSubquery($query)) {
            return [
                'update '.$table.' set '.$sets.$this->compileWheres($query->wheres),
                array_merge($setBindings, $query->getWhereBindings()),
            ];
        }

        [$sub, $subBindings] = $this->compileRowIdSubquery($query, $rowId);

        return [
            'update '.$table.' set '.$sets.' where '.$rowId.' in ('.$sub.')',
            array_merge($setBindings, $subBindings),
        ];
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    protected function compileDeleteByRowId(Builder $query, string $rowId): array
    {
        $table = $this->wrapTable($query->table ?? '');

        if (!$this->needsRowIdSubquery($query)) {
            return ['delete from '.$table.$this->compileWheres($query->wheres), $query->getWhereBindings()];
        }

        [$sub, $subBindings] = $this->compileRowIdSubquery($query, $rowId);

        return ['delete from '.$table.' where '.$rowId.' in ('.$sub.')', $subBindings];
    }

    protected function needsRowIdSubquery(Builder $query): bool
    {
        return $query->joins !== [] || $query->orders !== [] || $query->limit !== null;
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    protected function compileRowIdSubquery(Builder $query, string $rowId): array
    {
        $table = (string) $query->table;
        $alias = preg_match('/\s+as\s+(.+)$/i', $table, $match) === 1 ? trim($match[1]) : $table;

        $sql = 'select '.$this->wrapTable($alias).'.'.$rowId
            .' from '.$this->wrapTable($table)
            .$this->compileJoins($query->joins)
            .$this->compileWheres($query->wheres)
            .$this->compileOrders($query->orders)
            .$this->compileLimit($query->limit);

        return [$sql, array_merge($query->getJoinBindings(), $query->getWhereBindings(), $query->bindings['order'])];
    }

    /**
     * Statements (SQL => bindings) that empty a table and reset its
     * auto-increment counter, run in order.
     *
     * @return array<string, list<mixed>>
     */
    public function compileTruncate(Builder $query): array
    {
        return ['truncate table '.$this->wrapTable($query->table ?? '') => []];
    }

    /* ---------------------------------------------------------------------
     * Schema introspection
     * ------------------------------------------------------------------ */

    /**
     * Query returning a row when the (unprefixed) table exists.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function compileTableExists(string $table): array
    {
        return [
            'select 1 as found from information_schema.tables where table_name = ?',
            [$this->tablePrefix.$table],
        ];
    }

    protected function unsupported(string $feature): RuntimeException
    {
        return new RuntimeException($feature.' is not supported by the ['.$this->driver.'] grammar.');
    }
}
