<?php

namespace Ryra\Core\Support\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Support\EnumUtil;

enum Format: string
{
    use EnumUtil;

    case Date = 'date';
    case Text = 'text';
    case None = '';
}

enum Level: int
{
    use EnumUtil;

    case Low = 0;
    case High = 1;
}

class EnumUtilTest extends TestCase
{
    public function test_lists(): void
    {
        $this->assertSame(['Date', 'Text', 'None'], Format::keys());
        $this->assertSame([0, 1], Level::values());
        $this->assertSame(['Low' => 0, 'High' => 1], Level::toArray());
        $this->assertSame('{"Low":0,"High":1}', Level::toJson());
    }

    public function test_in_and_key_exists(): void
    {
        $this->assertTrue(Format::in('text'));
        $this->assertFalse(Format::in('Text'));
        $this->assertTrue(Level::in(1));
        $this->assertTrue(Level::in('1'));
        $this->assertFalse(Level::in(9));
        $this->assertTrue(Format::keyExists('Text'));
        $this->assertFalse(Format::keyExists('text'));
    }

    public function test_search(): void
    {
        $this->assertSame('Text', Format::search('text'));
        $this->assertFalse(Format::search('nope'));
        $this->assertSame('High', Level::search('1'));
        $this->assertFalse(Level::search('1', true));
        $this->assertSame('High', Level::search(1, true));
        $this->assertSame('None', Format::search(static fn (string $value, string $name): bool => $name === 'None'));
    }

    /** "date" is the name of a PHP function, so it is called instead of compared. */
    public function test_search_a_value_that_is_also_a_function_name(): void
    {
        $this->assertSame('Date', Format::search('date'));
        $this->assertSame('Date', Format::search('date', true));
        $this->assertSame('Text', Format::search([$this, 'isText']), 'other callables still work');
    }

    public function test_in_refuses_values_of_another_type(): void
    {
        $this->assertFalse(Level::in('abc'));
        $this->assertFalse(Level::in([]));
        $this->assertFalse(@Format::in(null), 'null is not the empty string');
    }

    public function isText(string $value): bool
    {
        return $value === 'text';
    }
}
