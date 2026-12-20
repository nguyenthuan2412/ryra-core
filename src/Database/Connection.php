<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use Closure;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;
use Ryra\Core\Contracts\Database\Connection as ConnectionContract;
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
 * - Prepared statements are cached per SQL string in a bounded LRU cache:
 *   identical SQL (the norm for an ORM) is prepared once, while a long-running
 *   worker never accumulates unbounded statements (memory on the client and
 *   max_prepared_stmt_count on a MySQL server).
 * - Bindings are bound with native types (int/null/string; bool as 0/1) so
 *   drivers return accurate types and PostgreSQL accepts booleans everywhere.
 */
final class Connection implements ConnectionContract
{
    private const DEFAULT_STATEMENT_CACHE_SIZE = 256;

    private ?PDO $pdo = null;

    /** @var array<string, PDOStatement> LRU: least recently used first */
    private array $statements = [];

    private readonly int $statementCacheSize;

    private ?Grammar $grammar = null;

    private int $transactions = 0;

    private int $lastQueryTime = 0;

    /** When the server last closed this connection, 0 if it never did. */
    private int $lostTime = 0;

    private ?string $serverVersion = null;

    /** @var list<array{query: string, bindings: list<mixed>, time: float}>|null */
    private ?array $queryLog = null;

    /** @var list<Closure(string, list<mixed>, float): void> */
    private array $listeners = [];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private readonly array $config)
    {
        $this->lastQueryTime = \time();
        $this->statementCacheSize = max(0, (int) ($config['statement_cache_size'] ?? self::DEFAULT_STATEMENT_CACHE_SIZE));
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
            'mysql' => isset($config['unix_socket']) && $config['unix_socket'] !== ''
                ? 'mysql:unix_socket='.$config['unix_socket']
                    .';dbname='.($config['database'] ?? '')
                    .';charset='.($config['charset'] ?? 'utf8mb4')
                : 'mysql:host='.($config['host'] ?? '127.0.0.1')
                    .';port='.($config['port'] ?? 3306)
                    .';dbname='.($config['database'] ?? '')
                    .';charset='.($config['charset'] ?? 'utf8mb4'),
            'pgsql' => 'pgsql:host='.($config['host'] ?? '127.0.0.1')
                .';port='.($config['port'] ?? 5432)
                .';dbname='.($config['database'] ?? '')
                .(isset($config['sslmode']) && $config['sslmode'] !== '' ? ';sslmode='.$config['sslmode'] : ''),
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

        $pdo = new PDO($dsn, $config['username'] ?? null, $config['password'] ?? null, $options);

        match ($driver) {
            'pgsql' => $this->configurePostgres($pdo),
            'sqlite' => $this->configureSqlite($pdo),
            default => null,
        };

        return $pdo;
    }

    private function configurePostgres(PDO $pdo): void
    {
        $schema = $this->config['schema'] ?? null;

        if (is_string($schema) && $schema !== '') {
            $schemas = array_map(
                static fn (string $name): string => '"'.str_replace('"', '""', trim($name)).'"',
                explode(',', $schema),
            );
            $pdo->exec('set search_path to '.implode(', ', $schemas));
        }
    }

    /**
     * Apply the SQLite PRAGMAs from the connection config. Values are checked
     * against a whitelist because PRAGMA arguments cannot be bound.
     */
    private function configureSqlite(PDO $pdo): void
    {
        $config = $this->config;

        if (array_key_exists('foreign_key_constraints', $config) && $config['foreign_key_constraints'] !== null) {
            $pdo->exec('PRAGMA foreign_keys = '.($config['foreign_key_constraints'] ? 'ON' : 'OFF'));
        }

        if (isset($config['busy_timeout'])) {
            $pdo->exec('PRAGMA busy_timeout = '.max(0, (int) $config['busy_timeout']));
        }

        $journal = strtoupper((string) ($config['journal_mode'] ?? ''));

        if (in_array($journal, ['DELETE', 'TRUNCATE', 'PERSIST', 'MEMORY', 'WAL', 'OFF'], true)) {
            $pdo->exec('PRAGMA journal_mode = '.$journal);
        }

        $synchronous = strtoupper((string) ($config['synchronous'] ?? ''));

        if (in_array($synchronous, ['OFF', 'NORMAL', 'FULL', 'EXTRA'], true)) {
            $pdo->exec('PRAGMA synchronous = '.$synchronous);
        }
    }

    public function getQueryGrammar(): Grammar
    {
        if ($this->grammar === null) {
            $this->grammar = match ($this->driver()) {
                'mysql' => new MySqlGrammar(),
                'pgsql' => new PostgresGrammar(),
                'sqlite' => new SqliteGrammar(),
                default => new Grammar($this->driver()),
            };

            $this->grammar->setTablePrefix($this->getPrefix());
        }

        return $this->grammar;
    }

    /**
     * Server version string as reported by PDO (e.g. "8.4.3", "10.11.6-MariaDB").
     * The "server_version" config key overrides it (no connection needed to
     * compile SQL for a known server).
     */
    public function serverVersion(): string
    {
        return $this->serverVersion ??= isset($this->config['server_version'])
            ? (string) $this->config['server_version']
            : (string) $this->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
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
     * Whether a table (name without the connection prefix) exists.
     */
    public function hasTable(string $table): bool
    {
        [$sql, $bindings] = $this->getQueryGrammar()->compileTableExists($table);

        return $this->selectOne($sql, $bindings) !== null;
    }

    /* ---------------------------------------------------------------------
     * Execution
     * ------------------------------------------------------------------ */

    /**
     * Execute a statement (reusing the cached prepared statement) and return it.
     *
     * @param array<int, mixed> $bindings
     */
    public function run(string $sql, array $bindings = [], bool $fresh = false): PDOStatement
    {
        $start = $this->isLogging() ? hrtime(true) : 0;

        for ($attempt = 1; ; $attempt++) {
            $statement = null;
            $sent = false;

            try {
                $statement = $this->prepared($sql, $fresh);
                $this->bind($statement, $bindings);
                $sent = true;
                $statement->execute();

                break;
            } catch (PDOException $exception) {
                // A statement that failed may be left unusable (SQLite reports
                // "bad parameter or other API misuse" on reuse): prepare it again.
                unset($this->statements[$sql]);

                $reconnects = $this->handleLoss($exception);
                @($statement = null);

                // The server may have executed a write before the connection
                // broke: only reads are sent a second time.
                if ($reconnects && $attempt === 1 && (!$sent || self::isRead($sql))) {
                    continue;
                }

                throw new QueryException($sql, array_values($bindings), $exception);
            }
        }

        $this->lastQueryTime = \time();

        if ($start !== 0) {
            $this->logQuery($sql, $bindings, $start);
        }

        return $statement;
    }

    /**
     * Fetch a prepared statement from the LRU cache, preparing it on a miss.
     */
    private function prepared(string $sql, bool $fresh): PDOStatement
    {
        if ($fresh || $this->statementCacheSize === 0) {
            return $this->pdo()->prepare($sql);
        }

        if (isset($this->statements[$sql])) {
            $statement = $this->statements[$sql];

            // Move to the most-recently-used end (O(1) with PHP's ordered hash).
            unset($this->statements[$sql]);

            return $this->statements[$sql] = $statement;
        }

        $statement = $this->pdo()->prepare($sql);

        if (count($this->statements) >= $this->statementCacheSize) {
            unset($this->statements[array_key_first($this->statements)]);
        }

        return $this->statements[$sql] = $statement;
    }

    /**
     * @param array<int, mixed> $bindings
     */
    private function bind(PDOStatement $statement, array $bindings): void
    {
        $position = 1;

        foreach ($bindings as $value) {
            // Booleans are sent as 1/0: PostgreSQL rejects PARAM_BOOL ("t"/"f")
            // for integer columns, while 1/0 works for integer and boolean
            // columns on every driver.
            if (is_bool($value)) {
                $value = (int) $value;
            } elseif ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            } elseif ($value instanceof \BackedEnum) {
                $value = $value->value;
            }

            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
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
        $statement = $this->run($sql, $bindings);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        return $row === false ? null : $row;
    }

    /**
     * Fetch rows directly into a declared-property class using PDO::FETCH_CLASS.
     *
     * The target class should expose public properties for the selected columns
     * and should not require constructor arguments.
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
        $start = $this->isLogging() ? hrtime(true) : 0;

        try {
            $this->pdo()->exec($sql);
        } catch (PDOException $exception) {
            $this->handleLoss($exception);

            throw new QueryException($sql, [], $exception);
        }

        $this->lastQueryTime = \time();

        if ($start !== 0) {
            $this->logQuery($sql, [], $start);
        }

        return true;
    }

    /**
     * Run a raw INSERT.
     *
     * @param array<int, mixed> $bindings
     */
    public function insert(string $sql, array $bindings = []): bool
    {
        return $this->statement($sql, $bindings);
    }

    /**
     * Run a raw UPDATE and return the number of affected rows.
     *
     * @param array<int, mixed> $bindings
     */
    public function update(string $sql, array $bindings = []): int
    {
        return $this->affectingStatement($sql, $bindings);
    }

    /**
     * Run a raw DELETE and return the number of affected rows.
     *
     * @param array<int, mixed> $bindings
     */
    public function delete(string $sql, array $bindings = []): int
    {
        return $this->affectingStatement($sql, $bindings);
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

    /* ---------------------------------------------------------------------
     * Query log / listeners
     * ------------------------------------------------------------------ */

    /**
     * Register a listener called after every query with (sql, bindings, ms).
     *
     * @param Closure(string, list<mixed>, float): void $listener
     */
    public function listen(Closure $listener): void
    {
        $this->listeners[] = $listener;
    }

    public function enableQueryLog(): void
    {
        $this->queryLog ??= [];
    }

    public function disableQueryLog(): void
    {
        $this->queryLog = null;
    }

    /**
     * @return list<array{query: string, bindings: list<mixed>, time: float}>
     */
    public function getQueryLog(): array
    {
        return $this->queryLog ?? [];
    }

    public function flushQueryLog(): void
    {
        if ($this->queryLog !== null) {
            $this->queryLog = [];
        }
    }

    private function isLogging(): bool
    {
        return $this->queryLog !== null || $this->listeners !== [];
    }

    /**
     * @param array<int, mixed> $bindings
     */
    private function logQuery(string $sql, array $bindings, int $start): void
    {
        $time = round((hrtime(true) - $start) / 1_000_000, 3);
        $bindings = array_values($bindings);

        if ($this->queryLog !== null) {
            $this->queryLog[] = ['query' => $sql, 'bindings' => $bindings, 'time' => $time];
        }

        foreach ($this->listeners as $listener) {
            $listener($sql, $bindings, $time);
        }
    }

    /* ---------------------------------------------------------------------
     * Transactions
     * ------------------------------------------------------------------ */

    public function transactionLevel(): int
    {
        return $this->transactions;
    }

    public function inTransaction(): bool
    {
        return $this->transactions > 0;
    }

    /**
     * Whether the PDO handle has been opened (it is created lazily).
     */
    public function isConnected(): bool
    {
        return $this->pdo !== null;
    }

    public function beginTransaction(): void
    {
        if ($this->transactions === 0) {
            try {
                $this->pdo()->beginTransaction();
            } catch (PDOException $exception) {
                if (!$this->handleLoss($exception)) {
                    throw $exception;
                }

                $this->pdo()->beginTransaction();
            }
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

        if ($this->transactions > 1) {
            $this->transactions--;
            $this->pdo()->exec('RELEASE SAVEPOINT trans'.$this->transactions);

            return;
        }

        // Outermost level: whatever COMMIT does, the transaction is over.
        $this->transactions = 0;

        try {
            $this->pdo()->commit();
        } catch (PDOException $exception) {
            if (!$this->handleLoss($exception) && $this->pdo()->inTransaction()) {
                $this->pdo()->rollBack();
            }

            throw new QueryException('COMMIT', [], $exception);
        }
    }

    public function rollBack(): void
    {
        if ($this->transactions === 0) {
            return;
        }

        $this->transactions--;

        try {
            if ($this->transactions > 0) {
                $this->pdo()->exec('ROLLBACK TO SAVEPOINT trans'.$this->transactions);
            } elseif ($this->pdo()->inTransaction()) {
                // DDL commits implicitly on MySQL; PDO then has no transaction to undo.
                $this->pdo()->rollBack();
            }
        } catch (PDOException $exception) {
            // A server that lost the connection has rolled back already.
            $this->handleLoss($exception);

            if (!self::isLostConnection($exception)) {
                throw $exception;
            }
        }
    }

    /**
     * Run a callback inside a transaction. Nested calls use savepoints. The
     * outermost transaction is retried up to $attempts times when it fails
     * because of a deadlock / serialization failure.
     */
    public function transaction(callable $callback, int $attempts = 1): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            $level = $this->transactions;
            $this->beginTransaction();

            try {
                $result = $callback($this);
            } catch (Throwable $exception) {
                if ($this->transactions > $level) {
                    $this->rollBack();
                }

                if ($level === 0 && $attempt < $attempts && self::isConcurrencyError($exception)) {
                    continue;
                }

                throw $exception;
            }

            try {
                $this->commit();
            } catch (QueryException $exception) {
                if ($level === 0 && $attempt < $attempts && self::isConcurrencyError($exception)) {
                    continue;
                }

                throw $exception;
            }

            return $result;
        }
    }

    /**
     * Deadlocks and serialization failures: retrying the transaction may
     * succeed.
     */
    public static function isConcurrencyError(Throwable $exception): bool
    {
        $pdoException = $exception instanceof PDOException ? $exception : $exception->getPrevious();

        if (!$pdoException instanceof PDOException) {
            return false;
        }

        $state = (string) ($pdoException->errorInfo[0] ?? $pdoException->getCode());

        if ($state === '40001' || $state === '40P01') {
            return true;
        }

        $message = strtolower($pdoException->getMessage());

        foreach (['deadlock found', 'deadlock detected', 'database is locked', 'database table is locked', 'lock wait timeout exceeded'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the server closed the connection (restart, timeout, KILL).
     */
    public static function isLostConnection(Throwable $exception): bool
    {
        $pdoException = $exception instanceof PDOException ? $exception : $exception->getPrevious();

        if (!$pdoException instanceof PDOException) {
            return false;
        }

        $state = (string) ($pdoException->errorInfo[0] ?? $pdoException->getCode());

        // Other states belong to a living connection, whatever their message quotes.
        if ($state !== 'HY000' && !str_starts_with($state, '08') && !str_starts_with($state, '57P0')) {
            return false;
        }

        // MySQL: server shutdown, killed, gone away, lost during query, idle timeout.
        if (in_array($pdoException->errorInfo[1] ?? null, [1053, 1927, 2006, 2013, 4031], true)) {
            return true;
        }

        $message = strtolower($pdoException->getMessage());

        foreach ([
            'terminating connection',
            'server closed the connection',
            'no connection to the server',
            'could not receive data from server',
            'could not send data to server',
            'ssl connection has been closed',
            'eof detected',
        ] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Forget a connection that the server closed; the next query opens a new one.
     *
     * Inside a transaction it is kept: its statements must go on failing, a new
     * connection would execute the remaining ones without the transaction.
     *
     * @return bool Whether the next query uses a new connection
     */
    private function handleLoss(PDOException $exception): bool
    {
        if ($this->pdo === null || !self::isLostConnection($exception)) {
            return false;
        }

        $this->lostTime = \time();

        if ($this->transactions > 0) {
            return false;
        }

        $this->closePdo();

        return true;
    }

    private static function isRead(string $sql): bool
    {
        return preg_match('/^[\s(]*(select|show)\b/i', $sql) === 1;
    }

    private function closePdo(): void
    {
        // PDO says goodbye to the server: that gives a notice when it is gone.
        @($this->statements = []);
        @($this->pdo = null);
    }

    public function ping(): bool
    {
        try {
            $this->pdo()->query('SELECT 1');
            $this->lastQueryTime = \time();

            return true;
        } catch (PDOException $exception) {
            $this->handleLoss($exception);

            return false;
        } catch (Throwable) {
            return false;
        }
    }

    public function getLostTime(): int
    {
        return $this->lostTime;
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
        $this->closePdo();
        $this->grammar = null;
        $this->transactions = 0;
        $this->lastQueryTime = 0;
        $this->serverVersion = null;
    }
}
