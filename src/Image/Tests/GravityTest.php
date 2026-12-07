<?php

namespace Ryra\Core\Image\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Image\Support\Gravity;

class GravityTest extends TestCase
{
    #[DataProvider('aliases')]
    public function test_normalises_aliases(string $input, string $expected): void
    {
        $this->assertSame($expected, Gravity::normalise($input));
    }

    public static function aliases(): array
    {
        return [
            'centre'          => ['centre', 'center'],
            'top'             => ['top', 'north'],
            'top-left'        => ['top-left', 'northwest'],
            'bottom right'    => ['bottom right', 'southeast'],
            'right'           => ['right', 'east'],
            'unknown'         => ['somewhere', 'center'],
            'sharp north east' => ['north east', 'northeast'],
        ];
    }

    public function test_offset_for_top_left(): void
    {
        $this->assertSame([0, 0], Gravity::offset('top left', 100, 100, 20, 20));
    }

    public function test_offset_for_center(): void
    {
        $this->assertSame([40, 40], Gravity::offset('center', 100, 100, 20, 20));
    }

    public function test_offset_for_bottom_right(): void
    {
        $this->assertSame([80, 80], Gravity::offset('bottom right', 100, 100, 20, 20));
    }
}
