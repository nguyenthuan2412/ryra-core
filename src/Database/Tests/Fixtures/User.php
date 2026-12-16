<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests\Fixtures;

use Ryra\Core\Database\Casts\AsArray;
use Ryra\Core\Database\Casts\AsBoolean;
use Ryra\Core\Database\Casts\AsDateTime;
use Ryra\Core\Database\Casts\AsInteger;
use Ryra\Core\Database\Attributes\Accessor;
use Ryra\Core\Database\Attributes\Appends;
use Ryra\Core\Database\Attributes\Casts;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Hidden;
use Ryra\Core\Database\Attributes\Mutator;
use Ryra\Core\Database\Attributes\SoftDeletes;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Attributes\Timestamps;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Relations\BelongsToMany;
use Ryra\Core\Database\Relations\HasMany;
use Ryra\Core\Database\Relations\HasOne;
use Ryra\Core\Database\Relations\MorphMany;

#[Table('users')]
#[Timestamps]
#[SoftDeletes]
#[Casts([
    'id' => AsInteger::class,
    'is_active' => AsBoolean::class,
    'settings' => AsArray::class,
    'joined_at' => AsDateTime::class,
])]
#[Fillable(['name', 'email', 'password', 'is_active', 'score', 'settings', 'joined_at'])]
#[Hidden(['password'])]
#[Appends(['display_name'])]
class User extends Model
{
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user', 'user_id', 'role_id');
    }

    public function comments(): MorphMany
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', 1);
    }

    #[Accessor('display_name')]
    public function displayName(mixed $value): string
    {
        return 'User:'.($this->attributes['name'] ?? '');
    }

    #[Mutator('password')]
    public function hashPassword(mixed $value): string
    {
        return 'hashed:'.$value;
    }
}
