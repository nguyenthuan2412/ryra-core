<?php

namespace Ryra\Core\Process\Tests;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Process\Exceptions\ProcessFailedException;
use Ryra\Core\Process\Facade\Process as ProcessFacade;
use Ryra\Core\Process\Process;
use Ryra\Core\Process\ProcessResult;
use Ryra\Core\Process\ProcessServiceProvider;
use Swoole\Coroutine;
use Symfony\Component\Process\Exception\LogicException as SymfonyLogicException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException as SymfonyRuntimeException;
use Symfony\Component\Process\Process as SymfonyProcess;

class ProcessTest extends TestCase
{
    /** Run PHP code in the child, without extensions. */
    private function php(string $code): array
    {
        return [PHP_BINARY, '-n', '-r', $code];
    }

    // ==================== Run ====================

    public function test_run(): void
    {
        $result = (new Process())->run('echo hello');
        $this->assertTrue($result->successful());
        $this->assertFalse($result->failed());
        $this->assertSame(0, $result->exitCode());
        $this->assertSame("hello\n", $result->output());
        $this->assertSame('', $result->errorOutput());
        $this->assertSame("'echo' 'hello'", $result->command());
        $this->assertTrue($result->hasOutput());
    }

    public function test_quotes_keep_an_argument_together(): void
    {
        $result = (new Process())->run(PHP_BINARY . ' -n -r "echo 1 + 1;"');
        $this->assertSame('2', $result->output());
        $this->assertSame("a  b c\n", (new Process())->run("echo 'a  b'   c")->output());
    }

    public function test_an_array_is_passed_as_it_is(): void
    {
        $arguments = ['it\'s "x"', '$HOME; ls | cat', '', 'a\\ b'];
        $command = ['name' => PHP_BINARY, '-n', '-r', 'echo json_encode(array_slice($argv, 1));', '--', ...$arguments];
        $this->assertSame($arguments, json_decode((new Process())->run($command)->output(), true));
    }

    public function test_no_shell_reads_the_command(): void
    {
        $this->assertSame("a; echo b | cat \$HOME\n", (new Process())->run('echo a; echo b | cat $HOME')->output());
        $this->assertSame("b\n", (new Process())->run(['sh', '-c', 'echo a | tr a b'])->output());
    }

    public static function emptyCommands(): array
    {
        return [[''], ['  '], ['""'], [[]], [['']]];
    }

    #[DataProvider('emptyCommands')]
    public function test_an_empty_command_is_refused(string|array $command): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The command is empty.');
        (new Process())->run($command);
    }

    public function test_a_failure(): void
    {
        $result = (new Process())->run($this->php('echo "out"; fwrite(STDERR, "err"); exit(3);'));
        $this->assertFalse($result->successful());
        $this->assertTrue($result->failed());
        $this->assertSame(3, $result->exitCode());
        $this->assertTrue($result->seeInOutput('ou'));
        $this->assertFalse($result->seeInOutput('err'));
        $this->assertTrue($result->seeInErrorOutput('er'));
        $this->assertFalse($result->seeInErrorOutput('out'));
    }

    public function test_a_program_that_does_not_exist(): void
    {
        $this->assertSame(127, (new Process())->run('ryra-no-such-program')->exitCode());
    }

    public function test_a_big_output_on_both_pipes(): void
    {
        $result = (new Process())->run($this->php(
            'for ($i = 0; $i < 20; $i++) { echo str_repeat("a", 50000); fwrite(STDERR, str_repeat("b", 50000)); }',
        ));
        $this->assertSame(1_000_000, strlen($result->output()));
        $this->assertSame(1_000_000, strlen($result->errorOutput()));
    }

    // ==================== Settings ====================

    public function test_path(): void
    {
        $this->assertSame(realpath('/') . "\n", (new Process())->path('/')->run('pwd')->output());
        $this->assertSame(getcwd() . "\n", (new Process())->run('pwd')->output());
        $this->expectException(SymfonyRuntimeException::class);
        (new Process())->path('/ryra/nope')->run('pwd');
    }

    public function test_env(): void
    {
        $code = 'echo getenv("RYRA_A"), "|", getenv("PATH") === false ? "no path" : "path";';
        $this->assertSame('x y|path', (new Process())->env(['RYRA_A' => 'x y'])->run($this->php($code))->output());
        $this->assertSame('|path', (new Process())->run($this->php($code))->output());
    }

    public function test_timeout(): void
    {
        $start = microtime(true);

        try {
            (new Process())->timeout(1)->run('sleep 5');
            $this->fail('The process was not stopped.');
        } catch (ProcessTimedOutException $e) {
            $this->assertTrue($e->isGeneralTimeout());
            $this->assertLessThan(3, microtime(true) - $start);
        }
    }

    public function test_idle_timeout_counts_from_the_last_output(): void
    {
        $talk = $this->php('for ($i = 0; $i < 4; $i++) { echo $i; usleep(400000); }');
        $this->assertSame('0123', (new Process())->idleTimeout(1)->run($talk)->output());

        try {
            (new Process())->forever()->idleTimeout(1)->run('sleep 5');
            $this->fail('The process was not stopped.');
        } catch (ProcessTimedOutException $e) {
            $this->assertTrue($e->isIdleTimeout());
        }
    }

    public function test_limits_given_to_the_process(): void
    {
        $build = static fn(Process $process): SymfonyProcess
            => (new \ReflectionMethod($process, 'buildSymfonyProcess'))->invoke($process, 'true');

        $this->assertSame(60.0, $build(new Process())->getTimeout());
        $this->assertNull($build(new Process())->getIdleTimeout());
        $this->assertSame(5.0, $build((new Process())->timeout(5))->getTimeout());
        $this->assertNull($build((new Process())->timeout(0))->getTimeout());
        $this->assertNull($build((new Process())->forever())->getTimeout());
        $this->assertSame(7.0, $build((new Process())->idleTimeout(7))->getIdleTimeout());
        $this->assertNull($build((new Process())->idleTimeout(0))->getIdleTimeout());
        $this->assertFalse($build(new Process())->isTty());
        $this->assertFalse($build(new Process())->isPty());
        $this->assertFalse($build(new Process())->isOutputDisabled());
    }

    public function test_quietly(): void
    {
        $result = (new Process())->quietly()->run($this->php('echo "a"; exit(4);'));
        $this->assertSame(4, $result->exitCode());
        $this->assertFalse($result->hasOutput());
        $this->expectException(SymfonyLogicException::class);
        $result->output();
    }

    public function test_tty(): void
    {
        if (SymfonyProcess::isTtySupported()) {
            $result = (new Process())->tty()->run('true');
            $this->assertTrue($result->successful());
            $this->assertFalse($result->hasOutput());
            return;
        }

        $this->expectException(SymfonyRuntimeException::class);
        $this->expectExceptionMessage('TTY mode requires /dev/tty');
        (new Process())->tty()->run('true');
    }

    public function test_pty(): void
    {
        if (!SymfonyProcess::isPtySupported()) {
            $this->markTestSkipped('No pseudo terminal here.');
        }

        $code = 'echo stream_isatty(STDOUT) ? "terminal" : "pipe";';
        $this->assertSame('terminal', (new Process())->pty()->run($this->php($code))->output());
        $this->assertSame('pipe', (new Process())->run($this->php($code))->output());
    }

    public function test_options(): void
    {
        $process = new Process();
        $this->assertSame("a\n", $process->options(['create_process_group' => true])->run('echo a')->output());
        $this->assertSame("b\n", $process->options()->run('echo b')->output());
        $this->expectException(SymfonyLogicException::class);
        $this->expectExceptionMessage('Invalid option "nope"');
        $process->options(['nope' => true])->run('echo a');
    }

    // ==================== Throw ====================

    public function test_throw_after_a_success(): void
    {
        $result = (new Process())->run('true');
        $this->assertSame($result, $result->throw(fn() => $this->fail('Nothing failed.')));
        $this->assertSame($result, $result->throwIf(true));
    }

    public function test_throw_after_a_failure(): void
    {
        $result = (new Process())->run($this->php('echo "made\n"; fwrite(STDERR, "broken\n"); exit(3);'));
        $received = null;

        try {
            $result->throw(function (...$arguments) use (&$received) {
                $received = $arguments;
            });
            $this->fail('It did not throw.');
        } catch (ProcessFailedException $e) {
            $this->assertSame([$result, $e], $received);
            $this->assertSame($result, $e->result);
            $this->assertSame(3, $e->getCode());
            $this->assertSame(
                "The command \"{$result->command()}\" failed with exit code 3.\n\nOutput:\nmade\n\nError output:\nbroken",
                $e->getMessage(),
            );
        }
    }

    public function test_throw_without_output(): void
    {
        foreach ([new Process(), (new Process())->quietly()] as $process) {
            try {
                $process->run('false')->throw();
                $this->fail('It did not throw.');
            } catch (ProcessFailedException $e) {
                $this->assertSame("The command \"'false'\" failed with exit code 1.", $e->getMessage());
            }
        }
    }

    public function test_throw_if(): void
    {
        $result = (new Process())->run('false');
        $this->assertSame($result, $result->throwIf(false, fn() => $this->fail('The condition is false.')));
        $this->expectException(ProcessFailedException::class);
        $result->throwIf(true);
    }

    // ==================== Start ====================

    public function test_start_does_not_wait(): void
    {
        $process = new Process();
        $start = microtime(true);
        $this->assertSame($process, $process->start($this->php('usleep(400000); echo "end";')));
        $this->assertLessThan(0.3, microtime(true) - $start);
        $this->assertTrue($process->running());
        $this->assertGreaterThan(0, $process->id());

        $result = $process->wait();
        $this->assertSame('end', $result->output());
        $this->assertFalse($process->running());
        $this->assertNull($process->id());
        $this->assertSame('end', $process->wait()->output());
    }

    public function test_latest_output_gives_only_what_is_new(): void
    {
        $process = (new Process())->start($this->php(
            'echo "one"; fwrite(STDERR, "bad"); fgets(STDIN); usleep(300000); echo "two";',
        ));
        $first = $error = '';

        for ($i = 0; $i < 200 && ($first === '' || $error === ''); $i++) {
            $first .= $process->latestOutput();
            $error .= $process->latestErrorOutput();
            usleep(5_000);
        }

        $this->assertSame(['one', 'bad'], [$first, $error]);
        $result = $process->wait();
        $this->assertSame(['two', ''], [$process->latestOutput(), $process->latestErrorOutput()]);
        $this->assertSame('onetwo', $result->output());
    }

    public function test_stop(): void
    {
        $process = (new Process())->start('sleep 20');
        $this->assertSame(143, $process->stop());
        $this->assertFalse($process->running());
    }

    public function test_stop_uses_the_signal_when_the_process_resists(): void
    {
        $process = (new Process())->start(['sh', '-c', 'trap "" TERM; echo ready; while :; do sleep 0.1; done']);

        while (!str_contains($process->latestOutput(), 'ready')) {
            usleep(5_000);
        }

        $pid = $process->id();
        $start = microtime(true);
        // Symfony returns 137, or -1 when it closes the process before it has read its status.
        $this->assertContains($process->stop(0.2, 9), [137, -1]);
        $this->assertGreaterThan(0.15, microtime(true) - $start);
        $this->assertFalse($process->running());
        $this->assertFalse(posix_kill($pid, 0));
    }

    public function test_the_timeout_also_applies_to_wait(): void
    {
        $process = (new Process())->timeout(1)->start('sleep 5');
        $this->expectException(ProcessTimedOutException::class);
        $process->wait();
    }

    public function test_before_start(): void
    {
        $process = new Process();
        $this->assertNull($process->id());
        $this->assertFalse($process->running());
        $this->assertNull($process->stop());

        foreach (['wait', 'latestOutput', 'latestErrorOutput'] as $method) {
            try {
                $process->{$method}();
                $this->fail("$method() worked without a process.");
            } catch (LogicException $e) {
                $this->assertSame('The process has not been started. Call start() first.', $e->getMessage());
            }
        }
    }

    public function test_one_object_can_run_several_commands(): void
    {
        $process = new Process();
        $first = $process->run('echo a');
        $second = $process->run('echo b');
        $this->assertSame(["a\n", "b\n"], [$first->output(), $second->output()]);
    }

    // ==================== Swoole ====================

    public function test_coroutines_run_processes_in_parallel(): void
    {
        $results = [];
        $start = microtime(true);

        Coroutine\run(static function () use (&$results) {
            for ($i = 0; $i < 10; $i++) {
                Coroutine::create(static function () use ($i, &$results) {
                    $result = (new Process())->run(['sh', '-c', "sleep 0.5; echo $i; exit $i"]);
                    $results[$i] = [$result->output(), $result->exitCode()];
                });
            }
        });

        ksort($results);
        $this->assertSame(array_map(static fn(int $i) => ["$i\n", $i], range(0, 9)), $results);
        $this->assertLessThan(2.5, microtime(true) - $start);
    }

    // ==================== Service ====================

    public function test_service_and_facade(): void
    {
        $instance = new \ReflectionProperty(App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);

        try {
            $app = App::getInstance();
            (new ProcessServiceProvider($app))->register();
            $this->assertInstanceOf(Process::class, $app->get('process'));
            $this->assertNotSame($app->get('process'), $app->get('process'));

            $this->assertInstanceOf(ProcessResult::class, ProcessFacade::run('true'));
            $this->assertSame("/\n", ProcessFacade::path('/')->run('pwd')->output());
            $this->assertNotSame("/\n", ProcessFacade::run('pwd')->output(), 'The settings of a call must not stay.');
        } finally {
            $instance->setValue(null, $previous);
        }
    }
}
