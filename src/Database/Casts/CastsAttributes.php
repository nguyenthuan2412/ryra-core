<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Casts;

use Ryra\Core\Database\Model;

/**
 * Contract for custom cast classes referenced from #[Casts([...])].
 *
 * #[Casts(['settings' => MoneyCast::class])]
 */
interface CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed;

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed;
}
