<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;

/**
 * Whitelists attributes that may be mass assigned.
 *
 * #[Fillable(['name', 'email'])]
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class Fillable
{
    /**
     * @param list<string> $columns
     */
    public function __construct(public readonly array $columns)
    {
    }
}
