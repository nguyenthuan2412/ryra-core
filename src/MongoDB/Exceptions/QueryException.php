<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Wraps low-level MongoDB driver errors with a consistent exception type.
 */
final class QueryException extends RuntimeException
{
    public function __construct(string $message, int $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
