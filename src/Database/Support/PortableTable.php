<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Support;

use InvalidArgumentException;
use Ryra\Core\Database\Connection;

/**
 * Creates a framework-owned table (cache, sessions, rate limits, JWT
 * blacklist, translations, ...) on MySQL, PostgreSQL or SQLite from one
 * portable definition, once per worker.
 *
 *     PortableTable::ensure($connection, 'cache', [
 *         'key' => 'string:255',
 *         'item' => 'binary',
 *         'lifetime' => 'int|default:0',
 *     ], primary: ['key'], indexes: [['lifetime']]);
 *
 * Column types: id, string[:length], text, binary, int, bigint, timestamp.
 * Modifiers (after "|"): nullable, default:<int|string>. Columns are NOT NULL
 * unless nullable. The connection's table prefix is applied.
 */
final class PortableTable
{
    /** @var array<string, true> "connection|prefixed table" => true */
    private static array $ensured = [];

    /**
     * @param array<string, string> $columns name => type spec
     * @param list<string> $primary primary key columns (not needed with an "id" column)
     * @param list<list<string>> $unique unique column sets
     * @param list<list<string>> $indexes indexed column sets
     */
    public static function ensure(
        Connection $connection,
        string $table,
        array $columns,
        array $primary = [],
        array $unique = [],
        array $indexes = [],
    ): void {
        $grammar = $connection->getQueryGrammar();
        $prefixed = $grammar->getTablePrefix().$table;
        $key = $connection->getName().'|'.$prefixed;

        if (isset(self::$ensured[$key])) {
            return;
        }

        foreach (self::compile($connection, $table, $columns, $primary, $unique, $indexes) as $sql) {
            $connection->statement($sql);
        }

        self::$ensured[$key] = true;
    }

    /**
     * The statements ensure() runs ("create ... if not exists").
     *
     * @param array<string, string> $columns
     * @param list<string> $primary
     * @param list<list<string>> $unique
     * @param list<list<string>> $indexes
     *
     * @return list<string>
     */
    public static function compile(
        Connection $connection,
        string $table,
        array $columns,
        array $primary = [],
        array $unique = [],
        array $indexes = [],
    ): array {
        $driver = $connection->driver();
        $grammar = $connection->getQueryGrammar();
        $prefixed = $grammar->getTablePrefix().$table;
        $wrappedTable = $grammar->wrapTable($table);

        if (!in_array($driver, ['mysql', 'pgsql', 'sqlite'], true)) {
            throw new InvalidArgumentException('Unsupported database driver: '.$driver);
        }

        $definitions = [];

        foreach ($columns as $name => $spec) {
            $definitions[] = $grammar->wrap($name).' '.self::columnType($driver, $spec, $connection);
        }

        if ($primary !== []) {
            $definitions[] = 'PRIMARY KEY ('.$grammar->columnize($primary).')';
        }

        foreach ($unique as $set) {
            $definitions[] = 'CONSTRAINT '.$grammar->wrap(self::indexName($prefixed, $set, 'unique'))
                .' UNIQUE ('.$grammar->columnize($set).')';
        }

        $statements = [];

        if ($driver === 'mysql') {
            // MySQL has no CREATE INDEX IF NOT EXISTS: declare indexes inline.
            foreach ($indexes as $set) {
                $definitions[] = 'INDEX '.$grammar->wrap(self::indexName($prefixed, $set, 'index')).' ('.$grammar->columnize($set).')';
            }

            $statements[] = 'CREATE TABLE IF NOT EXISTS '.$wrappedTable.' ('.implode(', ', $definitions).')'
                .' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

            return $statements;
        }

        $statements[] = 'CREATE TABLE IF NOT EXISTS '.$wrappedTable.' ('.implode(', ', $definitions).')';

        foreach ($indexes as $set) {
            $statements[] = 'CREATE INDEX IF NOT EXISTS '.$grammar->wrap(self::indexName($prefixed, $set, 'index'))
                .' ON '.$wrappedTable.' ('.$grammar->columnize($set).')';
        }

        return $statements;
    }

    /**
     * Forget which tables were ensured (tests, or after dropping a table).
     */
    public static function forget(): void
    {
        self::$ensured = [];
    }

    private static function columnType(string $driver, string $spec, Connection $connection): string
    {
        $parts = explode('|', $spec);
        [$type, $length] = array_pad(explode(':', array_shift($parts), 2), 2, null);
        $nullable = false;
        $default = null;

        foreach ($parts as $modifier) {
            if ($modifier === 'nullable') {
                $nullable = true;
            } elseif (str_starts_with($modifier, 'default:')) {
                $value = substr($modifier, 8);
                $default = preg_match('/^-?\d+$/', $value) === 1 ? $value : $connection->getQueryGrammar()->quoteString($value);
            } else {
                throw new InvalidArgumentException('Unknown column modifier ['.$modifier.'].');
            }
        }

        if ($type === 'id') {
            return match ($driver) {
                'mysql' => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
                'pgsql' => 'BIGSERIAL PRIMARY KEY',
                'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            };
        }

        $sql = match ($type) {
            'string' => 'VARCHAR('.(int) ($length ?? 255).')',
            'text' => $driver === 'mysql' ? 'LONGTEXT' : 'TEXT',
            'binary' => match ($driver) {
                'mysql' => 'LONGBLOB',
                'pgsql' => 'BYTEA',
                'sqlite' => 'BLOB',
            },
            'int' => $driver === 'mysql' ? 'INT' : 'INTEGER',
            'bigint' => $driver === 'sqlite' ? 'INTEGER' : 'BIGINT',
            'timestamp' => match ($driver) {
                'mysql' => 'TIMESTAMP',
                'pgsql' => 'TIMESTAMP(0)',
                'sqlite' => 'TEXT',
            },
            default => throw new InvalidArgumentException('Unknown column type ['.$type.'].'),
        };

        $sql .= $nullable ? ' NULL' : ' NOT NULL';

        if ($default !== null) {
            $sql .= ' DEFAULT '.$default;
        }

        return $sql;
    }

    /**
     * Index names are global per schema on PostgreSQL: derive them from the
     * table and columns, shortened to the 63-byte identifier limit.
     *
     * @param list<string> $columns
     */
    private static function indexName(string $table, array $columns, string $suffix): string
    {
        $name = strtolower($table.'_'.implode('_', $columns).'_'.$suffix);
        $name = preg_replace('/[^a-z0-9_]+/', '_', $name) ?? $name;

        return strlen($name) <= 63 ? $name : substr($name, 0, 54).'_'.substr(md5($name), 0, 8);
    }
}
