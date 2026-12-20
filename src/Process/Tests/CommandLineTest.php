<?php

namespace Ryra\Core\Process\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Process\CommandLine;

class CommandLineTest extends TestCase
{
    public static function commands(): array
    {
        return [
            'simple' => ['php artisan serve', ['php', 'artisan', 'serve']],
            'spaces around and between' => ["  echo \t a\n b  ", ['echo', 'a', 'b']],
            'every white space' => ["\va \t\r\n\v\f b\f", ['a', 'b']],
            'double quotes' => ['echo "hello  world" x', ['echo', 'hello  world', 'x']],
            'single quotes' => ["php -r 'echo \"a\";'", ['php', '-r', 'echo "a";']],
            'quote inside a word' => ['--name="John Doe" a\'b c\'d', ['--name=John Doe', 'ab cd']],
            'empty argument' => ['echo "" \'\' b', ['echo', '', '', 'b']],
            'escaped quotes' => ['echo "say \"hi\"" it\\\'s', ['echo', 'say "hi"', "it's"]],
            'escaped space and backslash' => ['a\\ b c\\\\d "e\\\\f"', ['a b', 'c\\d', 'e\\f']],
            'class names' => ['make App\\Models\\User "App\\New Name"', ['make', 'App\\Models\\User', 'App\\New Name']],
            'backslash at the end' => ['dir C:\\', ['dir', 'C:\\']],
            'backslash in single quotes' => ["a 'b\\'", ['a', 'b\\']],
            'shell signs are text' => ['a|b && c > $X ; `d`', ['a|b', '&&', 'c', '>', '$X', ';', '`d`']],
            'new line in quotes' => ["echo \"a\nb\"", ['echo', "a\nb"]],
            'utf-8' => ['echo "Thuận ơi" chào', ['echo', 'Thuận ơi', 'chào']],
            'zero' => ['0 0 "0"', ['0', '0', '0']],
            'nothing' => ["  \n", []],
        ];
    }

    #[DataProvider('commands')]
    public function test_parse(string $command, array $arguments): void
    {
        $this->assertSame($arguments, CommandLine::parse($command));
    }

    public static function openQuotes(): array
    {
        return [["echo it's"], ['echo "a'], ['echo "a\\"'], ['"'], ["a 'b' '"]];
    }

    #[DataProvider('openQuotes')]
    public function test_an_open_quote_is_refused(string $command): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A quote is not closed in the command: ' . $command);
        CommandLine::parse($command);
    }

    public function test_a_long_argument(): void
    {
        $text = str_repeat('a b\\"', 200_000);
        $this->assertSame(['echo', str_replace('\\"', '"', $text)], CommandLine::parse("echo \"$text\""));
    }
}
