<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Database\Collection;
use Ryra\Core\Database\Paginator;

class PaginatorTest extends TestCase
{
    public function test_count_and_is_empty(): void
    {
        $empty = new Paginator(new Collection([]), 0, 10, 1);
        $paginator = new Paginator(new Collection([1, 2, 3]), 12, 3, 2);

        $this->assertSame(0, $empty->count());
        $this->assertTrue($empty->isEmpty());
        $this->assertSame(3, $paginator->count());
        $this->assertFalse($paginator->isEmpty());
    }

    public function test_last_page_and_has_more_pages(): void
    {
        $paginator = new Paginator(new Collection([]), 25, 10, 2);

        $this->assertSame(3, $paginator->lastPage());
        $this->assertTrue($paginator->hasMorePages());

        $last = new Paginator(new Collection([]), 25, 10, 3);
        $this->assertFalse($last->hasMorePages());
    }

    public function test_last_page_with_invalid_per_page(): void
    {
        $paginator = new Paginator(new Collection([]), 25, 0, 1);

        $this->assertSame(1, $paginator->lastPage());
    }

    public function test_get_iterator(): void
    {
        $paginator = new Paginator(new Collection(['a', 'b']), 2, 10, 1);

        $this->assertSame(['a', 'b'], iterator_to_array($paginator->getIterator()));
        $this->assertSame(['a', 'b'], iterator_to_array($paginator));
    }

    public function test_to_array_and_json_serialize(): void
    {
        $paginator = new Paginator(new Collection([['id' => 1], ['id' => 2]]), 5, 2, 2);

        $expected = [
            'data' => [['id' => 1], ['id' => 2]],
            'total' => 5,
            'per_page' => 2,
            'current_page' => 2,
            'last_page' => 3,
        ];

        $this->assertSame($expected, $paginator->toArray());
        $this->assertSame($expected, $paginator->jsonSerialize());
    }
}
