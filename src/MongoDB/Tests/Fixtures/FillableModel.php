<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests\Fixtures;

use Ryra\Core\Database\Attributes\Accessor;
use Ryra\Core\Database\Attributes\Appends;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Hidden;
use Ryra\Core\Database\Attributes\Mutator;
use Ryra\Core\MongoDB\Attributes\Collection;
use Ryra\Core\MongoDB\Attributes\Schema;
use Ryra\Core\MongoDB\Model\Model;

#[Collection('fillable_docs')]
#[Fillable(['name'])]
#[Hidden(['password'])]
#[Appends(['display_name'])]
#[Schema([
    'name' => ['type' => 'string', 'required' => true],
    'age' => ['type' => 'int'],
    'password' => ['type' => 'string'],
])]
class FillableModel extends Model
{
    #[Accessor('display_name')]
    public function displayName(mixed $value): string
    {
        return 'User:'.($this->attributes['name'] ?? '');
    }

    #[Mutator('password')]
    public function hashPassword(mixed $value): string
    {
        return 'hashed:'.((string) $value);
    }
}
