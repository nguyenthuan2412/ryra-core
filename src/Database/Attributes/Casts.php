<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Attributes;

use Attribute;

/**
 * Maps attribute names to cast classes (CastsAttributes classes or enum classes).
 *
 * #[Casts([
 *     'id'         => AsInteger::class,
 *     'is_active'  => AsBoolean::class,
 *     'settings'   => AsArray::class,
 *     'created_at' => AsDateTime::class,
 *     'status'     => OrderStatus::class, // enum
 * ])]
 *
 * String names such as 'int' or 'json' are not accepted.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class Casts
{
    /**
     * @param array<string, class-string<\Ryra\Core\Database\Casts\CastsAttributes>|class-string<\UnitEnum>> $map
     */
    public function __construct(public readonly array $map)
    {
    }
}
