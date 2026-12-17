<?php

declare(strict_types=1);

namespace Ryra\Core\Contracts\Database;

/**
 * Resolves named database connections (implemented by
 * Ryra\Core\Database\DatabaseManager, bound in the container as "database").
 */
interface ConnectionManager
{
    /**
     * @param array<string, mixed> $config
     */
    public function addConnection(string $name, array $config): void;

    /** The named connection, or the default one when $name is null. */
    public function getConnection(?string $name = null): Connection;

    /**
     * @return array<string, mixed>|null
     */
    public function getConfig(?string $name = null): ?array;

    public function setDefaultConnection(string $defaultConnection): static;

    public function getDefaultConnection(): ?string;

    public function disconnect(): void;
}
