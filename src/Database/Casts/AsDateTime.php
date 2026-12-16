<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Casts;

use Ryra\Core\Database\Model;

/**
 * Read as DateTimeImmutable; DateTimeInterface values are stored as 'Y-m-d H:i:s'.
 *
 *     #[Casts(['published_at' => AsDateTime::class])]
 */
final class AsDateTime implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value instanceof \DateTimeImmutable) {
            return $value;
        }

        return $value instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($value)
            : new \DateTimeImmutable((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
    }
}
