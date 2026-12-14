<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests\Fixtures;

use Ryra\Core\Database\Attributes\Casts;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Relations\MorphTo;

#[Table('comments')]
#[Casts(['id' => 'int', 'commentable_id' => 'int'])]
#[Fillable(['commentable_id', 'commentable_type', 'body'])]
class Comment extends Model
{
    public function commentable(): MorphTo
    {
        return $this->morphTo('commentable');
    }
}
