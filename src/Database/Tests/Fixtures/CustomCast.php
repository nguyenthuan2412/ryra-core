<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests\Fixtures;

use Ryra\Core\Database\Casts\CastsAttributes;
use Ryra\Core\Database\Model;

class CustomCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return str_replace('stored:', '', (string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return 'stored:'.$value;
    }
}
