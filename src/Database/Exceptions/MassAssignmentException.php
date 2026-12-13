<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Exceptions;

use RuntimeException;

final class MassAssignmentException extends RuntimeException
{
    public function __construct(string $key)
    {
        parent::__construct('Attribute ['.$key.'] is not mass assignable.');
    }
}
