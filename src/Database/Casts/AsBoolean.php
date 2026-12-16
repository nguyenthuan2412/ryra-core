<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Casts;

use Ryra\Core\Database\Model;

/**
 * Read as bool; stored as 0/1.
 *
 *     #[Casts(['is_active' => AsBoolean::class])]
 */
final class AsBoolean implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return (bool) $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return is_bool($value) ? (int) $value : $value;
    }
}
