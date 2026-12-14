<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests\Fixtures;

enum Status: string
{
    case Draft = 'draft';
    case Published = 'published';
}
