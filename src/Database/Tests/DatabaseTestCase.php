<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Support\PortableTable;

/**
 * Base class for tests that hit a real database.
 *
 * The driver is chosen with the DB_TEST_DRIVER environment variable
 * (sqlite | mysql | pgsql, default sqlite) so the whole suite can be run
 * against every engine:
 *
 *   DB_TEST_DRIVER=mysql DB_TEST_MYSQL_HOST=127.0.0.1 vendor/bin/phpunit src/Database/Tests
 *   DB_TEST_DRIVER=pgsql DB_TEST_PGSQL_HOST=127.0.0.1 vendor/bin/phpunit src/Database/Tests
 *
 * See bin/test-database for a script that runs all three in Docker.
 *
 * Schemas must be created with createTable() so the DDL is valid on every
 * engine. Server databases are wiped before each test.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->resetDatabaseState();
    }

    protected function tearDown(): void
    {
        DB::purge();
        Model::flushMetadata();
        Model::unsetEventDispatcher();
        PortableTable::forget();

        $this->resetDatabaseState(false);

        parent::tearDown();
    }

    /**
     * The driver the suite is running against.
     */
    public static function driverUnderTest(): string
    {
        $driver = getenv('DB_TEST_DRIVER') ?: 'sqlite';

        if (!in_array($driver, ['sqlite', 'mysql', 'pgsql'], true)) {
            throw new InvalidArgumentException('Unsupported DB_TEST_DRIVER ['.$driver.'].');
        }

        return $driver;
    }

    /**
     * Connection config for the driver under test (same shape as config.php).
     *
     * @return array<string, mixed>
     */
    public static function connectionConfigFor(?string $driver = null): array
    {
        $driver ??= static::driverUnderTest();

        $env = static function (string $key, string $default) use ($driver): string {
            $value = getenv('DB_TEST_'.strtoupper($driver).'_'.$key);

            return $value === false || $value === '' ? $default : $value;
        };

        return match ($driver) {
            'mysql' => [
                'driver' => 'mysql',
                'host' => $env('HOST', '127.0.0.1'),
                'port' => (int) $env('PORT', '3306'),
                'database' => $env('DATABASE', 'ryra_test'),
                'username' => $env('USERNAME', 'root'),
                'password' => $env('PASSWORD', ''),
            ],
            'pgsql' => [
                'driver' => 'pgsql',
                'host' => $env('HOST', '127.0.0.1'),
                'port' => (int) $env('PORT', '5432'),
                'database' => $env('DATABASE', 'ryra_test'),
                'username' => $env('USERNAME', 'postgres'),
                'password' => $env('PASSWORD', ''),
            ],
            // DB_TEST_SQLITE_DATABASE=/path/file.sqlite tests a file database
            // (real journal and file locking) instead of :memory:.
            default => [
                'driver' => 'sqlite',
                'database' => $env('DATABASE', ':memory:'),
            ],
        };
    }

    protected function driver(): string
    {
        return static::driverUnderTest();
    }

    /**
     * Write expected SQL with "double quotes"; on MySQL they become backticks.
     */
    protected function quoted(string $sql): string
    {
        return $this->driver() === 'mysql' ? str_replace('"', '`', $sql) : $sql;
    }

    protected function resetDatabaseState(bool $configure = true): void
    {
        $this->resetStaticProperties(DB::class, [
            'configs',
            'connections',
            'dbPools',
            'default',
        ]);

        Model::flushMetadata();
        Model::unsetEventDispatcher();

        if ($configure) {
            $driver = $this->driver();

            DB::configure([
                'default' => $driver,
                $driver => static::connectionConfigFor($driver),
            ]);

            static::wipeDatabase(DB::connection());
            $this->createSchema();
            static::syncSequences(DB::connection());
        }
    }

    protected function createSchema(): void
    {
    }

    /**
     * Drop every table in a server database (no-op for in-memory SQLite).
     */
    public static function wipeDatabase(Connection $connection): void
    {
        match ($connection->driver()) {
            'mysql' => static::wipeMysql($connection),
            'pgsql' => $connection->unprepared('DROP SCHEMA IF EXISTS public CASCADE; CREATE SCHEMA public'),
            default => static::wipeSqlite($connection),
        };
    }

    /**
     * A :memory: database starts empty; a file database keeps its tables.
     */
    private static function wipeSqlite(Connection $connection): void
    {
        $tables = $connection->select(
            "select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"
        );

        foreach ($tables as $table) {
            $connection->unprepared('DROP TABLE IF EXISTS "'.str_replace('"', '""', $table['name']).'"');
        }

        if ($connection->selectOne("select 1 as found from sqlite_master where name = 'sqlite_sequence'") !== null) {
            $connection->unprepared('DELETE FROM sqlite_sequence');
        }
    }

    /**
     * MariaDB runs under the mysql driver but differs in places (no upsert
     * row alias, JSON is LONGTEXT, ...).
     */
    protected function isMariaDb(): bool
    {
        return $this->driver() === 'mysql'
            && str_contains(strtolower(DB::connection()->serverVersion()), 'mariadb');
    }

    private static function wipeMysql(Connection $connection): void
    {
        $tables = $connection->select(
            'select table_name as name from information_schema.tables where table_schema = database()'
        );

        if ($tables === []) {
            return;
        }

        $connection->unprepared('SET FOREIGN_KEY_CHECKS = 0');

        foreach ($tables as $table) {
            $connection->unprepared('DROP TABLE IF EXISTS `'.$table['name'].'`');
        }

        $connection->unprepared('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * PostgreSQL serial sequences are not advanced by inserts that set the id
     * explicitly (as seed data does), so move them past the current max id.
     */
    public static function syncSequences(Connection $connection): void
    {
        if ($connection->driver() !== 'pgsql') {
            return;
        }

        $rows = $connection->select(
            "select c.table_name as t from information_schema.columns c
             where c.table_schema = 'public' and c.column_name = 'id'
             and c.column_default like 'nextval(%'"
        );

        foreach ($rows as $row) {
            $table = '"'.$row['t'].'"';
            $connection->unprepared(
                "select setval(pg_get_serial_sequence('{$table}', 'id'), "
                ."coalesce((select max(id) from {$table}), 0) + 1, false)"
            );
        }
    }

    /**
     * Create a table with portable column types.
     *
     * Column definitions are "type" optionally followed by "|modifier" parts:
     *   types:     id (auto-increment primary key), int, bigint, float, decimal,
     *              string, text, bool, json, jsonb (json on non-pgsql),
     *              datetime, date, time
     *   modifiers: primary, unique, notnull, default:<literal>
     *
     * @param array<string, string> $columns
     */
    protected function createTable(string $table, array $columns): void
    {
        static::createTableOn(DB::connection(), $table, $columns);
    }

    /**
     * @param array<string, string> $columns
     */
    public static function createTableOn(Connection $connection, string $table, array $columns): void
    {
        $driver = $connection->driver();
        $grammar = $connection->getQueryGrammar();
        $definitions = [];

        foreach ($columns as $name => $spec) {
            $parts = explode('|', $spec);
            $type = array_shift($parts);
            $sql = $grammar->wrap($name).' '.static::columnType($driver, $type);

            foreach ($parts as $modifier) {
                $sql .= match (true) {
                    $modifier === 'primary' => ' PRIMARY KEY',
                    $modifier === 'unique' => ' UNIQUE',
                    $modifier === 'notnull' => ' NOT NULL',
                    str_starts_with($modifier, 'default:') => ' DEFAULT '.substr($modifier, 8),
                    default => throw new InvalidArgumentException('Unknown column modifier ['.$modifier.'].'),
                };
            }

            $definitions[] = $sql;
        }

        $connection->statement(
            'CREATE TABLE '.$grammar->wrapTable($table).' ('.implode(', ', $definitions).')'
        );
    }

    private static function columnType(string $driver, string $type): string
    {
        $types = [
            //           sqlite                                mysql                                     pgsql
            'id' => ['INTEGER PRIMARY KEY AUTOINCREMENT', 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY', 'BIGSERIAL PRIMARY KEY'],
            'int' => ['INTEGER', 'INT', 'INTEGER'],
            'bigint' => ['INTEGER', 'BIGINT', 'BIGINT'],
            'float' => ['REAL', 'DOUBLE', 'DOUBLE PRECISION'],
            'decimal' => ['NUMERIC', 'DECIMAL(10, 2)', 'NUMERIC(10, 2)'],
            'string' => ['TEXT', 'VARCHAR(191)', 'VARCHAR(191)'],
            'text' => ['TEXT', 'TEXT', 'TEXT'],
            'bool' => ['INTEGER', 'TINYINT(1)', 'BOOLEAN'],
            'json' => ['TEXT', 'JSON', 'JSON'],
            'jsonb' => ['TEXT', 'JSON', 'JSONB'],
            'datetime' => ['TEXT', 'DATETIME', 'TIMESTAMP(0) WITHOUT TIME ZONE'],
            'date' => ['TEXT', 'DATE', 'DATE'],
            'time' => ['TEXT', 'TIME', 'TIME(0) WITHOUT TIME ZONE'],
        ];

        if (!isset($types[$type])) {
            throw new InvalidArgumentException('Unknown column type ['.$type.'].');
        }

        return $types[$type][match ($driver) {
            'mysql' => 1,
            'pgsql' => 2,
            default => 0,
        }];
    }

    /**
     * @param class-string $class
     * @param list<string> $properties
     */
    protected function resetStaticProperties(string $class, array $properties): void
    {
        $reflection = new ReflectionClass($class);

        foreach ($properties as $property) {
            if (!$reflection->hasProperty($property)) {
                continue;
            }

            $propertyReflection = $reflection->getProperty($property);

            $defaults = $propertyReflection->getDefaultValue();

            $propertyReflection->setValue(null, $defaults);
        }
    }
}
