<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;

/**
 * Hides attributes/relations from array/JSON serialization.
 *
 * #[Hidden(['password', 'remember_token'])]
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class Hidden
{
    /**
     * @param list<string> $columns
     */
    public function __construct(public readonly array $columns)
    {
    }
}
