<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests\Fixtures;

use Ryra\Core\Database\Attributes\Casts;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Model;

#[Table('casted_models')]
#[Casts([
    'id' => 'int',
    'flag' => 'bool',
    'payload' => 'json',
    'meta' => 'object',
    'status' => Status::class,
    'amount' => CustomCast::class,
    'happened_at' => 'datetime',
])]
#[Fillable(['flag', 'payload', 'meta', 'status', 'amount', 'happened_at'])]
class CastedModel extends Model
{
}
