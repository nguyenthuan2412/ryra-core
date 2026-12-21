<?php

namespace Ryra\Core\Hashing\Hasher;

class ArgonHasher extends AbstractHasher
{
    /** The algorithm of password_hash(). */
    protected const string ALGORITHM = PASSWORD_ARGON2I;

    public function __construct(
        protected int $memoryCost = PASSWORD_ARGON2_DEFAULT_MEMORY_COST,
        protected int $timeCost = PASSWORD_ARGON2_DEFAULT_TIME_COST,
        protected int $threads = PASSWORD_ARGON2_DEFAULT_THREADS
    ) {}

    /**
     * Hash the given value.
     *
     * @param array{memory_cost?: int, time_cost?: int, threads?: int} $options
     */
    public function make(string $value, array $options = []): string
    {
        return \password_hash($value, static::ALGORITHM, $this->options($options));
    }

    /**
     * Check if the given hash has been hashed using the given options.
     */
    public function needsRehash(string $hashedValue, array $options = []): bool
    {
        return \password_needs_rehash($hashedValue, static::ALGORITHM, $this->options($options));
    }

    public function setThreads(int $threads): static
    {
        $this->threads = $threads;
        return $this;
    }

    public function setTimeCost(int $timeCost): static
    {
        $this->timeCost = $timeCost;
        return $this;
    }

    public function setMemoryCost(int $memoryCost): static
    {
        $this->memoryCost = $memoryCost;
        return $this;
    }

    public function threads(array $options = []): int
    {
        return (int) ($options['threads'] ?? $this->threads);
    }

    public function timeCost(array $options = []): int
    {
        return (int) ($options['time_cost'] ?? $this->timeCost);
    }

    public function memoryCost(array $options = []): int
    {
        return (int) ($options['memory_cost'] ?? $this->memoryCost);
    }

    /**
     * @return array{memory_cost: int, time_cost: int, threads: int}
     */
    protected function options(array $options): array
    {
        return [
            'memory_cost' => $this->memoryCost($options),
            'time_cost' => $this->timeCost($options),
            'threads' => $this->threads($options),
        ];
    }
}
