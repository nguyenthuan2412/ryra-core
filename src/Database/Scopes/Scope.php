<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Scopes;

use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;

/**
 * A global scope is applied to every query for a model unless explicitly
 * removed with withoutGlobalScope()/withoutGlobalScopes().
 */
interface Scope
{
    public function apply(Builder $builder, Model $model): void;
}
