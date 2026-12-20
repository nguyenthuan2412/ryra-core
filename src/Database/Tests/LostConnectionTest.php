<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DatabaseConnectionFactory;
use Ryra\Core\Database\Exceptions\QueryException;
use Ryra\Core\Pool\Pool;
use Ryra\Core\Pool\PoolOption;
use Swoole\Coroutine;

/** A connection that the server has closed. */
final class DeadPdo extends PDO
{
    public static int $executed = 0;

    public function __construct(private readonly bool $prepares = false, private readonly ?PDOException $error = null)
    {
        parent::__construct('sqlite::memory:', options: [PDO::ATTR_STATEMENT_CLASS => [DeadStatement::class]]);
    }

    public static function error(string $message = 'MySQL server has gone away', string $state = 'HY000', int $code = 2006): PDOException
    {
        $exception = new PDOException($message);
        $exception->errorInfo = [$state, $code, $message];

        return $exception;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return $this->prepares ? parent::prepare('select 1') : $this->fail();
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->fail();
    }

    public function exec(string $statement): int|false
    {
        $this->fail();
    }

    public function beginTransaction(): bool
    {
        $this->fail();
    }

    public function commit(): bool
    {
        $this->fail();
    }

    public function rollBack(): bool
    {
        $this->fail();
    }

    public function inTransaction(): bool
    {
        return true;
    }

    private function fail(): never
    {
        throw $this->error ?? self::error();
    }
}

final class DeadStatement extends PDOStatement
{
    public function execute(?array $params = null): bool
    {
        ++DeadPdo::$executed;

        throw DeadPdo::error();
    }
}

/**
 * A server that restarts, or closes idle connections, must not make a worker
 * fail for longer than the query that was running.
 */
class LostConnectionTest extends DatabaseTestCase
{
    private string $file;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'lost');
        $this->connection = new Connection(['driver' => 'sqlite', 'database' => $this->file]);
        $this->connection->statement('create table t (n integer)');
        DeadPdo::$executed = 0;
    }

    protected function tearDown(): void
    {
        $this->connection->disconnect();
        unlink($this->file);
        parent::tearDown();
    }

    private function break(?DeadPdo $pdo = null, int $transactions = 0): void
    {
        new ReflectionProperty(Connection::class, 'statements')->setValue($this->connection, []);
        new ReflectionProperty(Connection::class, 'pdo')->setValue($this->connection, $pdo ?? new DeadPdo());
        new ReflectionProperty(Connection::class, 'transactions')->setValue($this->connection, $transactions);
    }

    private function assertQueryFails(callable $query, string $message = 'gone away'): void
    {
        try {
            $query();
        } catch (QueryException $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }
        $this->fail('The query must fail.');
    }

    private function rows(): int
    {
        return (int) $this->connection->selectOne('select count(*) as c from t')['c'];
    }

    public function test_a_query_that_was_not_sent_runs_on_a_new_connection(): void
    {
        $this->break();
        $this->connection->insert('insert into t values (?)', [1]);

        $this->assertSame(1, $this->rows());
        $this->assertGreaterThanOrEqual(time() - 1, $this->connection->getLostTime());
    }

    #[DataProvider('reads')]
    public function test_a_read_is_sent_again(string $sql): void
    {
        $this->break(new DeadPdo(prepares: true));

        $this->assertSame([['n' => 1]], $this->connection->select($sql));
        $this->assertSame(1, DeadPdo::$executed);
    }

    public static function reads(): array
    {
        return [['select 1 as n'], ["\n SELECT 1 as n"]];
    }

    public function test_a_write_that_may_have_been_executed_is_not_sent_again(): void
    {
        $this->break(new DeadPdo(prepares: true));
        $this->assertQueryFails(fn () => $this->connection->insert('insert into t select 1'));
        $this->assertSame(0, $this->rows(), 'the next query works');

        $this->break();
        $this->assertQueryFails(fn () => $this->connection->unprepared('insert into t values (1)'));
        $this->assertSame(0, $this->rows());
    }

    public function test_it_tries_only_twice(): void
    {
        $connection = new Connection(['driver' => 'sqlite', 'database' => '/missing/directory/db']);
        new ReflectionProperty(Connection::class, 'pdo')->setValue($connection, new DeadPdo());

        $this->assertQueryFails(fn () => $connection->select('select 1'), 'unable to open database file');
        $this->assertFalse($connection->ping());
    }

    public function test_a_transaction_starts_on_a_new_connection(): void
    {
        $this->break();
        $this->connection->transaction(fn (Connection $c) => $c->insert('insert into t values (1)'));

        $this->assertSame(1, $this->rows());
    }

    public function test_a_transaction_does_not_continue_on_a_new_connection(): void
    {
        $this->break(transactions: 1);
        $this->assertQueryFails(fn () => $this->connection->insert('insert into t values (1)'));
        $this->assertQueryFails(fn () => $this->connection->select('select 1'));
        $this->assertQueryFails(fn () => $this->connection->commit());

        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertSame(0, $this->rows());
    }

    public function test_a_lost_transaction_reports_the_query_and_is_rolled_back(): void
    {
        $this->assertQueryFails(fn () => $this->connection->transaction(function (): void {
            $this->connection->transaction(function (): void {
                new ReflectionProperty(Connection::class, 'pdo')->setValue($this->connection, new DeadPdo());
                $this->connection->insert('insert into t values (1)');
            });
        }), 'insert into t');

        $this->assertSame(0, $this->connection->transactionLevel());
        $this->assertSame(0, $this->rows());
    }

    public function test_other_errors_do_not_close_the_connection(): void
    {
        $pdo = new DeadPdo(error: DeadPdo::error('Access denied', '42000', 1044));

        foreach ([fn () => $this->connection->beginTransaction(), fn () => $this->connection->rollBack()] as $index => $call) {
            $this->break($pdo, $index);

            try {
                $call();
                $this->fail('It must throw.');
            } catch (PDOException $e) {
                $this->assertSame('Access denied', $e->getMessage());
            }
        }

        $this->assertFalse($this->connection->ping());
        $this->assertSame($pdo, $this->connection->pdo());
        $this->assertSame(0, $this->connection->getLostTime());
    }

    public function test_ping_reports_the_loss_and_the_next_one_works(): void
    {
        $this->break();
        $this->assertFalse($this->connection->ping());
        $this->assertTrue($this->connection->ping());
        $this->assertFalse(new Connection(['driver' => 'oracle'])->ping());
    }

    #[DataProvider('errors')]
    public function test_which_errors_mean_a_lost_connection(bool $lost, \Throwable $error): void
    {
        $this->assertSame($lost, Connection::isLostConnection($error));
        $this->assertSame($lost, Connection::isLostConnection(new QueryException('select 1', [], $error)));
    }

    public static function errors(): array
    {
        $coded = new PDOException('SQLSTATE[08006] could not receive data from server: timed out');
        new ReflectionProperty(\Exception::class, 'code')->setValue($coded, '08006');

        return [
            'shutdown' => [true, DeadPdo::error('x', '08S01', 1053)],
            'killed' => [true, DeadPdo::error('x', '08S01', 1927)],
            'gone away' => [true, DeadPdo::error('x', 'HY000', 2006)],
            'lost during query' => [true, DeadPdo::error('x', 'HY000', 2013)],
            'idle' => [true, DeadPdo::error('x', 'HY000', 4031)],
            'pgsql terminated' => [true, DeadPdo::error('FATAL:  terminating connection due to administrator command', '57P01', 7)],
            'pgsql closed' => [true, DeadPdo::error('server closed the connection unexpectedly', 'HY000', 7)],
            'pgsql none' => [true, DeadPdo::error('no connection to the server', 'HY000', 7)],
            'pgsql send' => [true, DeadPdo::error('could not send data to server: Broken pipe', 'HY000', 7)],
            'pgsql ssl' => [true, DeadPdo::error('SSL connection has been closed unexpectedly', 'HY000', 7)],
            'pgsql eof' => [true, DeadPdo::error('SSL SYSCALL error: EOF detected', 'HY000', 7)],
            'state in the code' => [true, $coded],
            'quoted in a message' => [false, DeadPdo::error('Key (note)=(no connection to the server) already exists', '23505', 7)],
            'general error' => [false, DeadPdo::error('no such table: t', 'HY000', 1)],
            'not from PDO' => [false, new RuntimeException('no connection to the server')],
        ];
    }

    public function test_the_pool_checks_its_other_connections_after_a_loss(): void
    {
        $factory = new DatabaseConnectionFactory(['driver' => 'sqlite', 'database' => $this->file]);
        $other = $factory->create();
        $this->assertSame($other->getLastQueryTime(), $factory->getLastQueryTime($other));

        $this->break();
        $this->connection->select('select 1');
        $factory->reset($this->connection);
        $factory->reset($other);
        $this->assertSame(0, $factory->getLastQueryTime($other));

        new ReflectionProperty(Connection::class, 'lastQueryTime')->setValue($other, time() + 5);
        $this->assertSame(time() + 5, $factory->getLastQueryTime($other), 'used since');
    }

    public function test_a_server_that_closes_every_connection_costs_no_read(): void
    {
        if ($this->driver() === 'sqlite') {
            $this->markTestSkipped('Needs a server database: run with DB_TEST_DRIVER=mysql or pgsql.');
        }

        $failed = [];
        Coroutine\run(function () use (&$failed): void {
            $pool = new Pool(new DatabaseConnectionFactory(self::connectionConfigFor()), new PoolOption(0, 4, 2.0));
            $borrowed = [$pool->get(), $pool->get(), $pool->get(), $pool->get()];

            foreach ($borrowed as $connection) {
                $connection->select('select 1');
            }
            foreach ($borrowed as $connection) {
                $this->killOnServer($connection);
                $pool->release($connection);
            }

            for ($i = 0; $i < 12; $i++) {
                Coroutine::create(function () use ($pool, &$failed): void {
                    $connection = $pool->get();
                    try {
                        $connection->select('select 1');
                    } catch (\Throwable $e) {
                        $failed[] = $e->getMessage();
                    }
                    $pool->release($connection);
                });
            }
            Coroutine::sleep(0.3);
            $pool->close();
        });

        $this->assertSame([], $failed);
    }

    public function test_a_transaction_killed_on_the_server_leaves_nothing_behind(): void
    {
        if ($this->driver() === 'sqlite') {
            $this->markTestSkipped('Needs a server database: run with DB_TEST_DRIVER=mysql or pgsql.');
        }

        $connection = new Connection(self::connectionConfigFor());
        $connection->unprepared('drop table if exists lost_tx');
        $connection->unprepared('create table lost_tx (n int)');

        try {
            $this->assertQueryFails(fn () => $connection->transaction(function () use ($connection): void {
                $connection->insert('insert into lost_tx values (1)');
                $this->killOnServer($connection);
                $connection->insert('insert into lost_tx values (2)');
            }), 'insert into lost_tx values (2)');

            $this->assertSame([], $connection->select('select * from lost_tx'));
            $connection->insert('insert into lost_tx values (3)');
            $this->assertEquals([['n' => 3]], $connection->select('select * from lost_tx'));
        } finally {
            $connection->unprepared('drop table lost_tx');
        }
    }

    private function killOnServer(Connection $connection): void
    {
        $mysql = $this->driver() === 'mysql';
        $id = (int) $connection->selectOne($mysql ? 'select connection_id() as id' : 'select pg_backend_pid() as id')['id'];
        $admin = new Connection(self::connectionConfigFor());
        $admin->unprepared($mysql ? "KILL $id" : "select pg_terminate_backend($id)");
        usleep(50_000);
    }
}
