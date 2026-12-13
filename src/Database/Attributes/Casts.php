<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;

/**
 * Maps attribute names to cast types.
 *
 * #[Casts([
 *     'id'         => 'int',
 *     'is_active'  => 'bool',
 *     'settings'   => 'json',
 *     'created_at' => 'datetime',
 * ])]
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class Casts
{
    /**
     * @param array<string, string> $map
     */
    public function __construct(public readonly array $map)
    {
    }
}
