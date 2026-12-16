<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests\Fixtures;

use Ryra\Core\Database\Casts\AsInteger;
use Ryra\Core\Database\Attributes\Casts;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Attributes\Timestamps;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Relations\BelongsTo;
use Ryra\Core\Database\Relations\MorphMany;

#[Table('posts')]
#[Timestamps]
#[Casts(['id' => AsInteger::class, 'user_id' => AsInteger::class])]
#[Fillable(['user_id', 'title', 'body'])]
class Post extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function comments(): MorphMany
    {
        return $this->morphMany(Comment::class, 'commentable');
    }
}
