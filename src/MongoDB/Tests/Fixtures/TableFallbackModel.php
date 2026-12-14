<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests\Fixtures;

use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\MongoDB\Attributes\Schema;
use Ryra\Core\MongoDB\Model\Model;

#[Table('legacy_users')]
#[Schema([
    'title' => 'string',
])]
class TableFallbackModel extends Model
{
}
