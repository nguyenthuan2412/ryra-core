<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;

/**
 * Blacklists attributes from mass assignment.
 *
 * #[Guarded(['*'])]        // lock everything (use setAttribute explicitly)
 * #[Guarded(['is_admin'])]
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class Guarded
{
    /**
     * @param list<string> $columns
     */
    public function __construct(public readonly array $columns)
    {
    }
}
