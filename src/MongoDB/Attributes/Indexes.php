<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Attributes;

use Attribute;

/**
 * Declares MongoDB indexes for a model. Indexes are created explicitly with
 * Model::createIndexes(), never during validation/write.
 *
 * #[Indexes([
 *     ['key' => ['email' => 1], 'unique' => true],
 *     ['key' => ['created_at' => 1], 'expireAfterSeconds' => 86400],
 * ])]
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class Indexes
{
    /**
     * @param list<array<string, mixed>> $indexes
     */
    public function __construct(public readonly array $indexes)
    {
    }
}
