<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;

/**
 * Marks a method as a mutator for the given attribute.
 *
 * #[Mutator('password')]
 * public function hashPassword(mixed $value): string { ... }
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Mutator
{
    public function __construct(public readonly string $attribute)
    {
    }
}
