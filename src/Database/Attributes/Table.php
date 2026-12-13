<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;

/**
 * Declares the physical table (and optional connection) for a model.
 *
 * #[Table('users')]
 * #[Table('users', connection: 'analytics')]
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Table
{
    public function __construct(
        public readonly string $name,
        public readonly ?string $connection = null,
    ) {
    }
}
