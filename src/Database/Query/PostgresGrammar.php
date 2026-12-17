<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Query;

/**
 * PostgreSQL dialect.
 */
final class PostgresGrammar extends Grammar
{
    protected string $quote = '"';

    public function __construct()
    {
        parent::__construct('pgsql');
    }

    /**
     * LIKE is case-sensitive in PostgreSQL; ILIKE is the insensitive form.
     */
    protected function compileLike(array $where): string
    {
        $operator = ($where['case_sensitive'] ?? false) ? 'like' : 'ilike';

        return $this->wrap($where['column']).' '.($where['not'] ? 'not ' : '').$operator.' ?';
    }

    protected function compileJsonContains(array $where): string
    {
        return ($where['not'] ? 'not ' : '')
            .'('.$this->jsonTarget($this->wrap($where['column']), $where['path'] ?? null).' @> ?::jsonb)';
    }

    protected function compileJsonLength(array $where): string
    {
        return 'jsonb_array_length('.$this->jsonTarget($this->wrap($where['column']), $where['path'] ?? null).')'
            .' '.$where['operator'].' ?';
    }

    protected function compileJsonOverlaps(array $where): string
    {
        return ($where['not'] ? 'not ' : '')
            .'exists (select 1 from jsonb_array_elements('.$this->jsonTarget($this->wrap($where['column']), null).') e, '
            .'jsonb_array_elements(?::jsonb) v where e = v)';
    }

    /**
     * Cast to jsonb (so json, jsonb and text columns all work) and follow a
     * dotted path one key (or array index) at a time.
     */
    private function jsonTarget(string $column, ?string $path): string
    {
        $target = '('.$column.')::jsonb';

        if ($path === null || $path === '') {
            return $target;
        }

        foreach (explode('.', $path) as $segment) {
            $target .= ctype_digit($segment) ? '->'.$segment : '->'.$this->quoteString($segment);
        }

        return $target;
    }

    /**
     * Options: "language" (text search configuration, default "english") and
     * "mode" ("plain", "phrase" or "websearch").
     */
    protected function compileFullText(array $where): string
    {
        $language = $this->quoteString((string) ($where['options']['language'] ?? 'english'));
        $function = match ($where['options']['mode'] ?? 'plain') {
            'phrase' => 'phraseto_tsquery',
            'websearch' => 'websearch_to_tsquery',
            default => 'plainto_tsquery',
        };

        // to_tsvector() takes one document: concatenate one vector per column,
        // coalescing NULLs so a NULL column does not drop the whole row.
        $vectors = array_map(
            fn (string $column): string => 'to_tsvector('.$language.', coalesce('.$this->wrap($column).", ''))",
            $where['columns'],
        );

        return '('.implode(' || ', $vectors).') @@ '.$function.'('.$language.', ?)';
    }

    public function prepareFullTextBindings(array $columns, string $value, array $options): array
    {
        return [$value];
    }

    public function compileInsertOrIgnore(Builder $query, array $rows): array
    {
        [$sql, $bindings] = $this->compileInsert($query, $rows);

        return [$sql.' on conflict do nothing', $bindings];
    }

    public function compileInsertOrIgnoreUsing(Builder $query, array $columns, string $sql): string
    {
        return $this->compileInsertUsing($query, $columns, $sql).' on conflict do nothing';
    }

    /**
     * "returning" avoids guessing the sequence name.
     */
    public function compileInsertGetId(Builder $query, array $values, ?string $keyColumn): array
    {
        [$sql, $bindings] = $this->compileInsert($query, [$values]);

        return [$sql.' returning '.$this->wrap($keyColumn ?? 'id'), $bindings];
    }

    public function returnsInsertedId(): bool
    {
        return true;
    }

    public function compileUpdate(Builder $query, array $values): array
    {
        return $this->compileUpdateByRowId($query, $values, 'ctid');
    }

    public function compileDelete(Builder $query): array
    {
        return $this->compileDeleteByRowId($query, 'ctid');
    }

    /**
     * Matches MySQL: TRUNCATE also resets the identity sequence. No CASCADE:
     * truncating a referenced table fails instead of emptying other tables.
     */
    public function compileTruncate(Builder $query): array
    {
        return ['truncate table '.$this->wrapTable($query->table ?? '').' restart identity' => []];
    }

    public function compileTableExists(string $table): array
    {
        return [
            'select 1 as found from information_schema.tables '
            ."where table_schema = current_schema() and table_name = ? and table_type = 'BASE TABLE'",
            [$this->tablePrefix.$table],
        ];
    }
}
