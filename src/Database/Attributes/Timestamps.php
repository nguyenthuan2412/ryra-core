<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;

/**
 * Enables automatic created_at / updated_at maintenance.
 *
 * #[Timestamps]
 * #[Timestamps(createdAt: 'created_on', updatedAt: 'updated_on')]
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Timestamps
{
    public function __construct(
        public readonly string $createdAt = 'created_at',
        public readonly string $updatedAt = 'updated_at',
    ) {
    }
}
