<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;
use Ryra\Core\Database\Exceptions\QueryException;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Query\Grammar;
use Ryra\Core\Database\Query\MySqlGrammar;
use Ryra\Core\Database\Query\PostgresGrammar;
use Ryra\Core\Database\Query\SqliteGrammar;

/**
 * Thin, high-performance wrapper around PDO.
 *
 * - The PDO handle is created lazily on first use, so booting the app is free.
 * - Prepared statements are cached per SQL string; identical SQL (the norm for
 *   an ORM) is prepared exactly once for the life of the connection.
 * - Bindings are re-bound with correct native types (int/bool/null/string) so
 *   MySQL/SQLite return accurate types instead of everything being a string.
 */
final class Connection
{
    private ?PDO $pdo = null;

    /** @var array<string, PDOStatement> */
    private array $statements = [];

    private ?Grammar $grammar = null;

    private int $transactions = 0;

    private int $lastQueryTime = 0;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private readonly array $config)
    {
        $this->lastQueryTime = \time();
    }

    public function driver(): string
    {
        return (string) ($this->config['driver'] ?? 'mysql');
    }

    public function getName(): string
    {
        return (string) ($this->config['name'] ?? 'default');
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * Table prefix configured for this connection (config key "prefix").
     */
    public function getPrefix(): string
    {
        return (string) ($this->config['prefix'] ?? '');
    }

    public function pdo(): PDO
    {
        return $this->pdo ??= $this->createPdo();
    }

    private function createPdo(): PDO
    {
        $config = $this->config;
        $driver = $this->driver();

        $dsn = match ($driver) {
            'mysql' => 'mysql:host='.($config['host'] ?? '127.0.0.1')
                .';port='.($config['port'] ?? 3306)
                .';dbname='.($config['database'] ?? '')
                .';charset='.($config['charset'] ?? 'utf8mb4'),
            'pgsql' => 'pgsql:host='.($config['host'] ?? '127.0.0.1')
                .';port='.($config['port'] ?? 5432)
                .';dbname='.($config['database'] ?? ''),
            'sqlite' => 'sqlite:'.($config['database'] ?? ':memory:'),
            default => throw new RuntimeException('Unsupported database driver ['.$driver.'].'),
        };

        $options = $config['options'] ?? [];
        $options[PDO::ATTR_ERRMODE] ??= PDO::ERRMODE_EXCEPTION;
        $options[PDO::ATTR_DEFAULT_FETCH_MODE] ??= PDO::FETCH_ASSOC;

        // These attributes are not supported by every driver (notably SQLite).
        if ($driver === 'mysql' || $driver === 'pgsql') {
            $options[PDO::ATTR_EMULATE_PREPARES] ??= (bool) ($config['emulate_prepares'] ?? false);
            $options[PDO::ATTR_STRINGIFY_FETCHES] ??= false;
        }

        return new PDO(
            $dsn,
            $config['username'] ?? null,
            $config['password'] ?? null,
            $options,
        );
    }

    public function getQueryGrammar(): Grammar
    {
        return $this->grammar ??= match ($this->driver()) {
            'mysql' => new MySqlGrammar(),
            'pgsql' => new PostgresGrammar(),
            'sqlite' => new SqliteGrammar(),
            default => new Grammar($this->driver()),
        };
    }

    public function query(): Builder
    {
        return new Builder($this);
    }

    public function table(string $table): Builder
    {
        return $this->query()->from($table);
    }

    /**
     * Execute a statement (reusing the cached prepared statement) and return it.
     *
     * @param array<int, mixed> $bindings
     */
    public function run(string $sql, array $bindings = [], bool $fresh = false): PDOStatement
    {
        try {
            $statement = !$fresh && isset($this->statements[$sql])
                ? $this->statements[$sql]
                : null;

            if ($statement === null) {
                $statement = $this->pdo()->prepare($sql);

                if (!$fresh) {
                    $this->statements[$sql] = $statement;
                }
            }

            $this->bind($statement, $bindings);
            $statement->execute();
            $this->lastQueryTime = \time();

            return $statement;
        } catch (\PDOException $exception) {
            throw new QueryException($sql, $bindings, $exception);
        }
    }

    /**
     * @param array<int, mixed> $bindings
     */
    private function bind(PDOStatement $statement, array $bindings): void
    {
        $position = 1;

        foreach ($bindings as $value) {
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };

            $statement->bindValue($position++, $value, $type);
        }
    }

    /**
     * @param array<int, mixed> $bindings
     *
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $bindings = []): array
    {
        return $this->run($sql, $bindings)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Fetch exactly one row without materializing the full result set.
     *
     * @param array<int, mixed> $bindings
     *
     * @return array<string, mixed>|null
     */
    public function selectOne(string $sql, array $bindings = []): ?array
    {
        try {
            $statement = $this->statements[$sql] ??= $this->pdo()->prepare($sql);

            // Bind with native types so integer comparisons (e.g. counts in
            // whereRaw) behave correctly on SQLite/PostgreSQL.
            $this->bind($statement, $bindings);
            $statement->execute();
            $this->lastQueryTime = \time();
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            $statement->closeCursor();
        } catch (\PDOException $exception) {
            throw new QueryException($sql, $bindings, $exception);
        }

        return $row === false ? null : $row;
    }

    /**
     * Fetch rows directly into a declared-property class using PDO::FETCH_CLASS.
     *
     * The target class should expose public properties for the selected columns
     * and should not require constructor arguments. PDO performs the property
     * assignment natively, which is both fast and memory-compact.
     *
     * @param array<int, mixed> $bindings
     * @param class-string $className
     *
     * @return list<object>
     */
    public function selectInto(string $sql, array $bindings, string $className): array
    {
        return $this->run($sql, $bindings)->fetchAll(PDO::FETCH_CLASS, $className);
    }

    /**
     * @param array<int, mixed> $bindings
     */
    public function statement(string $sql, array $bindings = []): bool
    {
        $this->run($sql, $bindings);

        return true;
    }

    /**
     * Execute raw SQL without preparing it (DDL, multi-statement scripts).
     */
    public function unprepared(string $sql): bool
    {
        try {
            $this->pdo()->exec($sql);
            $this->lastQueryTime = \time();

            return true;
        } catch (\PDOException $exception) {
            throw new QueryException($sql, [], $exception);
        }
    }

    /**
     * @param array<int, mixed> $bindings
     */
    public function affectingStatement(string $sql, array $bindings = []): int
    {
        return $this->run($sql, $bindings)->rowCount();
    }

    public function lastInsertId(?string $sequence = null): string
    {
        $id = $this->pdo()->lastInsertId($sequence);

        return $id === false ? '' : $id;
    }

    public function quote(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $this->pdo()->quote((string) $value);
    }

    public function transactionLevel(): int
    {
        return $this->transactions;
    }

    public function beginTransaction(): void
    {
        if ($this->transactions === 0) {
            $this->pdo()->beginTransaction();
        } else {
            $this->pdo()->exec('SAVEPOINT trans'.$this->transactions);
        }

        $this->transactions++;
    }

    public function commit(): void
    {
        if ($this->transactions === 0) {
            return;
        }

        $this->transactions--;

        if ($this->transactions === 0) {
            $this->pdo()->commit();
        } else {
            $this->pdo()->exec('RELEASE SAVEPOINT trans'.$this->transactions);
        }
    }

    public function rollBack(): void
    {
        if ($this->transactions === 0) {
            return;
        }

        $this->transactions--;

        if ($this->transactions === 0) {
            $this->pdo()->rollBack();
        } else {
            $this->pdo()->exec('ROLLBACK TO SAVEPOINT trans'.$this->transactions);
        }
    }

    /**
     * Run a callback inside a transaction. Nested calls use savepoints on
     * drivers that support them (MySQL/SQLite/Postgres all do).
     */
    public function transaction(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (Throwable $exception) {
            if ($this->transactions > 0) {
                $this->rollBack();
            }

            throw $exception;
        }
    }

    public function ping(): bool
    {
        try {
            $this->pdo()->query('SELECT 1');
            $this->lastQueryTime = \time();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function getLastQueryTime(): int
    {
        return $this->lastQueryTime;
    }

    public function close(): void
    {
        $this->disconnect();
    }

    public function __call(string $method, array $parameters): mixed
    {
        return $this->query()->{$method}(...$parameters);
    }

    public function disconnect(): void
    {
        $this->statements = [];
        $this->grammar = null;
        $this->transactions = 0;
        $this->lastQueryTime = 0;
        $this->pdo = null;
    }
}
