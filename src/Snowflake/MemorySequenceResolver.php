<?php

namespace Ryra\Core\Snowflake;

/**
 * Counts the ids of each time unit inside this process. Coroutines cannot interleave inside
 * sequence(): it does no I/O.
 */
class MemorySequenceResolver implements SequenceResolver
{
    /** How many time units are remembered: enough for idForTimestamp() going back and forth. */
    public const int REMEMBERED = 1024;

    /** @var array<int, int> */
    private array $sequences = [];

    public function sequence(int $currentTime): int
    {
        if (isset($this->sequences[$currentTime])) {
            return ++$this->sequences[$currentTime];
        }

        if (\count($this->sequences) >= self::REMEMBERED) {
            unset($this->sequences[array_key_first($this->sequences)]);
        }

        return $this->sequences[$currentTime] = 0;
    }
}
