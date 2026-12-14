<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests\Fixtures;

use Ryra\Core\MongoDB\Attributes\Schema;
use Ryra\Core\MongoDB\Model\Model;

#[Schema([
    'title' => 'string',
])]
class PlainModel extends Model
{
}
