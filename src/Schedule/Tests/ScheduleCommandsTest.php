<?php

declare(strict_types=1);

namespace Ryra\Core\Schedule\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Console\Command;
use Ryra\Core\Schedule\Command\ScheduleRunCommand;
use Ryra\Core\Schedule\Command\ScheduleWorkCommand;
use Ryra\Core\Schedule\ScheduleManager;
use Ryra\Core\Schedule\ScheduleResult;
use Ryra\Core\Schedule\ScheduleWorker;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__ . '/ScheduleFixtures.php';

final class ScheduleCommandsTest extends TestCase
{
    private int $exitCode = -1;

    protected function setUp(): void
    {
        CommandFixture::$calls = [];
    }

    protected function tearDown(): void
    {
        // Commands switch the Swoole hooks on for the whole process.
        \Swoole\Runtime::enableCoroutine(0);
        \Swoole\Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL]);
    }

    private function manager(string ...$classes): ScheduleManager
    {
        $manager = new ScheduleManager(resolver: static fn (string $class) => new $class());
        foreach ($classes as $class) {
            $manager->register($class);
        }

        return $manager;
    }

    private function runCommand(Command $command, ScheduleManager $manager, ?ScheduleWorker $worker = null, array $input = []): string
    {
        foreach (['manager' => $manager, 'worker' => $worker ?? new ScheduleWorker($manager)] as $name => $value) {
            (new \ReflectionProperty($command, $name))->setValue($command, $value);
        }

        $output = new BufferedOutput();
        $this->exitCode = $command->run(new ArrayInput($input), $output);

        return $output->fetch();
    }

    public function test_run_executes_only_the_due_tasks(): void
    {
        $output = $this->runCommand(new ScheduleRunCommand(), $this->manager(CommandFixture::class));

        $this->assertSame(['mail', 'report'], CommandFixture::$calls);
        $this->assertStringContainsString('Running 2 scheduled task(s) at ' . \date('Y-m-d H:'), $output);
        $this->assertMatchesRegularExpression('/✔ mail:send ran in \d+\.\d{2}ms/u', $output);
        $this->assertSame(0, $this->exitCode);
    }

    #[DataProvider('filters')]
    public function test_run_with_only(string $only, array $expected): void
    {
        $this->runCommand(new ScheduleRunCommand(), $this->manager(CommandFixture::class), input: ['--only' => $only]);

        $this->assertSame($expected, CommandFixture::$calls);
    }

    public static function filters(): array
    {
        return [
            'exact name' => ['report', ['report']],
            'part of the name' => ['mail', ['mail']],
            'a part shared by several tasks' => ['r', ['report']],
            'not due' => ['never', []],
            'unknown' => ['unknown', []],
        ];
    }

    public function test_run_when_nothing_is_due(): void
    {
        $output = $this->runCommand(new ScheduleRunCommand(), $this->manager());

        $this->assertStringContainsString('No scheduled tasks are due at ' . \date('Y-m-d'), $output);
        $this->assertSame(0, $this->exitCode);
    }

    public function test_run_reports_a_failure_and_continues(): void
    {
        $output = $this->runCommand(new ScheduleRunCommand(), $this->manager(FailingFixture::class, CommandFixture::class));

        $this->assertMatchesRegularExpression('/✖ broken failed after \d+\.\d{2}ms: disk is full/u', $output);
        $this->assertSame(['mail', 'report'], CommandFixture::$calls);
    }

    public function test_work_prints_what_the_worker_does(): void
    {
        $manager = $this->manager(CommandFixture::class);
        $worker = new class ($manager) extends ScheduleWorker {
            public function work(?callable $onTick = null, ?callable $onResult = null, ?callable $onSkip = null): void
            {
                $entry = $this->schedules->get('report');
                $onTick(new DateTimeImmutable('2026-01-02 03:04:00'), []);
                $onTick(new DateTimeImmutable('2026-01-02 03:05:00'), ['report' => $entry]);
                $onResult(new ScheduleResult($entry, durationMs: 1234.5));
                $onResult(new ScheduleResult($entry, exception: new \RuntimeException('disk is full'), durationMs: 2));
                $onSkip($entry, 'previous run is still running');
            }
        };

        $output = $this->runCommand(new ScheduleWorkCommand(), $manager, $worker);

        $this->assertStringContainsString('Schedule worker started with 3 task(s)', $output);
        $this->assertStringNotContainsString('03:04:00', $output, 'a minute without tasks prints nothing');
        $this->assertStringContainsString('[2026-01-02 03:05:00] Running 1 scheduled task(s)', $output);
        $this->assertStringContainsString('✔ report ran in 1,234.50ms', $output);
        $this->assertStringContainsString('✖ report failed after 2.00ms: disk is full', $output);
        $this->assertStringContainsString('↷ Skipped report (previous run is still running)', $output);
        $this->assertStringContainsString('Schedule worker stopped.', $output);
        $this->assertSame(0, $this->exitCode);
    }

    /**
     * Cron and monitoring only see the exit code.
     */
    public function test_run_exits_with_an_error_code_when_a_task_fails(): void
    {
        $this->runCommand(new ScheduleRunCommand(), $this->manager(FailingFixture::class));

        $this->assertSame(1, $this->exitCode);
    }
}
