<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Casts;

use Ryra\Core\Database\Model;

/**
 * JSON column read as a stdClass object; stored as JSON.
 *
 *     #[Casts(['meta' => AsObject::class])]
 */
final class AsObject implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return is_array($value) ? (object) $value : (json_decode((string) $value) ?? null);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return AsArray::toJson($value);
    }
}
