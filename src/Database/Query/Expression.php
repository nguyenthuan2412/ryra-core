<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Query;

/**
 * Wraps a raw SQL fragment so it is never quoted or bound as a value.
 */
final class Expression
{
    public function __construct(public readonly string $value)
    {
    }
}
