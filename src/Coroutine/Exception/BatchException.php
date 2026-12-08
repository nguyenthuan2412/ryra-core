<?php

namespace Ryra\Core\Coroutine\Exception;

class BatchException extends RuntimeException
{
    /**
     * @param array<int|string, \Throwable> $exceptions Exceptions from child coroutines, key corresponding to key task
     * @param array<int|string, mixed> $results Partial result (successful task still has value)
     */
    public function __construct(
        private readonly array $exceptions,
        private readonly array $results = [],
    ) {
        $count = count($exceptions);
        $keys  = implode(', ', array_keys($exceptions));
        parent::__construct("$count coroutine(s) failed in batch (keys: $keys).");
    }

    /**
     * Get all exceptions from child coroutines.
     *
     * @return array<int|string, \Throwable>
     */
    public function getExceptions(): array
    {
        return $this->exceptions;
    }

    /**
     * Get exception of a task by key.
     */
    public function getException(int|string $key): ?\Throwable
    {
        return $this->exceptions[$key] ?? null;
    }

    /**
     * Partial result — successful task still has value, error task is null.
     *
     * @return array<int|string, mixed>
     */
    public function getResults(): array
    {
        return $this->results;
    }

    /**
     * Check if the specific key is corrupted.
     */
    public function hasException(int|string $key): bool
    {
        return isset($this->exceptions[$key]);
    }
}
