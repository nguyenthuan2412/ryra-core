<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests\Fixtures;

use Ryra\Core\Database\Attributes\Hidden;
use Ryra\Core\Database\Attributes\Timestamps;
use Ryra\Core\MongoDB\Attributes\Collection;
use Ryra\Core\MongoDB\Attributes\Indexes;
use Ryra\Core\MongoDB\Attributes\Schema;
use Ryra\Core\MongoDB\Model\Model;

#[Collection('users')]
#[Schema([
    '_id' => ['type' => 'objectId'],
    'name' => ['type' => 'string', 'required' => true, 'minLength' => 2, 'maxLength' => 50],
    'email' => ['type' => 'string', 'required' => true, 'match' => '/^[^@\s]+@[^@\s]+\.[^@\s]+$/'],
    'age' => ['type' => 'int', 'min' => 0, 'max' => 150],
    'active' => ['type' => 'bool', 'default' => true],
    'role' => ['type' => 'string', 'enum' => ['admin', 'user'], 'default' => 'user'],
    'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'default' => []],
    'address' => ['type' => 'object', 'schema' => [
        'city' => ['type' => 'string', 'required' => true],
        'zip' => ['type' => 'string', 'match' => '/^\d{5}$/'],
    ]],
    'meta' => ['type' => 'object', 'schema' => [
        'score' => ['type' => 'float', 'min' => 0],
        'note' => ['type' => 'string', 'maxLength' => 100],
    ]],
    'secret' => ['type' => 'string'],
    'created_at' => ['type' => 'date'],
    'updated_at' => ['type' => 'date'],
])]
#[Timestamps]
#[Hidden(['secret'])]
#[Indexes([
    ['key' => ['email' => 1], 'unique' => true],
    ['key' => ['age' => 1]],
])]
class User extends Model
{
}
