<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Query;

/**
 * SQLite dialect.
 */
final class SqliteGrammar extends Grammar
{
    protected string $quote = '"';

    public function __construct()
    {
        parent::__construct('sqlite');
    }

    /**
     * SQLite rejects parenthesized union members, so a member that needs its
     * own ORDER BY / LIMIT becomes a derived table.
     */
    protected function wrapUnionPart(string $sql, Builder $query): string
    {
        $needsWrap = $query->orders !== [] || $query->limit !== null || $query->offset !== null;

        return $needsWrap ? 'select * from ('.$sql.')' : $sql;
    }

    /**
     * SQLite has no row locks (the transaction locks the database), so
     * "for update" / "for share" are dropped instead of being a syntax error.
     */
    protected function compileLock(?string $lock, ?Builder $query = null): string
    {
        return '';
    }

    /**
     * LIKE ignores (ASCII) case in SQLite; GLOB is the case-sensitive form.
     * SQLite has no default LIKE escape character while MySQL and PostgreSQL
     * use a backslash: "escape '\'" gives "a\_b" the same meaning everywhere.
     */
    protected function compileLike(array $where): string
    {
        $not = $where['not'] ? 'not ' : '';

        if ($where['case_sensitive'] ?? false) {
            return $this->wrap($where['column']).' '.$not.'glob ?';
        }

        return $this->wrap($where['column']).' '.$not.'like ? escape \'\\\'';
    }

    protected function compileBasicWhere(array $where): string
    {
        $sql = parent::compileBasicWhere($where);

        return in_array(strtolower((string) $where['operator']), ['like', 'not like'], true)
            ? $sql.' escape \'\\\''
            : $sql;
    }

    /**
     * Convert a LIKE pattern (backslash escapes) to the equivalent GLOB
     * pattern when needed.
     */
    public function prepareLikeBinding(string $value, bool $caseSensitive): string
    {
        if (!$caseSensitive) {
            return $value;
        }

        $glob = '';
        $length = strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];

            if ($char === '\\' && $i + 1 < $length) {
                $char = $value[++$i];
                $glob .= match ($char) {
                    '[', '*', '?' => '['.$char.']',
                    default => $char,
                };
                continue;
            }

            $glob .= match ($char) {
                '%' => '*',
                '_' => '?',
                '[', '*', '?' => '['.$char.']',
                default => $char,
            };
        }

        return $glob;
    }

    protected function compileDatePart(string $type, string $column): string
    {
        return match ($type) {
            'date' => "strftime('%Y-%m-%d', ".$column.')',
            'time' => "strftime('%H:%M:%S', ".$column.')',
            'day' => "cast(strftime('%d', ".$column.') as integer)',
            'month' => "cast(strftime('%m', ".$column.') as integer)',
            default => "cast(strftime('%Y', ".$column.') as integer)',
        };
    }

    /**
     * Like MySQL json_contains / PostgreSQL @>: every listed value must be
     * present (one EXISTS per value).
     */
    protected function compileJsonContains(array $where): string
    {
        $column = $this->wrap($where['column']);
        $path = $where['path'] ?? null;
        $subject = $path !== null ? 'json_each('.$column.', '.$this->jsonPathLiteral($path).')' : 'json_each('.$column.')';
        $exists = 'exists (select 1 from '.$subject.' where json_each.value = ?)';
        $value = $where['value'];
        $not = $where['not'] ? 'not ' : '';

        if (is_array($value) && array_is_list($value) && $value !== []) {
            return $not.'('.implode(' and ', array_fill(0, count($value), $exists)).')';
        }

        return $not.$exists;
    }

    public function prepareJsonContainsBindings(mixed $value, ?string $path): array
    {
        if (is_array($value) && array_is_list($value) && $value !== []) {
            return array_values($value);
        }

        return [is_scalar($value) || $value === null ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    protected function compileJsonLength(array $where): string
    {
        $path = $where['path'] ?? null;

        return 'json_array_length('.$this->wrap($where['column']).($path !== null ? ', '.$this->jsonPathLiteral($path) : '').')'
            .' '.$where['operator'].' ?';
    }

    protected function compileJsonOverlaps(array $where): string
    {
        return ($where['not'] ? 'not ' : '')
            .'exists (select 1 from json_each('.$this->wrap($where['column']).') where json_each.value in ('
            .$this->parameterize($where['bindings']).'))';
    }

    public function prepareJsonOverlapsBindings(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [$value];
    }

    public function compileInsertOrIgnore(Builder $query, array $rows): array
    {
        [$sql, $bindings] = $this->compileInsert($query, $rows);

        return [(string) preg_replace('/^insert into /', 'insert or ignore into ', $sql, 1), $bindings];
    }

    public function compileInsertOrIgnoreUsing(Builder $query, array $columns, string $sql): string
    {
        return (string) preg_replace('/^insert into /', 'insert or ignore into ', $this->compileInsertUsing($query, $columns, $sql), 1);
    }

    public function compileUpdate(Builder $query, array $values): array
    {
        return $this->compileUpdateByRowId($query, $values, 'rowid');
    }

    public function compileDelete(Builder $query): array
    {
        return $this->compileDeleteByRowId($query, 'rowid');
    }

    /**
     * SQLite has no TRUNCATE: delete the rows and reset the AUTOINCREMENT
     * counter (sqlite_sequence only exists once an AUTOINCREMENT table does).
     */
    public function compileTruncate(Builder $query): array
    {
        $statements = [];
        $connection = $query->getConnection();

        if ($connection->selectOne("select 1 as found from sqlite_master where type = 'table' and name = 'sqlite_sequence'") !== null) {
            $statements['delete from sqlite_sequence where name = ?'] = [$this->tablePrefix.$query->table];
        }

        $statements['delete from '.$this->wrapTable($query->table ?? '')] = [];

        return $statements;
    }

    public function compileTableExists(string $table): array
    {
        return [
            "select 1 as found from sqlite_master where type = 'table' and name = ?",
            [$this->tablePrefix.$table],
        ];
    }
}
