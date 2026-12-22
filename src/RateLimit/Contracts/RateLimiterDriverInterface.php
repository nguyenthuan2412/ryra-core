<?php

namespace Ryra\Core\RateLimit\Contracts;

interface RateLimiterDriverInterface
{
    /**
     * Atomic increment. Set TTL if key is new.
     * Returns new count after increment.
     */
    public function increment(string $key, int $ttl): int;

    /**
     * Get stored data array, null if not exists or expired.
     */
    public function getData(string $key): ?array;

    /**
     * Store data array with TTL (seconds).
     */
    public function setData(string $key, array $data, int $ttl): bool;

    /**
     * Read, change and store the data of a key in one atomic step: no other request reads or
     * changes it in between. Returns what the callback returned as its result.
     *
     * The callback may run more than once (for example when Redis sees that another request
     * changed the key first), so it must not have side effects.
     *
     * @param callable(?array $data): array{0: array, 1: mixed} $callback New data and result
     */
    public function update(string $key, int $ttl, callable $callback): mixed;

    /**
     * Delete key.
     */
    public function reset(string $key): bool;

    /**
     * Get remaining TTL in seconds.
     * Returns -1 if no TTL, -2 if key not exists.
     */
    public function ttl(string $key): int;
}
