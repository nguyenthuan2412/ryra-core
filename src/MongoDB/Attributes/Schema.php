<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Attributes;

use Attribute;

/**
 * Mongoose-like schema definition for a MongoDB model.
 *
 * #[Schema([
 *     'name' => ['type' => 'string', 'required' => true, 'minLength' => 2],
 *     'email' => ['type' => 'string', 'required' => true, 'match' => '/^.+@.+$/'],
 *     'age' => ['type' => 'int', 'min' => 0],
 *     'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
 *     'address' => ['type' => 'object', 'schema' => [
 *         'city' => ['type' => 'string', 'required' => true],
 *     ]],
 * ])]
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Schema
{
    /**
     * @param array<string, mixed> $definition
     */
    public function __construct(
        public readonly array $definition,
        public readonly bool $strict = true,
    ) {
    }
}
