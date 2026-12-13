<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Exceptions;

use RuntimeException;
use Throwable;

final class QueryException extends RuntimeException
{
    /**
     * @param array<int, mixed> $bindings
     */
    public function __construct(
        public readonly string $sql,
        public readonly array $bindings,
        Throwable $previous,
    ) {
        parent::__construct(
            'Database query failed: '.$previous->getMessage().' (SQL: '.$sql.')',
            (int) $previous->getCode(),
            $previous,
        );
    }
}
