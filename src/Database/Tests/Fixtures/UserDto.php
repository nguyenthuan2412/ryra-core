<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests\Fixtures;

class UserDto
{
    public int $id;

    public string $name;

    /** @var list<PostDto> */
    public array $posts = [];
}
