<?php

namespace Ryra\Core\ErrorHandler\Tests;

use ErrorException;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Coroutine\Exception\BatchException;
use Ryra\Core\ErrorHandler\ErrorRenderer\CliErrorRenderer;
use Ryra\Core\ErrorHandler\ErrorRenderer\HtmlErrorRenderer;
use Ryra\Core\ErrorHandler\ErrorRenderer\JsonErrorRenderer;
use Ryra\Core\ErrorHandler\Exception\DumperException;
use Swoole\Coroutine;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\VarDumper\VarDumper;
use Throwable;

class ErrorRendererTest extends TestCase
{
    private ?App $previousApp;
    private ?string $environment;
    private array $files = [];

    protected function setUp(): void
    {
        $instance = new \ReflectionProperty(App::class, 'instance');
        $this->previousApp = $instance->getValue();
        $instance->setValue(null, null);
        App::getInstance()->singleton('log', static fn() => new FakeLog());
        $this->environment = $_SERVER['APP_ENV'] ?? null;
        $_SERVER['APP_ENV'] = 'local';
        FakeLog::$messages = [];
        FakeLog::$failure = null;

        // Like in an application: a warning inside a renderer would break it.
        set_error_handler(static function (int $level, string $message, string $file, int $line) {
            if (error_reporting() & $level) {
                throw new ErrorException($message, 0, $level, $file, $line);
            }

            return false;
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        (new \ReflectionProperty(App::class, 'instance'))->setValue(null, $this->previousApp);
        FakeLog::$messages = null;
        FakeLog::$failure = null;
        array_map(unlink(...), $this->files);

        if ($this->environment === null) {
            unset($_SERVER['APP_ENV']);
        } else {
            $_SERVER['APP_ENV'] = $this->environment;
        }
    }

    private function cli(Throwable $e): string
    {
        $output = new BufferedOutput();
        \Termwind\renderUsing($output);

        try {
            CliErrorRenderer::render($e);
        } finally {
            \Termwind\renderUsing(null);
        }

        return str_replace("\u{a0}", ' ', $output->fetch());
    }

    /**
     * An exception with the given place and trace.
     */
    private function exception(string $message = 'boom', ?string $file = null, ?int $line = null, ?array $trace = null): Exception
    {
        $e = new Exception($message);

        foreach (['file' => $file, 'line' => $line, 'trace' => $trace] as $name => $value) {
            if ($value !== null) {
                (new \ReflectionProperty(Exception::class, $name))->setValue($e, $value);
            }
        }

        return $e;
    }

    private function source(int $lines): string
    {
        $file = $this->files[] = tempnam(sys_get_temp_dir(), 'ryra');
        file_put_contents($file, implode("\n", array_map(static fn(int $n) => "code $n;", range(1, $lines))));

        return $file;
    }

    // ==================== Console ====================

    public static function places(): array
    {
        return [
            'first line' => [20, 1, 1, 6],
            'line 5' => [20, 5, 1, 10],
            'line 6' => [20, 6, 1, 11],
            'middle' => [20, 10, 5, 15],
            'near the end' => [20, 17, 12, 20],
            'last line' => [20, 20, 15, 20],
            'one line' => [1, 1, 1, 1],
        ];
    }

    #[DataProvider('places')]
    public function test_cli_shows_the_code_around_the_error(int $lines, int $line, int $first, int $last): void
    {
        $output = $this->cli($this->exception('boom', $file = $this->source($lines), $line, []));
        preg_match_all('/^(.*?)\s*(\d+)\|code \d+;\s*$/mu', $output, $matches);

        $this->assertSame(range($first, $last), array_map(intval(...), $matches[2]));
        $this->assertSame([$line], array_values(array_map(
            intval(...),
            array_filter($matches[2], static fn($i) => str_contains($matches[1][$i], '≫'), ARRAY_FILTER_USE_KEY),
        )));
        $this->assertStringContainsString("at $file:$line", $output);
        $this->assertStringNotContainsString('Exception trace', $output);
    }

    public function test_cli_without_source_file(): void
    {
        foreach (["/app/a.php(3) : eval()'d code", 'Unknown'] as $file) {
            $output = $this->cli($this->exception('boom', $file, 0, []));
            $this->assertStringContainsString('boom', $output);
            $this->assertStringContainsString("at $file:0", $output);
        }
    }

    public function test_cli_shows_a_text_as_it_is(): void
    {
        $file = $this->files[] = tempnam(sys_get_temp_dir(), 'ryra');
        file_put_contents($file, "if (\$a<\$b && \$c->d()) {\n\techo '<div class=\"x\">&amp;</div>';\n}");
        $output = $this->cli($this->exception("a <b>bold</b> 1 < 2\nsecond \"line\" \xff", $file, 1, []));

        $this->assertStringContainsString('if ($a<$b && $c->d()) {', $output);
        $this->assertStringContainsString("    echo '<div class=\"x\">&amp;</div>';", $output);
        $this->assertStringContainsString('a <b>bold</b> 1 < 2', $output);
        $this->assertMatchesRegularExpression('/^\s*second "line"/m', $output);
    }

    public function test_cli_does_not_cut_a_long_message(): void
    {
        $words = implode(' ', array_map(static fn(int $n) => "word$n", range(1, 200)));
        $output = preg_replace('/\s+/', ' ', $this->cli($this->exception($words, 'none', 1, [])));
        $this->assertStringContainsString($words, $output);
    }

    public function test_cli_shows_three_frames(): void
    {
        $output = $this->cli($this->exception(trace: [
            ['class' => 'App\\Service', 'function' => 'run', 'file' => '/app/one.php', 'line' => 11],
            ['function' => '{closure:<x>}'],
            ['function' => 'three', 'file' => '/app/three.php', 'line' => 33],
            ['function' => 'hidden', 'file' => '/app/four.php', 'line' => 44],
        ]));

        $this->assertStringContainsString('Exception trace:', $output);
        $this->assertMatchesRegularExpression('/1\s+App\\\\Service::run\s+\/app\/one\.php:11/', $output);
        $this->assertMatchesRegularExpression('/2\s+\{closure:<x>\}\s+3\s+three\s+\/app\/three\.php:33/', $output);
        $this->assertStringNotContainsString('hidden', $output);
    }

    public static function severities(): array
    {
        return [
            [E_ERROR, 'Fatal Error'], [E_WARNING, 'Warning'], [E_PARSE, 'Parse Error'], [E_NOTICE, 'Notice'],
            [E_CORE_ERROR, 'Core Error'], [E_CORE_WARNING, 'Core Warning'], [E_COMPILE_ERROR, 'Compile Error'],
            [E_COMPILE_WARNING, 'Compile Warning'], [E_USER_ERROR, 'Custom Error'], [E_USER_WARNING, 'Custom Warning'],
            [E_USER_NOTICE, 'Custom Notice'], [E_RECOVERABLE_ERROR, 'Recoverable Error'],
            [E_DEPRECATED, 'Deprecated Warning'], [E_USER_DEPRECATED, 'User Deprecated Warning'], [0, 'Unknown Error'],
        ];
    }

    #[DataProvider('severities')]
    public function test_cli_title_of_an_error(int $severity, string $title): void
    {
        $output = $this->cli(new ErrorException('boom', 0, $severity, 'none', 1));
        $this->assertSame($title, trim(strtok(ltrim($output), "\n")));
    }

    public function test_cli_title_of_an_exception(): void
    {
        $this->assertSame(\DomainException::class, trim(strtok(ltrim($this->cli(new \DomainException('boom'))), "\n")));
    }

    public function test_cli_logs_the_error(): void
    {
        $e = new Exception('boom');
        $this->cli($e);
        $this->assertSame([$e], FakeLog::$messages);
    }

    public function test_cli_shows_nothing_in_production(): void
    {
        $_SERVER['APP_ENV'] = 'production';
        $e = new Exception('boom');
        $this->assertSame('', $this->cli($e));
        $this->assertSame([$e], FakeLog::$messages);
    }

    public function test_cli_when_the_log_fails(): void
    {
        $file = $this->files[] = tempnam(sys_get_temp_dir(), 'ryra');
        $previous = ini_set('error_log', $file);
        FakeLog::$failure = new Exception('disk full');

        try {
            $this->assertStringContainsString('boom', $this->cli(new Exception('boom')));
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $this->assertStringContainsString('boom', file_get_contents($file));
        $this->assertStringContainsString('The error could not be logged: disk full', file_get_contents($file));
    }

    public function test_cli_dumps_the_variables_of_dd(): void
    {
        $dumped = [];
        $previous = VarDumper::setHandler(static function (mixed $value, string|int|null $label) use (&$dumped) {
            $dumped[] = [$label, $value];
        });

        try {
            $this->assertSame('', $this->cli(new DumperException('a', 'c', name: 'b')));
        } finally {
            VarDumper::setHandler($previous);
        }

        $this->assertEquals([[1, 'a'], [2, 'c'], ['name', 'b']], $dumped);
        $this->assertSame([], FakeLog::$messages);
    }

    // ==================== HTML ====================

    public function test_html(): void
    {
        $this->expectOutputString('');
        $response = HtmlErrorRenderer::render(new Exception('boom <script>x</script>'));
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('text/html; charset=utf-8', $response->headers->get('content-type'));
        $this->assertStringContainsString('boom &lt;script&gt;x&lt;/script&gt;', $response->getContent());
        $this->assertStringNotContainsString('boom <script>x', $response->getContent());
    }

    public function test_html_of_two_requests_at_the_same_time(): void
    {
        $pages = [];

        Coroutine\run(static function () use (&$pages) {
            foreach (['first', 'second', 'third'] as $name) {
                Coroutine::create(static function () use ($name, &$pages) {
                    $pages[$name] = HtmlErrorRenderer::render(new Exception("error-of-$name"))->getContent();
                });
            }
        });

        $this->assertCount(3, $pages);

        foreach ($pages as $name => $page) {
            foreach (array_keys($pages) as $other) {
                $this->assertSame($name === $other, str_contains($page, "error-of-$other"), "$other in the page of $name");
            }
        }
    }

    private function streamed(object $response): string
    {
        $callback = (new \ReflectionProperty($response, 'callback'))->getValue($response);

        return implode('', iterator_to_array($callback(), false));
    }

    public function test_html_dumps_the_variables_of_dd(): void
    {
        for ($request = 1; $request <= 2; $request++) {
            $response = HtmlErrorRenderer::render(new DumperException('one-value', ['key' => 'two-value'], static fn() => 1));
            $html = $this->streamed($response);
            $this->assertSame(500, $response->getStatusCode());
            $this->assertStringContainsString('one-value', $html);
            $this->assertStringContainsString('two-value', $html);
            $this->assertStringContainsString('Closure()', $html);
            $this->assertSame(1, substr_count($html, 'Sfdump = window.Sfdump'), "The script is needed once in response $request.");
        }
    }

    // ==================== JSON ====================

    public function test_json(): void
    {
        $e = $this->exception('boom', '/app/a.php', 7, [
            ['function' => 'f', 'class' => 'C', 'type' => '->', 'file' => '/app/b.php', 'line' => 8, 'args' => [fopen('php://memory', 'r'), NAN]],
        ]);
        $response = JsonErrorRenderer::render($e);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('application/json', $response->headers->get('content-type'));
        $this->assertStringContainsString("{\n    \"message\": \"boom\"", $response->getContent());
        $this->assertSame([
            'message' => 'boom',
            'exception' => Exception::class,
            'file' => '/app/a.php',
            'line' => 7,
            'trace' => [['function' => 'f', 'class' => 'C', 'type' => '->', 'file' => '/app/b.php', 'line' => 8]],
        ], json_decode($response->getContent(), true));
    }

    public function test_json_of_a_message_that_is_not_utf8(): void
    {
        $data = json_decode(JsonErrorRenderer::render(new Exception("file \xff.txt"))->getContent(), true);
        $this->assertSame("file \u{fffd}.txt", $data['message']);
    }

    public function test_json_of_a_batch(): void
    {
        $batch = new BatchException(['a' => new Exception('one'), 'b' => new \LogicException('two')], []);
        $data = json_decode(JsonErrorRenderer::render($batch)->getContent(), true);
        $errors = $data['coroutine_errors'];

        $this->assertSame(['a', 'b'], array_keys($errors));
        $this->assertSame(['one', Exception::class], [$errors['a']['message'], $errors['a']['exception']]);
        $this->assertSame(['two', \LogicException::class], [$errors['b']['message'], $errors['b']['exception']]);
        $this->assertArrayNotHasKey('coroutine_errors', json_decode(JsonErrorRenderer::render(new Exception())->getContent(), true));
    }
}
