<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Casts;

use Ryra\Core\Database\Model;

/**
 * Read as string.
 *
 *     #[Casts(['code' => AsString::class])]
 */
final class AsString implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return (string) $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }
}
