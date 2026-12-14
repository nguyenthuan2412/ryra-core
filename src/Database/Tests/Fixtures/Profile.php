<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests\Fixtures;

use Ryra\Core\Database\Attributes\Casts;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Relations\BelongsTo;

#[Table('profiles')]
#[Casts(['id' => 'int', 'user_id' => 'int'])]
#[Fillable(['user_id', 'bio'])]
class Profile extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
