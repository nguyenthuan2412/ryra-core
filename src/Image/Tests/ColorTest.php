<?php

namespace Ryra\Core\Image\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Image\Exceptions\ImageException;
use Ryra\Core\Image\Support\Color;

class ColorTest extends TestCase
{
    public function test_parses_short_hex(): void
    {
        $this->assertSame([255, 0, 0, 1.0], Color::parse('#f00'));
    }

    public function test_parses_long_hex_without_hash(): void
    {
        $this->assertSame([51, 102, 153, 1.0], Color::parse('336699'));
    }

    public function test_parses_hex_with_alpha(): void
    {
        [$r, $g, $b, $a] = Color::parse('#ff000080');

        $this->assertSame([255, 0, 0], [$r, $g, $b]);
        $this->assertEqualsWithDelta(0.5, $a, 0.01);
    }

    public function test_parses_named_colours(): void
    {
        $this->assertSame([255, 255, 255, 1.0], Color::parse('white'));
        $this->assertSame([0, 0, 0, 0.0], Color::parse('transparent'));
    }

    public function test_parses_rgb_string(): void
    {
        $this->assertSame([10, 20, 30, 1.0], Color::parse('rgb(10, 20, 30)'));
    }

    public function test_parses_array_with_alpha(): void
    {
        $this->assertSame([1, 2, 3, 0.5], Color::parse([1, 2, 3, 0.5]));

        [$r, $g, $b, $a] = Color::parse([1, 2, 3, 128]);
        $this->assertSame([1, 2, 3], [$r, $g, $b]);
        $this->assertEqualsWithDelta(0.5, $a, 0.01);
    }

    public function test_parses_integer_colour(): void
    {
        $this->assertSame([0x33, 0x66, 0x99, 1.0], Color::parse(0x336699));
    }

    public function test_rejects_invalid_colour(): void
    {
        $this->expectException(ImageException::class);
        $this->expectExceptionMessage('Invalid colour');

        Color::parse('not-a-colour');
    }
}
