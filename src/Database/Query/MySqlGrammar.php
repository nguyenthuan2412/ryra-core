<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Query;

/**
 * MySQL / MariaDB dialect.
 */
final class MySqlGrammar extends Grammar
{
    protected string $quote = '`';

    public function __construct()
    {
        parent::__construct('mysql');
    }

    /**
     * LIKE follows the column collation (usually case-insensitive); a binary
     * pattern makes the comparison case-sensitive. CAST is used because the
     * "BINARY expr" operator is deprecated since MySQL 8.0.27.
     */
    protected function compileLike(array $where): string
    {
        $placeholder = ($where['case_sensitive'] ?? false) ? 'cast(? as binary)' : '?';

        return $this->wrap($where['column']).' '.($where['not'] ? 'not ' : '').'like '.$placeholder;
    }

    protected function compileDatePart(string $type, string $column): string
    {
        return $type.'('.$column.')';
    }

    protected function compileJsonContains(array $where): string
    {
        $path = $where['path'] ?? null;

        return ($where['not'] ? 'not ' : '')
            .'json_contains('.$this->wrap($where['column']).', ?'.($path !== null ? ', ?' : '').')';
    }

    public function prepareJsonContainsBindings(mixed $value, ?string $path): array
    {
        $bindings = [json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];

        if ($path !== null) {
            $bindings[] = '$.'.$path;
        }

        return $bindings;
    }

    protected function compileJsonLength(array $where): string
    {
        $path = $where['path'] ?? null;

        return 'json_length('.$this->wrap($where['column']).($path !== null ? ', '.$this->jsonPathLiteral($path) : '').')'
            .' '.$where['operator'].' ?';
    }

    protected function compileJsonOverlaps(array $where): string
    {
        return ($where['not'] ? 'not ' : '').'json_overlaps('.$this->wrap($where['column']).', ?)';
    }

    /**
     * Requires a FULLTEXT index on the columns.
     */
    protected function compileFullText(array $where): string
    {
        $mode = !empty($where['options']['boolean']) ? ' in boolean mode' : '';

        return 'match ('.$this->columnize($where['columns']).') against (?'.$mode.')';
    }

    public function prepareFullTextBindings(array $columns, string $value, array $options): array
    {
        return [$value];
    }

    public function randomFunction(): string
    {
        return 'RAND()';
    }

    public function compileInsertOrIgnore(Builder $query, array $rows): array
    {
        [$sql, $bindings] = $this->compileInsert($query, $rows);

        return [(string) preg_replace('/^insert into /', 'insert ignore into ', $sql, 1), $bindings];
    }

    public function compileInsertOrIgnoreUsing(Builder $query, array $columns, string $sql): string
    {
        return (string) preg_replace('/^insert into /', 'insert ignore into ', $this->compileInsertUsing($query, $columns, $sql), 1);
    }

    /**
     * "on duplicate key update". MySQL >= 8.0.19 uses a row alias; VALUES()
     * (deprecated there) is kept for MariaDB and older servers.
     */
    public function compileUpsert(Builder $query, array $rows, array $uniqueBy, array $update): array
    {
        [$sql, $bindings] = $this->compileInsert($query, $rows);

        $alias = $this->supportsRowAlias($query) ? 'ryra_upsert_alias' : null;

        if ($alias !== null) {
            $sql .= ' as '.$this->quoteIdentifier($alias);
        }

        $sets = [];

        foreach ($update as $key => $value) {
            if (is_int($key)) {
                $column = $this->wrap($value);
                $sets[] = $column.' = '.($alias !== null ? $this->quoteIdentifier($alias).'.'.$column : 'values('.$column.')');
            } elseif ($value instanceof Expression) {
                $sets[] = $this->wrap($key).' = '.$value->value;
            } else {
                $sets[] = $this->wrap($key).' = ?';
                $bindings[] = $value;
            }
        }

        // Nothing to update ("do nothing"): a self-assignment is a no-op that,
        // unlike INSERT IGNORE, still reports other errors.
        // The right-hand side is table-qualified: with a row alias a bare
        // column name would be ambiguous.
        if ($sets === []) {
            $column = $this->quoteIdentifier((string) ($uniqueBy[0] ?? array_key_first($rows[0])));
            $sets[] = $column.' = '.$this->wrapTable((string) $query->table).'.'.$column;
        }

        return [$sql.' on duplicate key update '.implode(', ', $sets), $bindings];
    }

    private function supportsRowAlias(Builder $query): bool
    {
        return !$this->isMariaDb($query)
            && version_compare($query->getConnection()->serverVersion(), '8.0.19', '>=');
    }

    /**
     * MariaDB speaks the MySQL protocol (driver "mysql") but its dialect
     * differs: no "for share", no alias in single-table DELETE, no row alias.
     */
    private function isMariaDb(Builder $query): bool
    {
        return str_contains(strtolower($query->getConnection()->serverVersion()), 'mariadb');
    }

    /**
     * "for share" is MySQL 8 syntax; MariaDB (and MySQL 5.7) only know
     * "lock in share mode", which MySQL 8 still accepts.
     */
    protected function compileLock(?string $lock, ?Builder $query = null): string
    {
        if ($lock !== null && strtolower(trim($lock)) === 'for share' && $query !== null
            && ($this->isMariaDb($query) || version_compare($query->getConnection()->serverVersion(), '8.0.1', '<'))) {
            return ' lock in share mode';
        }

        return parent::compileLock($lock, $query);
    }

    /**
     * MySQL supports "delete t from t join ..."; ORDER BY / LIMIT are only
     * allowed without joins (base syntax).
     */
    public function compileDelete(Builder $query): array
    {
        $table = (string) $query->table;
        $hasAlias = preg_match('/\s+as\s+(.+)$/i', $table, $match) === 1;
        $alias = $hasAlias ? trim($match[1]) : $table;

        // Without joins the single-table form is used (it allows ORDER BY /
        // LIMIT). A table alias there is MySQL >= 8.0.16 only, so an aliased
        // delete without ORDER BY / LIMIT uses the portable multi-table form
        // "delete a from t as a" (MySQL 5.7+, MariaDB).
        if ($query->joins === [] && (!$hasAlias || $query->orders !== [] || $query->limit !== null)) {
            return parent::compileDelete($query);
        }

        $sql = 'delete '.$this->wrapTable($alias).' from '.$this->wrapTable($table)
            .$this->compileJoins($query->joins)
            .$this->compileWheres($query->wheres);

        return [$sql, array_merge($query->getJoinBindings(), $query->getWhereBindings())];
    }

    public function compileTableExists(string $table): array
    {
        return [
            'select 1 as found from information_schema.tables '
            ."where table_schema = database() and table_name = ? and table_type = 'BASE TABLE'",
            [$this->tablePrefix.$table],
        ];
    }
}
