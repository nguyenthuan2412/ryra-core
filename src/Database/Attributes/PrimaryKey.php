<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;

/**
 * Declares the primary key column and whether it is auto-incrementing.
 *
 * #[PrimaryKey('id')]
 * #[PrimaryKey('uuid', incrementing: false)]
 *
 * Casting the key value is done with #[Casts], like any other column.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class PrimaryKey
{
    public function __construct(
        public readonly string $column = 'id',
        public readonly bool $incrementing = true,
    ) {
    }
}
