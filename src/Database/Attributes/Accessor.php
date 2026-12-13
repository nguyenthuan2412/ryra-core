<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;

/**
 * Marks a method as an accessor for the given attribute.
 *
 * #[Accessor('full_name')]
 * public function computeFullName(mixed $value): string { ... }
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Accessor
{
    public function __construct(public readonly string $attribute)
    {
    }
}
