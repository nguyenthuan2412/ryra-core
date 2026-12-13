<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;

/**
 * Appends computed accessors to arrays/JSON output.
 *
 * #[Appends(['full_name'])]
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class Appends
{
    /**
     * @param list<string> $attributes
     */
    public function __construct(public readonly array $attributes)
    {
    }
}
