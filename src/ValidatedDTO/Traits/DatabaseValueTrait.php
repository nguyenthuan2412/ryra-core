<?php

namespace Ryra\Core\ValidatedDTO\Traits;

trait DatabaseValueTrait
{
    /**
     * Whether the value can be bound to a query. Arrays and booleans of a JSON body cannot be a key.
     */
    protected function isBindable(mixed $value): bool
    {
        return \is_string($value)
            || \is_int($value)
            || \is_float($value)
            || $value instanceof \BackedEnum
            || $value instanceof \DateTimeInterface;
    }
}
