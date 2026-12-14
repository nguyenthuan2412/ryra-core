<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests\Fixtures;

use Ryra\Core\MongoDB\Attributes\Collection;
use Ryra\Core\MongoDB\Model\Model;

/**
 * Schema is returned by a static schema() method so closures can be used for
 * custom validators and default suppliers.
 */
#[Collection('validated_docs')]
class ValidatedModel extends Model
{
    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        return [
            'name' => [
                'type' => 'string',
                'required' => true,
                'default' => static fn (): string => 'Generated',
            ],
            'code' => [
                'type' => 'string',
                'required' => true,
                'validate' => [
                    'validator' => static fn (mixed $value): bool => is_string($value) && str_starts_with($value, 'OK-'),
                    'message' => 'Code must start with OK-.',
                ],
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['draft', 'published'],
                'default' => 'draft',
            ],
            'score' => [
                'type' => 'float',
                'min' => [0, 'Score cannot be negative.'],
                'max' => 100,
            ],
            'items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'schema' => [
                        'title' => ['type' => 'string', 'required' => true],
                    ],
                ],
                'minItems' => [1, 'At least one item is required.'],
            ],
            'unique_tags' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'uniqueItems' => true,
            ],
            'nullable' => [
                'type' => ['string', 'null'],
            ],
        ];
    }
}
