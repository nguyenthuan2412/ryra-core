<?php

declare(strict_types=1);

namespace Ryra\Core\Schedule\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Schedule\Command\ScheduleRunCommand;
use Ryra\Core\Schedule\ScheduleEntry;
use Ryra\Core\Schedule\ScheduleLock;
use Ryra\Core\Schedule\ScheduleManager;
use Ryra\Core\Schedule\ScheduleServiceProvider;
use Ryra\Core\Schedule\ScheduleWorker;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__ . '/ScheduleFixtures.php';

final class ScheduleLockTest extends TestCase
{
    private string $folder;

    private ScheduleManager $manager;

    protected function setUp(): void
    {
        $this->folder = \sys_get_temp_dir() . '/ryra-schedule-test-' . \bin2hex(\random_bytes(6));
        SlowFixture::$calls = 0;
        $this->manager = (new ScheduleManager(resolver: static fn (string $class) => new $class()))
            ->register(SlowFixture::class);
    }

    protected function tearDown(): void
    {
        \Swoole\Runtime::enableCoroutine(0);
        \Swoole\Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL]);
        \array_map('unlink', \glob("{$this->folder}/*") ?: []);
        \is_dir($this->folder) ? \rmdir($this->folder) : @\unlink($this->folder);
    }

    private function entry(): ScheduleEntry
    {
        return $this->manager->get('slow');
    }

    private function lock(): ScheduleLock
    {
        return new ScheduleLock($this->folder);
    }

    /** Hold the lock in another PHP process, until the returned callback is called. */
    private function holdInAnotherProcess(int $signal): callable
    {
        \is_dir($this->folder) || \mkdir($this->folder);
        $path = $this->folder . '/' . \sha1('slow') . '.lock';
        $code = '$f = fopen(' . \var_export($path, true) . ', "c"); flock($f, LOCK_EX); echo "locked\n"; sleep(30);';
        $process = \proc_open([\PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w']], $pipes);
        $this->assertSame("locked\n", \fgets($pipes[1]));

        return static function () use ($process, $signal): void {
            \proc_terminate($process, $signal);
            while (\proc_get_status($process)['running']) {
                \usleep(5000);
            }
            \proc_close($process);
        };
    }

    public function test_the_lock_is_free_again_after_the_task_even_if_it_throws(): void
    {
        $calls = 0;
        $this->assertTrue($this->lock()->run($this->entry(), function () use (&$calls): void {
            $calls++;
            $this->assertFalse($this->lock()->run($this->entry(), fn () => $this->fail('It is already running.')));
        }));

        try {
            $this->lock()->run($this->entry(), static fn () => throw new \LogicException('x'));
            $this->fail('The exception must reach the caller.');
        } catch (\LogicException) {
        }

        $this->assertTrue($this->lock()->run($this->entry(), static function () use (&$calls): void {
            $calls++;
        }));
        $this->assertSame(2, $calls);
    }

    public function test_a_task_running_in_another_process_is_skipped(): void
    {
        $release = $this->holdInAnotherProcess(\SIGKILL);
        $worker = new ScheduleWorker($this->manager, lock: $this->lock());
        $skipped = [];
        $onSkip = static function (ScheduleEntry $entry, string $reason) use (&$skipped): void {
            $skipped[] = $entry->key . ': ' . $reason;
        };

        try {
            $this->assertSame([], $worker->runOnce(onSkip: $onSkip));
            $this->assertSame([], $worker->runOnce());
            \Swoole\Coroutine\run(static function () use ($worker, $onSkip): void {
                $worker->dispatch(onSkip: $onSkip);
            });

            $command = new ScheduleRunCommand();
            (new \ReflectionProperty($command, 'manager'))->setValue($command, $this->manager);
            (new \ReflectionProperty($command, 'worker'))->setValue($command, $worker);
            $output = new BufferedOutput();
            $this->assertSame(0, $command->run(new ArrayInput([]), $output), 'a skipped task is not an error');
            $this->assertStringContainsString('Skipped slow (previous run is still running)', $output->fetch());
        } finally {
            $release();
        }

        $this->assertSame(\array_fill(0, 2, 'slow: previous run is still running'), $skipped);
        $this->assertSame(0, SlowFixture::$calls);

        // The other process was killed: the system released its lock.
        \Swoole\Coroutine\run(static function () use ($worker): void {
            $worker->runOnce();
        });
        $this->assertSame(1, SlowFixture::$calls);
    }

    #[DataProvider('errorHandlers')]
    public function test_a_lock_that_cannot_be_opened_is_a_failed_run(bool $frameworkHandler): void
    {
        \touch($this->folder); // a file where the folder should be
        \set_error_handler(static fn (int $level, string $message) => $frameworkHandler
            ? throw new \ErrorException($message)
            : true);

        try {
            $result = (new ScheduleWorker($this->manager, lock: $this->lock()))->runOnce()['slow'];
        } finally {
            \restore_error_handler();
        }

        $this->assertTrue($result->failed());
        $this->assertStringStartsWith('Cannot open the schedule lock file "' . $this->folder, $result->exception->getMessage());
        $this->assertNotNull($result->startedAt);
        $this->assertSame(0, SlowFixture::$calls);
    }

    public static function errorHandlers(): array
    {
        return ['plain PHP' => [false], 'framework' => [true]];
    }

    public function test_the_application_keeps_its_locks_in_storage(): void
    {
        $instance = new \ReflectionProperty(App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);

        try {
            $app = App::getInstance();
            (new \ReflectionProperty(App::class, 'basePath'))->setValue($app, $this->folder);
            (new ScheduleServiceProvider($app))->register();
            $app->get('schedule')->register(SlowFixture::class);
            \Swoole\Coroutine\run(static fn () => $app->get('schedule.worker')->runOnce());

            $file = $this->folder . '/storage/runtime/schedule/' . \sha1('slow') . '.lock';
            $this->assertFileExists($file);
            \unlink($file);
            foreach (['/storage/runtime/schedule', '/storage/runtime', '/storage'] as $folder) {
                \rmdir($this->folder . $folder);
            }
        } finally {
            $instance->setValue(null, $previous);
        }
    }
}
