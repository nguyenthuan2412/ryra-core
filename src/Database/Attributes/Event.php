<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;
use Stringable;

/**
 * Marks a model method as a listener for the given model event.
 *
 *     #[Event('saving')]
 *     public function beforeSave(): void
 *     {
 *         // ...
 *     }
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Event implements Stringable
{
    public function __construct(public readonly string $event)
    {
    }

    public function __toString(): string
    {
        return $this->event;
    }
}
