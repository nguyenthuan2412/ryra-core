<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\Exceptions\QueryException;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Query\Grammar;
use Ryra\Core\Database\Query\MySqlGrammar;
use Ryra\Core\Database\Query\PostgresGrammar;
use Ryra\Core\Database\Query\SqliteGrammar;

/**
 * Runs against the driver selected by DB_TEST_DRIVER (see DatabaseTestCase).
 */
class ConnectionTest extends TestCase
{
    private Connection $connection;

    private string $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->driver = DatabaseTestCase::driverUnderTest();
        $this->connection = new Connection(
            ['name' => 'test'] + DatabaseTestCase::connectionConfigFor($this->driver),
        );

        DatabaseTestCase::wipeDatabase($this->connection);
        DatabaseTestCase::createTableOn($this->connection, 'items', [
            'id' => 'id',
            'name' => 'string|unique',
            'qty' => 'int',
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection->disconnect();

        parent::tearDown();
    }

    public function test_driver_name_and_config(): void
    {
        $this->assertSame($this->driver, $this->connection->driver());
        $this->assertSame('test', $this->connection->getName());
        $this->assertSame($this->driver, $this->connection->getConfig()['driver']);
    }

    public function test_query_grammar_for_each_driver(): void
    {
        $mysql = new Connection(['driver' => 'mysql']);
        $pgsql = new Connection(['driver' => 'pgsql']);
        $sqlite = new Connection(['driver' => 'sqlite']);
        $generic = new Connection(['driver' => 'custom']);

        $this->assertInstanceOf(MySqlGrammar::class, $mysql->getQueryGrammar());
        $this->assertInstanceOf(PostgresGrammar::class, $pgsql->getQueryGrammar());
        $this->assertInstanceOf(SqliteGrammar::class, $sqlite->getQueryGrammar());
        $this->assertInstanceOf(Grammar::class, $generic->getQueryGrammar());
        $this->assertSame('custom', $generic->getQueryGrammar()->getDriver());
    }

    public function test_query_and_table_return_builders(): void
    {
        $query = $this->connection->query();

        $this->assertInstanceOf(Builder::class, $query);
        $this->assertStringStartsWith('select * from ', $query->toSql());

        $table = $this->connection->table('items');
        $this->assertInstanceOf(Builder::class, $table);
        $this->assertSame('items', $table->table);
    }

    public function test_run_select_and_select_one(): void
    {
        $this->connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['a', 1]);
        $this->connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['b', 2]);

        $rows = $this->connection->select('SELECT * FROM items ORDER BY id');
        $this->assertCount(2, $rows);
        $this->assertSame('a', $rows[0]['name']);
        $this->assertSame(2, $rows[1]['qty']);

        $row = $this->connection->selectOne('SELECT * FROM items WHERE name = ?', ['b']);
        $this->assertSame('b', $row['name']);

        $this->assertNull($this->connection->selectOne('SELECT * FROM items WHERE name = ?', ['missing']));
    }

    public function test_select_into_class(): void
    {
        $this->connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['a', 1]);

        $objects = $this->connection->selectInto(
            'SELECT id, name FROM items',
            [],
            ConnectionTestItem::class,
        );

        $this->assertCount(1, $objects);
        $this->assertInstanceOf(ConnectionTestItem::class, $objects[0]);
        $this->assertSame('a', $objects[0]->name);
    }

    public function test_statement_and_affecting_statement(): void
    {
        $this->assertTrue($this->connection->statement(
            'INSERT INTO items (name, qty) VALUES (?, ?)',
            ['a', 1],
        ));

        $affected = $this->connection->affectingStatement(
            'UPDATE items SET qty = ? WHERE name = ?',
            [5, 'a'],
        );

        $this->assertSame(1, $affected);
    }

    public function test_unprepared_runs_raw_sql(): void
    {
        $this->assertTrue($this->connection->unprepared(
            "INSERT INTO items (name, qty) VALUES ('x', 9)"
        ));

        $row = $this->connection->selectOne("SELECT name FROM items WHERE qty = 9");
        $this->assertSame('x', $row['name']);
    }

    public function test_last_insert_id(): void
    {
        $this->connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['a', 1]);

        $this->assertSame('1', $this->connection->lastInsertId());
    }

    public function test_quote(): void
    {
        $this->assertSame('1', $this->connection->quote(1));
        $this->assertSame('1.5', $this->connection->quote(1.5));
        // MySQL escapes with a backslash, the others double the quote.
        $this->assertSame(
            $this->driver === 'mysql' ? "'a\\'b'" : "'a''b'",
            $this->connection->quote("a'b"),
        );

        // Whatever the escaping, the quoted literal must round-trip.
        $value = "it's \\ \"x\"";
        $row = $this->connection->selectOne('SELECT '.$this->connection->quote($value).' AS v');
        $this->assertSame($value, $row['v']);
    }

    public function test_boolean_bindings_are_sent_as_integers(): void
    {
        $this->connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['t', true]);
        $this->connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['f', false]);

        $this->assertSame(1, $this->connection->selectOne('SELECT qty FROM items WHERE name = ?', ['t'])['qty']);
        $this->assertSame('f', $this->connection->selectOne('SELECT name FROM items WHERE qty = ?', [false])['name']);
    }

    public function test_a_failed_statement_can_be_run_again(): void
    {
        $sql = 'INSERT INTO items (name, qty) VALUES (?, ?)';
        $this->connection->statement($sql, ['dup', 1]);

        try {
            $this->connection->statement($sql, ['dup', 2]);
            $this->fail('Duplicate key should throw.');
        } catch (QueryException) {
        }

        $this->assertTrue($this->connection->statement($sql, ['other', 3]));
        $this->assertCount(2, $this->connection->select('SELECT * FROM items'));
    }

    public function test_rolled_back_savepoint_keeps_outer_transaction_usable(): void
    {
        $this->connection->transaction(function (Connection $connection): void {
            $connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['outer', 1]);

            try {
                $connection->transaction(function (Connection $connection): void {
                    $connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['outer', 2]);
                });
            } catch (QueryException) {
            }

            $this->assertSame(1, $connection->transactionLevel());
            $connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['after', 3]);
        });

        $this->assertSame(['after', 'outer'], array_column(
            $this->connection->select('SELECT name FROM items ORDER BY name'),
            'name',
        ));
    }

    public function test_transaction_commit(): void
    {
        $this->connection->transaction(function (Connection $connection): void {
            $connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['a', 1]);
        });

        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertCount(1, $this->connection->select('SELECT * FROM items'));
    }

    public function test_transaction_rolls_back_on_exception(): void
    {
        try {
            $this->connection->transaction(function (Connection $connection): void {
                $connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['a', 1]);
                throw new \RuntimeException('boom');
            });
            $this->fail('Expected exception was not thrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertCount(0, $this->connection->select('SELECT * FROM items'));
    }

    public function test_nested_transaction_uses_savepoint(): void
    {
        $this->connection->transaction(function (Connection $connection): void {
            $connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['outer', 1]);

            $connection->transaction(function (Connection $connection): void {
                $connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['inner', 2]);
            });

            $this->assertSame(1, $connection->transactionLevel());
        });

        $this->assertCount(2, $this->connection->select('SELECT * FROM items'));
    }

    public function test_nested_transaction_rollback_only_inner_savepoint(): void
    {
        $this->connection->transaction(function (Connection $connection): void {
            $connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['outer', 1]);

            try {
                $connection->transaction(function (Connection $connection): void {
                    $connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['inner', 2]);
                    throw new \RuntimeException('inner');
                });
            } catch (\RuntimeException) {
            }

            $connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['after', 3]);
        });

        $rows = $this->connection->select('SELECT name FROM items ORDER BY id');
        $this->assertSame(['outer', 'after'], array_column($rows, 'name'));
    }

    public function test_commit_and_rollback_are_noops_without_transaction(): void
    {
        $this->assertSame(0, $this->connection->transactionLevel());

        $this->connection->commit();
        $this->connection->rollBack();

        $this->assertSame(0, $this->connection->transactionLevel());
    }

    public function test_begin_transaction_and_manual_commit(): void
    {
        $this->connection->beginTransaction();
        $this->assertSame(1, $this->connection->transactionLevel());

        $this->connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['a', 1]);
        $this->connection->commit();

        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertCount(1, $this->connection->select('SELECT * FROM items'));
    }

    public function test_begin_transaction_and_manual_rollback(): void
    {
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $this->assertSame(2, $this->connection->transactionLevel());

        $this->connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['inner', 1]);
        $this->connection->rollBack();
        $this->assertSame(1, $this->connection->transactionLevel());

        $this->connection->rollBack();
        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertCount(0, $this->connection->select('SELECT * FROM items'));
    }

    public function test_ping_and_last_query_time(): void
    {
        $this->assertTrue($this->connection->ping());
        $this->assertGreaterThan(0, $this->connection->getLastQueryTime());
    }

    public function test_disconnect_resets_transaction_state(): void
    {
        $this->connection->beginTransaction();
        $this->assertSame(1, $this->connection->transactionLevel());

        $this->connection->disconnect();

        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertSame(0, $this->connection->getLastQueryTime());
    }

    public function test_close_disconnects(): void
    {
        $this->connection->statement('INSERT INTO items (name, qty) VALUES (?, ?)', ['a', 1]);

        $this->connection->close();

        // PDO is recreated lazily on the next operation.
        $this->assertTrue($this->connection->ping());
    }

    public function test_invalid_sql_throws_query_exception(): void
    {
        try {
            $this->connection->select('SELECT * FROM missing_table', ['x']);
            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('SELECT * FROM missing_table', $exception->sql);
            $this->assertSame(['x'], $exception->bindings);
        }
    }

    public function test_invalid_prepared_sql_throws_query_exception(): void
    {
        try {
            $this->connection->statement('INSERT INTO missing_table (id) VALUES (?)', [1]);
            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('missing_table', $exception->sql);
        }
    }

    public function test_binding_native_types(): void
    {
        $this->connection->statement(
            'INSERT INTO items (name, qty) VALUES (?, ?)',
            ['a', 1],
        );

        $row = $this->connection->selectOne(
            'SELECT id, name, qty FROM items WHERE qty = ?',
            [1],
        );

        $this->assertSame('a', $row['name']);
        $this->assertSame(1, $row['qty']);
    }
}

class ConnectionTestItem
{
    public $id;

    public $name;
}
