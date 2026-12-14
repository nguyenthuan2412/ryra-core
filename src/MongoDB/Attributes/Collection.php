<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Attributes;

use Attribute;

/**
 * Defines the MongoDB collection used by a model.
 *
 * #[Collection('users')]
 * #[Collection('users', connection: 'analytics')]
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Collection
{
    public function __construct(
        public readonly string $name,
        public readonly ?string $connection = null,
    ) {
    }
}
