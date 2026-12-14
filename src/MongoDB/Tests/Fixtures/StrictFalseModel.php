<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests\Fixtures;

use Ryra\Core\MongoDB\Attributes\Collection;
use Ryra\Core\MongoDB\Attributes\Schema;
use Ryra\Core\MongoDB\Model\Model;

#[Collection('flex_docs')]
#[Schema([
    'name' => ['type' => 'string', 'required' => true],
], strict: false)]
class StrictFalseModel extends Model
{
}
