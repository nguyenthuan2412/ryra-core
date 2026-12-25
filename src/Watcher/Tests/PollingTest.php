<?php

namespace Ryra\Core\Watcher\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Watcher\Drivers\Polling;
use Ryra\Core\Watcher\Event;
use Ryra\Core\Watcher\Tests\Fixtures\WatchesFiles;
use Swoole\Coroutine;
use Swoole\Timer;

class PollingTest extends TestCase
{
    use WatchesFiles;

    private function driver(?string $regex = null): Polling
    {
        return (new Polling())->setTimeInterval(200)->add($this->path(), $regex);
    }

    private function play(Polling $driver, callable $scenario): void
    {
        // The driver has no stop(): it ends with its timer
        $this->watch($driver, $scenario, static fn () => Timer::clearAll());
    }

    public function test_it_reports_added_changed_and_removed_files(): void
    {
        mkdir($this->path('/sub'));
        $this->write('/old.php', age: 100);
        $driver = $this->driver()->on([Event::ADD, Event::CHANGE, Event::UNLINK], $this->record(...));

        $this->play($driver, function () {
            Coroutine::sleep(0.5);
            $this->assertSame([], $this->received, 'Existing files are not new.');

            $this->write('/sub/new.php');
            $this->expectEvents('add /sub/new.php');

            $this->write('/old.php');
            $this->expectEvents('change /old.php');

            unlink($this->path('/old.php'));
            $this->expectEvents('unlink /old.php');

            Coroutine::sleep(0.5);
            $this->assertSame([], $this->received, 'Each change is reported once.');
        });
    }

    public function test_all_receives_every_event(): void
    {
        $this->play($this->driver()->on(Event::ALL, $this->record(...)), function () {
            $this->write('/a.php');
            $this->expectEvents('ready', 'add /a.php');
            unlink($this->path('/a.php'));
            $this->expectEvents('unlink /a.php');
        });
    }

    public function test_it_only_reports_files_that_match_the_regex(): void
    {
        $driver = $this->driver('\.php$')->on(Event::ADD, $this->record(...));

        $this->play($driver, function () {
            $this->write('/a.txt');
            $this->write('/b.php');
            Coroutine::sleep(0.5);
            $this->assertSame(['add /b.php'], $this->received);
        });
    }

    public function test_it_ignores_what_is_not_a_file(): void
    {
        $driver = $this->driver()->on(Event::ALL, $this->record(...));

        $this->play($driver, function () {
            symlink($this->root . '/missing', $this->path('/broken'));
            mkdir($this->path('/folder'));
            Coroutine::sleep(0.5);
            $this->assertSame(['ready'], $this->received);
        });
    }

    public function test_it_only_accepts_existing_directories(): void
    {
        $this->write('/a.php');
        $driver = (new Polling())
            ->add($this->path('/missing'))
            ->add($this->path('/a.php'))
            ->add($this->path('/../watched'), 'x');

        $paths = new \ReflectionProperty($driver, 'paths')->getValue($driver);
        $this->assertSame([$this->path() => 'x'], $paths);
    }

    public function test_the_interval_has_a_minimum(): void
    {
        $driver = new Polling();
        $interval = new \ReflectionProperty($driver, 'interval');

        $this->assertSame(200, $interval->getValue($driver->setTimeInterval(1)));
        $this->assertSame(500, $interval->getValue($driver->setTimeInterval(500)));
    }

    public function test_it_survives_a_failing_callback(): void
    {
        $driver = $this->driver()
            ->on(Event::ADD, $this->record(...))
            ->on(Event::ADD, function (Event $event, string $path) {
                if (str_ends_with($path, 'a.php')) {
                    $this->captureOutput();
                    throw new \RuntimeException('broken callback');
                }
            });

        $this->play($driver, function () {
            $this->write('/a.php');
            $this->expectEvents('add /a.php');
            $this->write('/b.php');
            $this->expectEvents('add /b.php');
        });

        $this->assertSame('[Watcher Error] broken callback' . PHP_EOL, $this->output);
    }

    public function test_checks_do_not_overlap_when_a_callback_is_slow(): void
    {
        $busy = false;
        $overlaps = 0;
        $driver = $this->driver()->on(Event::ADD, function (Event $event, string $path) use (&$busy, &$overlaps) {
            $overlaps += (int) $busy;
            $busy = true;
            $this->record($event, $path);
            Coroutine::sleep(0.7);
            $busy = false;
        });

        $this->play($driver, function () use (&$busy, &$overlaps) {
            $this->write('/a.php');
            $this->expectEvents('add /a.php');
            $this->assertTrue($busy);
            $this->write('/b.php');
            $this->expectEvents('add /b.php');
            $this->assertSame(0, $overlaps);
        });
    }
}
