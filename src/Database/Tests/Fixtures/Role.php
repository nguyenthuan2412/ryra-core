<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests\Fixtures;

use Ryra\Core\Database\Casts\AsInteger;
use Ryra\Core\Database\Attributes\Casts;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Relations\BelongsToMany;

#[Table('roles')]
#[Casts(['id' => AsInteger::class])]
#[Fillable(['name'])]
class Role extends Model
{
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'role_user', 'role_id', 'user_id');
    }
}
