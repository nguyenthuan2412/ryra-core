<?php

namespace Ryra\Core\Snowflake;

interface SequenceResolver
{
    /**
     * The sequence number for this time unit: 0 for its first id, then 1, 2... Above the
     * generator's maximum, the generator moves on to the next unit.
     */
    public function sequence(int $currentTime): int;
}
