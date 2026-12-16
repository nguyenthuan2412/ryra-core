<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Casts;

use Ryra\Core\Database\Model;

/**
 * JSON column read as an associative array; stored as JSON.
 *
 *     #[Casts(['settings' => AsArray::class])]
 */
final class AsArray implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return is_array($value) ? $value : (json_decode((string) $value, true) ?? []);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return self::toJson($value);
    }

    /**
     * Encode a value as JSON for storage (strings and null pass through).
     */
    public static function toJson(mixed $value): mixed
    {
        if ($value === null || is_string($value)) {
            return $value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
