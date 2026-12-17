<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use Ryra\Core\Contracts\Database\ConnectionManager;

/**
 * Instance-based access to the DB connection registry, for services that
 * receive their database through the container ("database" /
 * ConnectionManager::class) instead of the static DB facade.
 *
 * Connections are resolved per call through DB::connection(), so pooled
 * (coroutine-bound) connections keep working. Any other method call
 * (table(), select(), transaction(), ...) is forwarded to the default
 * connection of the calling coroutine.
 *
 * @mixin Connection
 */
final class DatabaseManager implements ConnectionManager
{
    public function addConnection(string $name, array $config): void
    {
        DB::addConnection($name, $config);
    }

    public function getConnection(?string $name = null): Connection
    {
        return DB::connection($name);
    }

    public function connection(?string $name = null): Connection
    {
        return DB::connection($name);
    }

    public function getConfig(?string $name = null): ?array
    {
        return DB::getConfig($name);
    }

    public function setDefaultConnection(string $defaultConnection): static
    {
        DB::setDefault($defaultConnection);

        return $this;
    }

    public function getDefaultConnection(): ?string
    {
        return DB::getDefault();
    }

    public function disconnect(): void
    {
        DB::purge();
    }

    /**
     * Forward to the calling coroutine's default connection.
     *
     * @param array<int, mixed> $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return DB::connection()->{$method}(...$arguments);
    }
}
