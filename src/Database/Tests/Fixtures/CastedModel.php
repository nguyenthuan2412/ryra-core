<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests\Fixtures;

use Ryra\Core\Database\Casts\AsArray;
use Ryra\Core\Database\Casts\AsBoolean;
use Ryra\Core\Database\Casts\AsDateTime;
use Ryra\Core\Database\Casts\AsInteger;
use Ryra\Core\Database\Casts\AsObject;
use Ryra\Core\Database\Attributes\Casts;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\Model;

#[Table('casted_models')]
#[Casts([
    'id' => AsInteger::class,
    'flag' => AsBoolean::class,
    'payload' => AsArray::class,
    'meta' => AsObject::class,
    'status' => Status::class,
    'amount' => CustomCast::class,
    'happened_at' => AsDateTime::class,
])]
#[Fillable(['flag', 'payload', 'meta', 'status', 'amount', 'happened_at'])]
class CastedModel extends Model
{
}
