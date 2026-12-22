<?php

namespace Ryra\Core\ErrorHandler\Tests;

use ErrorException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\ErrorHandler\ErrorHandlerProvider;
use Ryra\Core\ErrorHandler\Handler;
use Ryra\Core\Process\Process;
use Ryra\Core\Process\ProcessResult;
use Swoole\Coroutine;

class HandlerTest extends TestCase
{
    private int $level;
    private array $settings;

    protected function setUp(): void
    {
        $this->level = error_reporting();
        $this->settings = ['display_errors' => ini_get('display_errors'), 'log_errors' => ini_get('log_errors')];
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Handler::class, 'stopping'))->setValue(null, false);
        error_reporting($this->level);

        foreach ($this->settings as $name => $value) {
            ini_set($name, (string) $value);
        }
    }

    private function handled(callable $callback): mixed
    {
        (new Handler())->registerErrorHandler();

        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }

    // ==================== In this process ====================

    public static function errors(): array
    {
        return [
            'warning of PHP' => [static fn() => file_get_contents('/ryra/nope'), E_WARNING, 'Failed to open stream'],
            'undefined variable' => [static fn() => $nope, E_WARNING, 'Undefined variable $nope'],
            'warning' => [static fn() => trigger_error('careful', E_USER_WARNING), E_USER_WARNING, 'careful'],
            'notice' => [static fn() => trigger_error('look', E_USER_NOTICE), E_USER_NOTICE, 'look'],
            'deprecation' => [static fn() => trigger_error('old', E_USER_DEPRECATED), E_USER_DEPRECATED, 'old'],
        ];
    }

    #[DataProvider('errors')]
    public function test_an_error_becomes_an_exception(callable $code, int $severity, string $message): void
    {
        try {
            $this->handled($code);
            $this->fail('Nothing was thrown.');
        } catch (ErrorException $e) {
            $this->assertSame($severity, $e->getSeverity());
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertSame(__FILE__, $e->getFile());
            $this->assertGreaterThan(0, $e->getLine());
        }
    }

    public function test_a_suppressed_error_is_not_thrown(): void
    {
        $this->handled(function () {
            error_clear_last();
            $this->assertFalse(@file_get_contents('/ryra/nope'));
            $this->assertStringContainsString('/ryra/nope', error_get_last()['message']);
            $this->assertTrue(@trigger_error('old', E_USER_DEPRECATED));
        });
    }

    public function test_a_process_with_a_terminal_works(): void
    {
        if (!\Symfony\Component\Process\Process::isPtySupported()) {
            $this->markTestSkipped('No pseudo terminal here.');
        }

        // Symfony reads a closed terminal with "@fread".
        $this->assertSame("a\r\n", $this->handled(static fn() => (new Process())->pty()->run('echo a')->output()));
    }

    public function test_errors_after_a_suppressed_one_are_thrown(): void
    {
        $this->expectException(ErrorException::class);
        $this->handled(static function () {
            @file_get_contents('/ryra/nope');
            file_get_contents('/ryra/nope');
        });
    }

    public function test_suppressing_in_one_coroutine_does_not_hide_the_errors_of_another(): void
    {
        $thrown = [];

        $this->handled(static function () use (&$thrown) {
            Coroutine\run(static function () use (&$thrown) {
                $wait = static function (): void {
                    Coroutine::sleep(0.05);
                    trigger_error('inside', E_USER_WARNING);
                };

                Coroutine::create(static function () use ($wait, &$thrown) {
                    try {
                        @$wait();
                        $thrown[] = 'suppressed: no';
                    } catch (ErrorException) {
                        $thrown[] = 'suppressed: yes';
                    }
                });

                Coroutine::create(static function () use (&$thrown) {
                    try {
                        trigger_error('other', E_USER_WARNING);
                        $thrown[] = 'other: no';
                    } catch (ErrorException) {
                        $thrown[] = 'other: yes';
                    }
                });
            });
        });

        sort($thrown);
        $this->assertSame(['other: yes', 'suppressed: no'], $thrown);
    }

    public function test_only_fatal_errors_are_reported_at_the_end(): void
    {
        $report = new \ReflectionMethod(Handler::class, 'handleShutdown');
        $error = ['message' => 'boom', 'file' => 'a.php', 'line' => 7];

        $report->invoke(null, null);
        $this->assertTrue((new \ReflectionProperty(Handler::class, 'stopping'))->getValue());

        foreach ([E_WARNING, E_NOTICE, E_DEPRECATED, E_USER_WARNING, E_USER_DEPRECATED] as $type) {
            $report->invoke(null, $error + ['type' => $type]);
        }

        foreach ([E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR] as $type) {
            try {
                $report->invoke(null, $error + ['type' => $type]);
                $this->fail("The fatal error $type was not reported.");
            } catch (ErrorException $e) {
                $this->assertSame([$type, 'boom', 'a.php', 7], [$e->getSeverity(), $e->getMessage(), $e->getFile(), $e->getLine()]);
            }
        }
    }

    public function test_the_exit_code_of_an_uncaught_exception(): void
    {
        $handle = new \ReflectionMethod(Handler::class, 'handleException');
        $stopping = new \ReflectionProperty(Handler::class, 'stopping');
        $instance = new \ReflectionProperty(App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);
        App::getInstance()->singleton('log', static fn() => new FakeLog());
        FakeLog::$messages = [];
        // In production the error is only logged: nothing is printed in the test output.
        $environment = $_SERVER['APP_ENV'] ?? null;
        $_SERVER['APP_ENV'] = 'production';
        $codes = [];

        try {
            // In a coroutine Swoole turns exit() into an exception.
            Coroutine\run(static function () use ($handle, $stopping, &$codes) {
                foreach ([false, true] as $value) {
                    $stopping->setValue(null, $value);

                    try {
                        $handle->invoke(null, new \Exception('boom'));
                        $codes[] = null;
                    } catch (\Swoole\ExitException $e) {
                        $codes[] = $e->getStatus();
                    }
                }
            });

            $this->assertSame([255, null], $codes);
            $this->assertCount(2, FakeLog::$messages);
        } finally {
            $stopping->setValue(null, false);
            FakeLog::$messages = null;
            if ($environment === null) {
                unset($_SERVER['APP_ENV']);
            } else {
                $_SERVER['APP_ENV'] = $environment;
            }
            $instance->setValue(null, $previous);
        }
    }

    public function test_provider(): void
    {
        $instance = new \ReflectionProperty(App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);

        try {
            $app = App::getInstance();
            $provider = new ErrorHandlerProvider($app);
            $provider->register();
            $this->assertInstanceOf(Handler::class, $app->get('error_handler'));
            $this->assertSame($app->get('error_handler'), $app->get('error_handler'));

            $provider->boot();
            $errorHandler = set_error_handler(null);
            restore_error_handler();
            restore_error_handler();
            $exceptionHandler = set_exception_handler(null);
            restore_exception_handler();
            restore_exception_handler();

            $this->assertSame(Handler::class, (new \ReflectionFunction($errorHandler))->getClosureScopeClass()->getName());
            $this->assertSame(Handler::class, (new \ReflectionFunction($exceptionHandler))->getClosureScopeClass()->getName());
        } finally {
            $instance->setValue(null, $previous);
        }
    }

    // ==================== A whole script ====================

    private function script(string $code): ProcessResult
    {
        $autoload = dirname((new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . "/autoload.php";
        $boot = sprintf(
            'require %s; $app = %s::getInstance(); $app->singleton("log", fn() => new %s()); '
                . '$provider = new %s($app); $provider->register(); $provider->boot(); ',
            var_export($autoload, true),
            App::class,
            FakeLog::class,
            ErrorHandlerProvider::class,
        );

        $file = tempnam(sys_get_temp_dir(), 'ryra');
        // The code is far below the place where the errors are shown, so its text is not counted.
        file_put_contents($file, "<?php $boot" . str_repeat("\n", 20) . 'run();' . str_repeat("\n", 20) . "function run() { $code }");

        try {
            return (new Process())->timeout(20)->run([
                PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=1', '-d', 'error_log=', $file,
            ]);
        } finally {
            unlink($file);
        }
    }

    public static function scripts(): array
    {
        return [
            'exception' => ['throw new DomainException("boom");', 'DomainException', 'boom'],
            'warning' => ['trigger_error("careful", E_USER_WARNING);', 'Custom Warning', 'careful'],
            'memory' => ['ini_set("memory_limit", "16M"); str_repeat("a", 99999999);', 'Fatal Error', 'Allowed memory size'],
            'compile error' => ['eval("function zz() {} function zz() {}");', 'Compile Error', 'Cannot redeclare function zz()'],
            'exception in a coroutine' => [
                'Swoole\Coroutine\run(function () { go(function () { throw new DomainException("boom"); }); });',
                'Fatal Error', 'Uncaught DomainException: boom',
            ],
            'fatal after a suppressed warning' => [
                '@file_get_contents("/nope"); eval("function zz() {} function zz() {}");', 'Compile Error', 'Cannot redeclare',
            ],
        ];
    }

    #[DataProvider('scripts')]
    public function test_an_uncaught_error_is_logged_and_shown_once(string $code, string $title, string $message): void
    {
        $result = $this->script($code . ' echo "NOT ", "REACHED";');
        $output = str_replace("\u{a0}", ' ', $result->output() . $result->errorOutput());

        $this->assertSame(255, $result->exitCode());
        $this->assertMatchesRegularExpression("/^\\s*$title\\s*$/m", $output);
        $this->assertSame(1, preg_match_all('/^LOG error .*' . preg_quote($message, '/') . '/m', $output), $output);
        $this->assertSame(1, preg_match_all('/^\s*' . preg_quote($message, '/') . '/m', $output), $output);
        $this->assertStringNotContainsString('PHP Fatal', $output, 'PHP logged the error too.');
        $this->assertStringNotContainsString('Fatal error: ', $output, 'PHP showed the error too.');
        $this->assertStringNotContainsString('NOT REACHED', $output);
    }

    public function test_a_script_that_only_suppressed_a_warning_ends_well(): void
    {
        $result = $this->script('@file_get_contents("/nope"); echo "done";');
        $this->assertSame([0, 'done', ''], [$result->exitCode(), $result->output(), $result->errorOutput()]);
    }
}
