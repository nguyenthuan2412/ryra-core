<?php

namespace Ryra\Core\Support\Tests;

use League\CommonMark\Extension\Attributes\AttributesExtension;
use League\CommonMark\Extension\Footnote\FootnoteExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Collection\Collection;
use Ryra\Core\Support\Str;
use Ryra\Core\Support\Stringable;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

class StrTest extends TestCase
{
    protected function tearDown(): void
    {
        Str::createRandomStringsNormally();
        Str::createUuidsNormally();
        Str::createUlidsNormally();
    }

    /**
     * method => list of [expected, subject, ...arguments]. The subject comes first in
     * both Str::method($subject, ...) and str($subject)->method(...).
     */
    public static function subjectFirst(): array
    {
        return [
            'after' => [['b@c', 'a@b@c', '@'], ['', 'a@', '@'], ['abc', 'abc', '@'], ['abc', 'abc', ''], ['o', 'chào', 'à']],
            'afterLast' => [['c', 'a@b@c', '@'], ['abc', 'abc', '@'], ['abc', 'abc', ''], ['UserProfile', 'App\Models\UserProfile', '\\']],
            'before' => [['a', 'a@b@c', '@'], ['', '@a', '@'], ['abc', 'abc', '@'], ['abc', 'abc', '']],
            'beforeLast' => [['a@b', 'a@b@c', '@'], ['chà', 'chào', 'o'], ['abc', 'abc', '@'], ['abc', 'abc', '']],
            'between' => [['b][c', 'a[b][c]d', '[', ']'], ['abc', 'abc', '', 'c'], ['abc', 'abc', 'a', '']],
            'betweenFirst' => [['b', 'a[b][c]d', '[', ']'], ['abc', 'abc', '', 'c'], ['abc', 'abc', 'a', '']],
            'ascii' => [['Xin chao Viet Nam', 'Xin chào Việt Nam'], ['Dang', 'Đặng']],
            'transliterate' => [['dang', 'đặng'], ['a?', 'a🚀']],
            'camel' => [['fooBar', 'foo_bar'], ['fooBar', 'Foo bar'], ['fooBar', 'foo-bar'], ['', '']],
            'studly' => [['FooBar', 'foo_bar'], ['FooBar', 'foo  bar'], ['FooBarBaz', 'fooBar-baz'], ['ÁnhDương', 'ánh_dương']],
            'kebab' => [['foo-bar', 'FooBar'], ['foo', 'foo']],
            'snake' => [['foo_bar', 'FooBar'], ['foo_bar', 'foo bar'], ['foo.bar', 'fooBar', '.'], ['foo', 'foo'], ['tên_người_dùng', 'tênNgườiDùng'], ['', '']],
            'charAt' => [['à', 'chào', 2], ['o', 'chào', -1], ['c', 'chào', -4], [false, 'chào', 4], [false, 'chào', -5], ['c', 'chào', 0], ['o', 'chào', 3]],
            'chopStart' => [['b.com', 'http://b.com', 'http://'], ['b', 'https://b', ['http://', 'https://']], ['b', 'b', 'x'], ['b', 'b', '']],
            'chopEnd' => [['a', 'a.php', '.php'], ['a', 'a.js', ['.php', '.js']], ['a', 'a', 'x']],
            'contains' => [[true, 'chào bạn', 'bạn'], [true, 'abc', ['x', 'c']], [false, 'abc', 'B'], [true, 'ĐẶNG', 'đặng', true], [false, 'abc', ''], [false, 'abc', []], [true, 'abc', new \ArrayIterator(['c'])]],
            'containsAll' => [[true, 'abc', ['a', 'c']], [false, 'abc', ['a', 'x']], [false, 'abc', ['A']], [true, 'ABC', ['a', 'c'], true], [true, 'abc', []]],
            'convertCase' => [['straße ss', 'STRAßE SS', MB_CASE_LOWER], ['ss', 'ß']],
            'deduplicate' => [['a b', 'a   b'], ['/a/b', '//a///b', '/'], ['a$b', 'a$$b', '$']],
            'endsWith' => [[true, 'chào', 'ào'], [true, 'abc', ['x', 'bc']], [false, 'abc', 'ab'], [false, 'abc', ''], [false, 'abc', []]],
            'startsWith' => [[true, 'chào', 'ch'], [true, 'abc', ['x', 'ab']], [false, 'abc', 'bc'], [false, 'abc', ''], [false, 'abc', []]],
            'finish' => [['a/', 'a', '/'], ['a/', 'a///', '/'], ['a$1', 'a', '$1']],
            'start' => [['/a', 'a', '/'], ['/a', '///a', '/']],
            'wrap' => [['"a"', 'a', '"'], ['<a>', 'a', '<', '>']],
            'unwrap' => [['a', '"a"', '"'], ['à', '<à>', '<', '>'], ['a', 'a>', '<', '>'], ['a>', 'a>', '<'], ['a', 'a', '"']],
            'isAscii' => [[true, 'abc'], [false, 'chào']],
            'isJson' => [[true, '{"a":1}'], [true, 'null'], [false, ''], [false, '{a}']],
            'isUrl' => [[true, 'https://a.com/b?c=d#e'], [true, 'http://localhost:8080'], [true, 'http://tiếngviệt.vn/đường'], [true, 'http://[::1]/'], [false, 'a.com'], [false, 'javascript:alert(1)'], [false, "http://a.com\n"], [false, '']],
            'isUuid' => [[true, '550e8400-e29b-41d4-a716-446655440000'], [true, '00000000-0000-0000-0000-000000000000'], [false, '550e8400-e29b-41d4-a716-44665544000g'], [false, '']],
            'isUlid' => [[true, '01ARZ3NDEKTSV4RRFFQ69G5FAV'], [false, '550e8400-e29b-41d4-a716-446655440000'], [false, '']],
            'length' => [[4, 'chào'], [5, 'chào', '8bit'], [0, '']],
            'limit' => [['chào', 'chào', 4], ['chà...', 'chào', 3], ['the quick…', 'the quick brown', 10, '…'], ['the...', 'the quick brown', 7, '...', true], ['the quick...', 'the quick brown', 9, '...', true], ['a b...', "<b>a\nb</b> cdef", 5, '...', true], ['日...', '日本語', 3]],
            'lower' => [['đặng', 'ĐẶNG']],
            'upper' => [['ĐẶNG', 'đặng']],
            'title' => [['Đặng Thị Ánh', 'đặng thị ánh'], ['Foo-Bar', 'FOO-bar']],
            'headline' => [['Foo Bar', 'fooBar'], ['Foo Bar', 'foo_bar'], ['Foo Bar Baz', 'foo-bar  baz'], ['', '']],
            'apa' => [['The Quick and the Dead', 'THE QUICK AND THE DEAD'], ['Title: A Story', 'title: a story'], ['Day-to-Day News', 'day-to-day news'], ['  ', '  '], ['Of Mice', 'of mice'], ['Yes! The End', 'yes! the end'], ['X And. The Y', 'x and. the y'], ['Le Chat et la Souris', 'le chat et la souris']],
            'lcfirst' => [['ánh Dương', 'Ánh Dương'], ['', '']],
            'ucfirst' => [['Ánh dương', 'ánh dương'], ['', '']],
            'words' => [['một hai...', 'một hai ba', 2], ['một hai', 'một hai', 2], ['một>', 'một hai', 1, '>'], ['', '', 2]],
            'mask' => [['x**', 'xyz', '*-', 1], ['***', 'xyz', '*', 0], ['ta*****', 'taylor@', '*', 2], ['ta**or', 'taylor', '*', 2, 2], ['tay***', 'taylor', '*', -3], ['***lor', 'taylor', '*', -20, 3], ['chà#', 'chào', '#', 3], ['abc', 'abc', '', 1], ['abc', 'abc', '*', 5]],
            'numbers' => [['0901234567', '(090) 123-4567'], ['', 'abc']],
            'padBoth' => [['__à___', 'à', 6, '_'], ['abc', 'abc', 2]],
            'padLeft' => [['__à', 'à', 3, '_'], ['  a', 'a', 3]],
            'padRight' => [['à__', 'à', 3, '_'], ['a  ', 'a', 3]],
            'parseCallback' => [[['Foo', 'bar'], 'Foo@bar', 'x'], [['Foo', 'x'], 'Foo', 'x'], [['Foo', null], 'Foo'], [["Foo@anonymous\0/a.php:1", 'x'], "Foo@anonymous\0/a.php:1", 'x'], [["Foo@anonymous\0/a.php:1", 'bar'], "Foo@anonymous\0/a.php:1@bar", 'x']],
            'position' => [[2, 'chào', 'à'], [false, 'chào', 'x'], [3, 'abcabc', 'a', 1]],
            'repeat' => [['ababab', 'ab', 3], ['', 'ab', 0]],
            'reverse' => [['oàhc', 'chào'], ['', '']],
            'slug' => [['dang-thi-anh', 'Đặng Thị Ánh'], ['a_b', 'a-b', '_'], ['hi-at-you', 'hi@you'], ['đặng-ánh', 'Đặng Ánh', '-', null], ['a-and-b', 'a & b', '-', 'en', ['&' => 'and']], ['', '!!!']],
            'squish' => [['a b c', "  a \n\t b　c  "], ['', '  ']],
            'trim' => [['a', " \u{200B}a\u{FEFF}\n"], ['a', '--a--', '-'], [" \xff", " \xff", '-']],
            'ltrim' => [['a ', " \u{200B}\n a "], ['a-', '-a-', '-']],
            'rtrim' => [[' a', " a \u{FEFF}\n"], ['-a', '-a-', '-']],
            'substr' => [['ào', 'chào', 2], ['hà', 'chào', 1, 2], ['o', 'chào', -1]],
            'substrCount' => [[2, 'abab', 'ab'], [1, 'abab', 'ab', 1], [1, 'abab', 'ab', 0, 3]],
            'substrReplace' => [['1X', '123', 'X', 1], ['1X3', '123', 'X', 1, 1], ['1X23', '123', 'X', 1, 0]],
            'take' => [['ch', 'chào', 2], ['ào', 'chào', -2], ['chào', 'chào', 9]],
            'ucsplit' => [[['foo', 'Bar', 'Ánh'], 'fooBarÁnh'], [[], '']],
            'wordCount' => [[2, 'hello world'], [1, 'a-b'], [0, '']],
            'wordWrap' => [["aa\nbb", 'aa bb', 2], ["ab<br>cd", 'abcd', 2, '<br>', true]],
            'toBase64' => [['Y2jDoG8=', 'chào']],
            'fromBase64' => [['chào', 'Y2jDoG8='], ['chào', 'Y2jDoG8=', true]],
            'excerpt' => [['is the ma', 'this is the main text', 'the', ['radius' => 3, 'omission' => '']], [null, 'abc', 'x'], ['abc', 'abc'], ['Đặng', 'Đặng', 'đặng']],
        ];
    }

    /**
     * method => list of [expected, subject, ...arguments]. Str::method(..., $subject) takes the subject last.
     */
    public static function subjectLast(): array
    {
        return [
            'is' => [[true, 'library/a', 'library/*'], [true, 'a', '*'], [true, 'a', 'a'], [true, "a\nb", 'a*'], [true, 'foo', ['x', 'f*']], [false, 'foo', 'bar*'], [false, 'a.b', 'a?b'], [false, 'a', []], [true, 'a#b', 'a#*'], [false, 'ab', 'b*']],
            'isMatch' => [[true, 'foo', '/o+/'], [true, 'foo', ['/x/', '/^f/']], [false, 'foo', '/x/']],
            'match' => [['oo', 'foo', '/o+/'], ['o', 'foo', '/f(o)/'], ['', 'foo', '/x/']],
            'matchAll' => [[['a1', 'a2'], 'a1 a2', '/a\d/'], [['1', '2'], 'a1 a2', '/a(\d)/'], [[], 'foo', '/x/']],
            'replaceArray' => [['1 2 ?', '? ? ?', '?', [1, 2]], ['a b', '? ?', '?', new \ArrayIterator(['a', 'b'])], ['?', '?', '?', [new \stdClass()]], ['a', 'a', '?', [1]]],
            'replaceFirst' => [['Xbab', 'abab', 'a', 'X'], ['abc', 'abc', '', 'X'], ['abc', 'abc', 'z', 'X'], ['chXo', 'chào', 'à', 'X']],
            'replaceLast' => [['abXb', 'abab', 'a', 'X'], ['abc', 'abc', '', 'X'], ['abc', 'abc', 'z', 'X']],
            'replaceStart' => [['Xbab', 'abab', 'a', 'X'], ['bab', 'bab', 'a', 'X'], ['abc', 'abc', '', 'X']],
            'replaceEnd' => [['abaX', 'abab', 'b', 'X'], ['aba', 'aba', 'b', 'X'], ['abc', 'abc', '', 'X']],
            'replace' => [['bXb', 'aXa', 'a', 'b'], ['12', 'ab', ['a', 'b'], ['1', '2']], ['12', 'ab', new \ArrayIterator(['a', 'b']), new \ArrayIterator(['1', '2'])], ['x', 'A', 'a', 'x', false], ['A', 'A', 'a', 'x']],
            'replaceMatches' => [['X-X', 'a1-b2', '/[a-z]\d/', 'X'], ['A1', 'a1', '/[a-z]/', static fn (array $m): string => strtoupper($m[0])], ['Xb', 'ab', '/[a-z]/', 'X', 1], ['Xb', 'ab', '/[a-z]/', static fn (): string => 'X', 1]],
            'remove' => [['bc', 'abac', 'a'], ['c', 'abac', ['a', 'b']], ['c', 'abac', new \ArrayIterator(['a', 'b'])], ['bc', 'AbAc', 'a', false], ['AbAc', 'AbAc', 'a']],
            'swap' => [['X0', 'foo0', ['foo' => 'X', 'o' => '-']]],
        ];
    }

    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Collection => $value->all(),
            $value instanceof Stringable => (string) $value,
            default => $value,
        };
    }

    private static function perMethod(array $table): array
    {
        return array_map(static fn (string $method, array $cases): array => [$method, $cases], array_combine(array_keys($table), array_keys($table)), $table);
    }

    public static function subjectFirstMethods(): array
    {
        return self::perMethod(self::subjectFirst());
    }

    public static function subjectLastMethods(): array
    {
        return self::perMethod(self::subjectLast());
    }

    #[DataProvider('subjectFirstMethods')]
    public function test_subject_first(string $method, array $cases): void
    {
        foreach ($cases as $i => $case) {
            $expected = array_shift($case);
            $this->assertSame($expected, self::plain(Str::$method(...$case)), "Str::$method #$i");
            $this->assertSame($expected, self::plain((new Stringable(array_shift($case)))->$method(...$case)), "fluent $method #$i");
        }
    }

    #[DataProvider('subjectLastMethods')]
    public function test_subject_last(string $method, array $cases): void
    {
        foreach ($cases as $i => $case) {
            $expected = array_shift($case);
            $subject = array_shift($case);
            $arguments = match ($method) {
                'replace', 'replaceMatches' => [$case[0], $case[1], $subject, ...array_slice($case, 2)],
                'remove' => [$case[0], $subject, ...array_slice($case, 1)],
                default => [...$case, $subject],
            };
            $this->assertSame($expected, self::plain(Str::$method(...$arguments)), "Str::$method #$i");

            if ($case !== [] && $case[0] instanceof \Iterator) {
                $case[0]->rewind();
            }

            $this->assertSame($expected, self::plain((new Stringable($subject))->$method(...$case)), "fluent $method #$i");
        }
    }

    public function test_doesnt_contain(): void
    {
        $this->assertTrue(Str::doesntContain('abc', 'x'));
        $this->assertFalse(Str::doesntContain('abc', ['x', 'A'], true));
    }

    public function test_validators_refuse_other_types(): void
    {
        foreach ([null, 5, 1.5, true, [], new \stdClass()] as $value) {
            $this->assertFalse(Str::isJson($value));
            $this->assertFalse(Str::isUrl($value));
            $this->assertFalse(Str::isUlid($value));
        }
    }

    public function test_is_url_with_protocols(): void
    {
        $this->assertTrue(Str::isUrl('ftp://a.com', ['http', 'ftp']));
        $this->assertFalse(Str::isUrl('ftp://a.com', ['http', 'https']));
    }

    public function test_random(): void
    {
        foreach ([0, 1, 16, 50] as $length) {
            $this->assertMatchesRegularExpression("/^[A-Za-z0-9]{{$length}}\z/", Str::random($length));
        }

        $this->assertSame(16, strlen(Str::random()));
        $this->assertNotSame(Str::random(), Str::random());
    }

    public function test_random_factories(): void
    {
        Str::createRandomStringsUsing(static fn (int $length): string => "r$length");
        $this->assertSame('r9', Str::random(9));

        Str::createRandomStringsUsingSequence([0 => 'a', 2 => 'c']);
        $this->assertSame('a', Str::random(5));
        $this->assertSame(5, strlen(Str::random(5)), 'a gap is a real random string');
        $this->assertSame('c', Str::random(5));
        $this->assertSame(5, strlen(Str::random(5)));

        Str::createRandomStringsUsingSequence([], static fn (int $length): string => 'missing');
        $this->assertSame('missing', Str::random());
    }

    public function test_password(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $this->assertMatchesRegularExpression('/^(?=.*[A-Za-z])(?=.*\d)(?=.*[^A-Za-z0-9])\S{8}\z/', Str::password(8));
            $this->assertMatchesRegularExpression('/^(?=.* ).{6}\z/', Str::password(6, spaces: true));
        }

        $this->assertSame(32, strlen(Str::password()));
        $this->assertMatchesRegularExpression('/^\d{12}\z/', Str::password(12, letters: false, symbols: false));
        $this->assertMatchesRegularExpression('/^[A-Za-z]{12}\z/', Str::password(12, numbers: false, symbols: false));
    }

    public function test_uuids(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4/', (string) Str::uuid());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7/', (string) Str::uuid7());
        $this->assertStringStartsWith('016f5e66-e800-7', (string) Str::uuid7(new \DateTimeImmutable('2020-01-01 00:00:00 UTC')));
        $this->assertNotEquals(Str::uuid(), Str::uuid());
    }

    public function test_uuid_factories(): void
    {
        Str::createUuidsUsing(static fn (): string => 'fixed');
        $this->assertSame(['fixed', 'fixed', 'fixed'], [Str::uuid(), Str::uuid7(), Str::orderedUuid()]);

        Str::createUuidsUsingSequence([0 => 'a', 2 => 'c']);
        $this->assertSame('a', Str::uuid());
        $this->assertTrue(Str::isUuid((string) Str::uuid()));
        $this->assertSame('c', Str::uuid());

        Str::createUuidsUsingSequence([], static fn (): string => 'missing');
        $this->assertSame('missing', Str::uuid());
    }

    public function test_freezing_uuids(): void
    {
        $frozen = Str::freezeUuids();
        $this->assertInstanceOf(AbstractUid::class, $frozen);
        $this->assertSame($frozen, Str::uuid());
        Str::createUuidsNormally();

        $inside = null;
        $frozen = Str::freezeUuids(static function (Uuid $uuid) use (&$inside): void {
            $inside = Str::uuid();
        });
        $this->assertSame($frozen, $inside);
        $this->assertNotEquals($frozen, Str::uuid());

        try {
            Str::freezeUuids(static fn () => throw new \LogicException());
        } catch (\LogicException) {
        }
        $this->assertNotSame(Str::uuid(), Str::uuid(), 'unfrozen after an exception');
    }

    public function test_ulids(): void
    {
        $this->assertTrue(Str::isUlid((string) Str::ulid()));
        $this->assertStringStartsWith('01DXF6DT00', (string) Str::ulid(new \DateTimeImmutable('2020-01-01 00:00:00 UTC')));

        $ulid = new Ulid();
        Str::createUlidsUsing(static fn (): Ulid => $ulid);
        $this->assertSame($ulid, Str::ulid());

        Str::createUlidsUsingSequence([0 => $ulid, 2 => $ulid]);
        $this->assertSame($ulid, Str::ulid());
        $this->assertNotEquals($ulid, Str::ulid());
        $this->assertSame($ulid, Str::ulid());

        Str::createUlidsUsingSequence([], static fn (): Ulid => $ulid);
        $this->assertSame($ulid, Str::ulid());
        Str::createUlidsNormally();

        $frozen = Str::freezeUlids();
        $this->assertSame($frozen, Str::ulid());
        Str::createUlidsNormally();

        $inside = null;
        $frozen = Str::freezeUlids(static function () use (&$inside): void {
            $inside = Str::ulid();
        });
        $this->assertSame($frozen, $inside);
        $this->assertNotEquals($frozen, Str::ulid());
    }

    public function test_markdown(): void
    {
        $this->assertSame("<h1>Hi <strong>you</strong></h1>\n", Str::markdown('# Hi **you**'));
        $this->assertSame("<del>x</del>\n", Str::inlineMarkdown('~~x~~'));
        $this->assertSame("# Hi\n", Str::inlineMarkdown('# Hi'), 'no block elements');
        $this->assertSame("<p>a</p>\n", (string) str('<b>a</b>')->markdown(['html_input' => 'strip']));
        $this->assertSame("a\n", (string) str('<b>a</b>')->inlineMarkdown(['html_input' => 'strip']));

        $text = "Text[^1]\n\n[^1]: Note";
        $this->assertStringNotContainsString('footnote', Str::markdown($text));
        $this->assertStringContainsString('footnote', Str::markdown($text, [], [new FootnoteExtension()]));
        $this->assertStringContainsString('class="x"', Str::inlineMarkdown('*a*{.x}', [], [new AttributesExtension()]));
    }

    public function test_plural_and_singular(): void
    {
        $this->assertSame('children', Str::plural('child'));
        $this->assertSame('Users', Str::plural('User'));
        $this->assertSame('user', Str::plural('user', 1));
        $this->assertSame('related', Str::plural('related'));
        $this->assertSame('UserProfiles', Str::pluralStudly('UserProfile'));
        $this->assertSame('child', Str::singular('children'));
        $this->assertSame('USERS', Str::plural('USER'));
        $this->assertSame('users', Str::plural('user', [1, 2]));
        $this->assertSame('user', Str::plural('user', [1]));
        $this->assertSame('user', Str::plural('user', -1));
        $this->assertSame('users', Str::plural('user', 0));
        $this->assertSame('user ', Str::plural('user '), 'must end in a letter or digit');
        $this->assertSame('iPhones', Str::plural('iPhone'), 'mixed case is kept');
        $this->assertSame('users', (string) str('user')->plural());
        $this->assertSame('UserProfile', (string) str('UserProfile')->pluralStudly(1));
        $this->assertSame('user', (string) str('users')->singular());
    }

    public function test_ordered_uuid(): void
    {
        $first = (string) Str::orderedUuid();
        usleep(2000);

        $this->assertTrue(Str::isUuid($first));
        $this->assertGreaterThan($first, (string) Str::orderedUuid());
    }

    public function test_is_uuid_refuses_other_types(): void
    {
        foreach ([null, 5, [], new \stdClass(), str('a')] as $value) {
            $this->assertFalse(Str::isUuid($value));
        }

        $this->assertTrue(Str::isUuid(Str::uuid()), 'an uuid object');
    }

    public function test_excerpt_marks_what_was_cut(): void
    {
        $this->assertSame('...lo world he...', Str::excerpt('hello world hello', 'world', ['radius' => 3]));
        $this->assertSame('hello[..]', Str::excerpt('hello world', 'hello', ['radius' => 0, 'omission' => '[..]']));
        $this->assertSame('hello world', Str::excerpt('hello world', 'hello', ['radius' => 20]), 'nothing was cut');
        $this->assertSame('...'.str_repeat('a', 100).'b'.str_repeat('c', 100).'...', (string) str(str_repeat('a', 101).'b'.str_repeat('c', 101))->excerpt('b'));
    }

    public function test_chop_end_with_an_empty_needle(): void
    {
        $this->assertSame('abc', Str::chopEnd('abc', ''));
        $this->assertSame('ab', Str::chopEnd('abc', ['', 'c']));
    }

    public function test_substr_replace_counts_characters_not_bytes(): void
    {
        $this->assertSame('chXo', Str::substrReplace('chào', 'X', 2, 1));
        $this->assertSame('áX', Str::substrReplace('ánh', 'X', 1));
    }

    public function test_substr_replace_accepts_an_array_as_declared(): void
    {
        $this->assertSame(['aX', 'dX'], Str::substrReplace(['abc', 'def'], 'X', 1));
        $this->assertSame(['k' => 'áX', 'l' => 'Yào'], Str::substrReplace(['k' => 'ánh', 'l' => 'chào'], ['X', 'Y'], [1, 0], [2, 2]));

        $this->expectException(\InvalidArgumentException::class);
        Str::substrReplace('abc', 'X', [1]);
    }

    public function test_replace_and_remove_accept_an_iterable_subject_as_declared(): void
    {
        $this->assertSame(['b', 'cb'], Str::replace('a', 'b', ['a', 'ca']));
        $this->assertSame(['', 'c'], Str::remove('a', ['a', 'ca']));
        $this->assertSame(['k' => 'b'], Str::replace('a', 'b', new \ArrayIterator(['k' => 'a'])));
        $this->assertSame(['k' => 'c'], Str::remove('A', new \ArrayIterator(['k' => 'ca']), false));
    }

    public function test_squish_survives_invalid_utf8(): void
    {
        $this->assertSame("a \xff", Str::squish(" a  \xff "));
    }

    /** On ASCII text, characters and bytes are the same: PHP's own function is the reference. */
    public function test_substr_replace_follows_the_rules_of_php(): void
    {
        foreach (['', 'a', 'abcdef'] as $string) {
            foreach (range(-8, 8) as $offset) {
                foreach ([null, ...range(-8, 8)] as $length) {
                    foreach (['', 'XY', ['Z', 'W'], []] as $replace) {
                        $this->assertSame(
                            substr_replace($string, $replace, $offset, $length),
                            Str::substrReplace($string, $replace, $offset, $length),
                            json_encode([$string, $replace, $offset, $length])
                        );
                    }
                }
            }
        }

        $strings = ['abcdef', 'xyz', 'k' => 'q'];
        foreach (['R', ['R'], ['R', 'S', 'T']] as $replace) {
            foreach ([1, -1, [1], [0, 1, 2]] as $offset) {
                foreach ([null, 1, -1, [1], [1, 0, 9]] as $length) {
                    $this->assertSame(
                        substr_replace($strings, $replace, $offset, $length),
                        Str::substrReplace($strings, $replace, $offset, $length),
                        json_encode([$replace, $offset, $length])
                    );
                }
            }
        }
    }

    public function test_defaults(): void
    {
        $long = trim(str_repeat('a ', 150));

        $this->assertSame(str_repeat('a ', 99).'a...', Str::words($long));
        $this->assertSame(str_repeat('a ', 99).'a...', (string) str($long)->words());
        $this->assertSame(str_repeat('x', 100).'...', Str::limit(str_repeat('x', 101)));
        $this->assertSame(str_repeat('x', 100).'...', (string) str(str_repeat('x', 101))->limit());
        $this->assertSame(str_repeat('x', 75)."\ny", Str::wordWrap(str_repeat('x', 75).' y'));
        $this->assertSame(str_repeat('x', 75)."\ny", (string) str(str_repeat('x', 75).' y')->wordWrap());
        $this->assertSame(str_repeat('x', 80), Str::wordWrap(str_repeat('x', 80)), 'long words are not cut');
        $this->assertSame('a'.PHP_EOL, (string) str('a')->newLine());
        $this->assertSame('/a/b', (string) str('/a/b/c')->dirname());
        $this->assertSame(' a ', Str::padBoth('a', 3));
        $this->assertSame(' a ', (string) str('a')->padBoth(3));
        $this->assertSame('X', Str::substrReplace('abc', 'X'));
        $this->assertSame('X', (string) str('abc')->substrReplace('X'));
        $this->assertFalse(Str::fromBase64('Y2*', true));
        $this->assertSame('c', Str::fromBase64('Y2*'));
        $this->assertFalse(Str::doesntContain('abc', 'a'));
        $this->assertTrue(Str::doesntContain('abc', 'A'), 'case matters');
    }
}
