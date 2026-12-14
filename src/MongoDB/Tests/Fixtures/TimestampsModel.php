<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests\Fixtures;

use Ryra\Core\Database\Attributes\Timestamps;
use Ryra\Core\MongoDB\Attributes\Collection;
use Ryra\Core\MongoDB\Attributes\Schema;
use Ryra\Core\MongoDB\Model\Model;

#[Collection('timed_docs')]
#[Timestamps]
#[Schema([
    'name' => ['type' => 'string', 'required' => true],
])]
class TimestampsModel extends Model
{
}
