<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;

/**
 * Enables soft deletion instead of hard deletion.
 *
 * #[SoftDeletes]
 * #[SoftDeletes('removed_at')]
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class SoftDeletes
{
    public function __construct(public readonly string $column = 'deleted_at')
    {
    }
}
