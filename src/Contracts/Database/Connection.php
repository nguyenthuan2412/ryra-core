<?php

declare(strict_types=1);

namespace Ryra\Core\Contracts\Database;

use Closure;
use Ryra\Core\Database\Query\Builder;

/**
 * A database connection (implemented by Ryra\Core\Database\Connection).
 *
 * Raw statements take "?" placeholders and a list of bindings; values are
 * never interpolated.
 */
interface Connection
{
    /** Driver name: "mysql", "pgsql" or "sqlite". */
    public function driver(): string;

    public function getName(): string;

    /** Table prefix added to every table name by the query builder. */
    public function getPrefix(): string;

    public function query(): Builder;

    public function table(string $table): Builder;

    /** Whether a table (name without the prefix) exists. */
    public function hasTable(string $table): bool;

    /**
     * @param array<int, mixed> $bindings
     *
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $bindings = []): array;

    /**
     * @param array<int, mixed> $bindings
     *
     * @return array<string, mixed>|null
     */
    public function selectOne(string $sql, array $bindings = []): ?array;

    /**
     * @param array<int, mixed> $bindings
     */
    public function insert(string $sql, array $bindings = []): bool;

    /**
     * @param array<int, mixed> $bindings
     *
     * @return int affected rows
     */
    public function update(string $sql, array $bindings = []): int;

    /**
     * @param array<int, mixed> $bindings
     *
     * @return int affected rows
     */
    public function delete(string $sql, array $bindings = []): int;

    /**
     * @param array<int, mixed> $bindings
     */
    public function statement(string $sql, array $bindings = []): bool;

    /**
     * @param array<int, mixed> $bindings
     */
    public function affectingStatement(string $sql, array $bindings = []): int;

    /** Run SQL without preparing it (DDL, multi-statement scripts). */
    public function unprepared(string $sql): bool;

    public function lastInsertId(?string $sequence = null): string;

    /**
     * Run $callback in a transaction (savepoints when nested); the outermost
     * transaction is retried up to $attempts times on deadlocks.
     */
    public function transaction(callable $callback, int $attempts = 1): mixed;

    public function beginTransaction(): void;

    public function commit(): void;

    public function rollBack(): void;

    public function transactionLevel(): int;

    public function inTransaction(): bool;

    /**
     * @param Closure(string, list<mixed>, float): void $listener
     */
    public function listen(Closure $listener): void;

    public function ping(): bool;

    public function isConnected(): bool;

    public function getLastQueryTime(): int;

    public function disconnect(): void;
}
