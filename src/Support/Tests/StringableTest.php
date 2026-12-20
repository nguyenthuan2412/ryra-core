<?php

namespace Ryra\Core\Support\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Collection\Collection;
use Ryra\Core\Support\Str;
use Ryra\Core\Support\Stringable;
use Symfony\Component\VarDumper\VarDumper;

/** Methods shared with Str are covered, fluent and static alike, by StrTest. */
class StringableTest extends TestCase
{
    private function s(string $value): Stringable
    {
        return new Stringable($value);
    }

    public function test_creation(): void
    {
        $this->assertSame('a', (string) str('a'));
        $this->assertSame('a', (string) Str::of('a'));
        $this->assertSame('', (string) new Stringable());
        $this->assertSame('5', (string) new Stringable(5));
    }

    public function test_every_step_returns_a_new_instance(): void
    {
        $original = $this->s('a');
        $changed = $original->append('b', 'c')->prepend('x', 'y');

        $this->assertSame('xyabc', (string) $changed);
        $this->assertSame('a', (string) $original);
    }

    public function test_methods_without_a_str_twin(): void
    {
        $this->assertSame('a'.PHP_EOL.PHP_EOL, (string) $this->s('a')->newLine(2));
        $this->assertSame('b', (string) $this->s('/a/b.php')->basename('.php'));
        $this->assertSame('/a', (string) $this->s('/a/b/c')->dirname(2));
        $this->assertSame('ab', (string) $this->s('<p>a<b>b</b></p>')->stripTags());
        $this->assertSame('a<b>b</b>', (string) $this->s('<p>a<b>b</b></p>')->stripTags('<b>'));
        $this->assertSame('cba', (string) $this->s('abc')->pipe(static fn (Stringable $s): string => strrev((string) $s)));
        $this->assertTrue($this->s('foo')->test('/o/'));
        $this->assertSame(['a', 'b,c'], $this->s('a,b,c')->explode(',', 2)->all());
        $this->assertSame(['chà', 'o'], $this->s('chào')->split(3)->all());
        $this->assertSame(['a', 'b'], $this->s('a,b')->split('/,/')->all());
        $this->assertSame([], $this->s('')->split('/,/', -1, PREG_SPLIT_NO_EMPTY)->all());
        $this->assertSame([12, 'abc'], $this->s('12 abc')->scan('%d %s')->all());
    }

    public function test_exactly_and_empty(): void
    {
        $this->assertTrue($this->s('a')->exactly('a'));
        $this->assertTrue($this->s('a')->exactly($this->s('a')));
        $this->assertFalse($this->s('a')->exactly('A'));
        $this->assertTrue($this->s('')->isEmpty());
        $this->assertFalse($this->s('0')->isEmpty());
        $this->assertTrue($this->s('0')->isNotEmpty());
    }

    public function test_conversions(): void
    {
        $this->assertSame('a', $this->s('a')->value());
        $this->assertSame('a', $this->s('a')->toString());
        $this->assertSame('"chào"', json_encode($this->s('chào'), JSON_UNESCAPED_UNICODE));
        $this->assertSame(12, $this->s('12abc')->toInteger());
        $this->assertSame(255, $this->s('ff')->toInteger(16));
        $this->assertSame(1.5, $this->s('1.5')->toFloat());

        foreach (['1' => true, 'on' => true, 'yes' => true, 'true' => true, '0' => false, 'off' => false, 'abc' => false, '' => false] as $value => $expected) {
            $this->assertSame($expected, $this->s((string) $value)->toBoolean());
        }

        $this->assertSame('2024-02-03 04:05:06', $this->s('2024-02-03 04:05:06')->toDate()->format('Y-m-d H:i:s'));
        $this->assertSame('2024-02-03 Asia/Ho_Chi_Minh', $this->s('03/02/2024')->toDate('d/m/Y', 'Asia/Ho_Chi_Minh')->format('Y-m-d e'));
    }

    public function test_array_and_property_access(): void
    {
        $s = $this->s('abc');

        $this->assertTrue(isset($s[0]));
        $this->assertFalse(isset($s[3]));
        $this->assertSame('b', $s[1]);
        $s[1] = 'X';
        $this->assertSame('aXc', (string) $s);
        $this->assertSame('AXC', (string) $s->upper);
    }

    public function test_dump_returns_the_string(): void
    {
        $dumped = [];
        $previous = VarDumper::setHandler(static function (mixed $value) use (&$dumped): void {
            $dumped[] = $value;
        });

        try {
            $this->assertSame('a', (string) $this->s('a')->dump('b'));
        } finally {
            VarDumper::setHandler($previous);
        }

        $this->assertSame(['a', 'b'], $dumped);
    }

    public static function conditions(): array
    {
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        return [
            'whenContains' => ['whenContains', ['a'], 'abc', 'xyz'],
            'whenContainsAll' => ['whenContainsAll', [['a', 'b']], 'abc', 'axx'],
            'whenEmpty' => ['whenEmpty', [], '', 'a'],
            'whenNotEmpty' => ['whenNotEmpty', [], 'a', ''],
            'whenEndsWith' => ['whenEndsWith', ['c'], 'abc', 'cab'],
            'whenStartsWith' => ['whenStartsWith', ['a'], 'abc', 'cab'],
            'whenExactly' => ['whenExactly', ['a'], 'a', 'b'],
            'whenNotExactly' => ['whenNotExactly', ['a'], 'b', 'a'],
            'whenIs' => ['whenIs', ['a*'], 'abc', 'cab'],
            'whenIsAscii' => ['whenIsAscii', [], 'a', 'à'],
            'whenIsUuid' => ['whenIsUuid', [], $uuid, 'a'],
            'whenIsUlid' => ['whenIsUlid', [], '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'a'],
            'whenTest' => ['whenTest', ['/a/'], 'abc', 'xyz'],
        ];
    }

    #[DataProvider('conditions')]
    public function test_conditions(string $method, array $arguments, string $matching, string $other): void
    {
        $yes = static fn (Stringable $s): Stringable => $s->append('!');
        $no = static fn (Stringable $s): Stringable => $s->append('?');

        $this->assertSame("$matching!", (string) $this->s($matching)->$method(...[...$arguments, $yes, $no]));
        $this->assertSame("$other?", (string) $this->s($other)->$method(...[...$arguments, $yes, $no]));
        $this->assertSame($other, (string) $this->s($other)->$method(...[...$arguments, $yes]));
        $this->assertSame($matching, (string) $this->s($matching)->$method(...[...$arguments, static fn () => null]));
    }

    public function test_when_and_unless(): void
    {
        $yes = static fn (Stringable $s, mixed $value): Stringable => $s->append((string) $value);
        $no = static fn (Stringable $s, mixed $value): Stringable => $s->append('no');

        $this->assertSame('a5', (string) $this->s('a')->when(5, $yes, $no));
        $this->assertSame('ano', (string) $this->s('a')->when(0, $yes, $no));
        $this->assertSame('a', (string) $this->s('a')->when(0, $yes));
        $this->assertSame('a0', (string) $this->s('a')->unless(0, $yes, $no));
        $this->assertSame('ano', (string) $this->s('a')->unless(5, $yes, $no));
        $this->assertSame('a', (string) $this->s('a')->unless(5, $yes));
    }

    #[DataProvider('conditions')]
    public function test_a_condition_can_return_another_value(string $method, array $arguments, string $matching, string $other): void
    {
        $this->assertSame('value', $this->s($matching)->$method(...[...$arguments, static fn (): string => 'value']));
        $this->assertFalse($this->s($other)->$method(...[...$arguments, static fn (): string => 'value', static fn (): bool => false]));
    }

    /** Str::excerpt() relies on this. */
    public function test_a_closure_as_condition_is_called(): void
    {
        $isB = static fn (Stringable $s): bool => $s->exactly('b');
        $mark = static fn (Stringable $s): Stringable => $s->append('!');

        $this->assertSame('a', (string) $this->s('a')->when($isB, $mark));
        $this->assertSame('a!', (string) $this->s('a')->unless($isB, $mark));
        $this->assertSame('a1', (string) $this->s('a')->when(
            static fn (Stringable $s): int => $s->length(),
            static fn (Stringable $s, int $length): Stringable => $s->append((string) $length)
        ), 'the callback gets the result');
    }

    public function test_a_falsy_result_is_not_dropped(): void
    {
        $this->assertSame(0, $this->s('a')->when(true, static fn (): int => 0));
        $this->assertFalse($this->s('a')->unless(false, static fn (): bool => false));
    }

    public function test_class_basename(): void
    {
        foreach (['App\Models\User' => 'User', 'User' => 'User', '\User' => 'User', '' => ''] as $class => $name) {
            $this->assertSame($name, (string) $this->s($class)->classBasename());
        }
    }

    public function test_scan_an_empty_string(): void
    {
        $this->assertSame([], array_filter($this->s('')->scan('%d')->all()));
    }

    public function test_a_character_cannot_be_removed_by_offset(): void
    {
        $s = $this->s('abc');

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Cannot unset string offsets');
        unset($s[0]);
    }

    public function test_collections_share_the_same_conditions(): void
    {
        $empty = new Collection();
        $full = new Collection([1]);

        $this->assertSame([], $empty->whenEmpty(static fn (): array => []));
        $this->assertSame(0, $full->whenNotEmpty(static fn (): int => 0));
        $this->assertFalse($full->unlessEmpty(static fn (): bool => false));
        $this->assertSame('', $empty->unlessNotEmpty(static fn (): string => ''));
        $this->assertSame($full, $full->whenEmpty(static fn (): int => 0));
        $this->assertSame($full, $full->when(static fn (Collection $c): bool => $c->count() > 1, static fn (): int => 0));
        $this->assertSame($full, $full->whenNotEmpty(static fn () => null));
    }
}
