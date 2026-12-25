<?php

namespace Ryra\Core\Watcher\Tests;

use FFI\CData;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Watcher\Drivers\FSEvents;
use Ryra\Core\Watcher\Event;
use Ryra\Core\Watcher\Exception\AddWatchException;
use Ryra\Core\Watcher\Tests\Fixtures\WatchesFiles;
use Swoole\Coroutine;
use Swoole\Timer;

#[RequiresOperatingSystemFamily('Darwin')]
class FSEventsTest extends TestCase
{
    use WatchesFiles;

    private const int MUST_SCAN_SUB_DIRS = 0x01;
    private const int MODIFIED = 0x1000;
    private const int CHANGE_OWNER = 0x4000;

    private function driver(?string $regex = null): FSEvents
    {
        return (new FSEvents())->add($this->path(), $regex)->on(Event::ALL, $this->record(...));
    }

    private function play(FSEvents $driver, callable $scenario): void
    {
        $this->watch($driver, function () use ($scenario) {
            $this->expectEvents('ready');
            $scenario();
        }, $driver->stop(...));
    }

    /**
     * Handle an event as if the system had sent it: some flags cannot be produced on demand.
     */
    private function send(FSEvents $driver, string $path, int $flags): void
    {
        (new \ReflectionProperty($driver, 'pending'))->setValue($driver, [$this->path($path) => $flags]);
        (new \ReflectionMethod($driver, 'handleEvents'))->invoke($driver);
    }

    public function test_it_reports_added_changed_and_removed_files(): void
    {
        $this->write('/old.php', age: 100);

        $this->play($this->driver(), function () {
            $this->write('/new.php');
            $this->expectEvents('add /new.php');

            $this->write('/old.php', 'longer');
            $this->expectEvents('change /old.php');

            rename($this->path('/old.php'), $this->path('/renamed.php'));
            $this->expectEvents('unlink /old.php', 'add /renamed.php');

            unlink($this->path('/renamed.php'));
            $this->expectEvents('unlink /renamed.php');
        });
    }

    public function test_events_can_be_chosen(): void
    {
        $chosen = [];
        $driver = $this->driver()
            ->on([Event::ADD, Event::UNLINK], function (Event $event) use (&$chosen) {
                $chosen[] = $event;
            });

        $this->play($driver, function () {
            mkdir($this->path('/folder'));
            $this->write('/a.php');
            $this->expectEvents('add_dir /folder', 'add /a.php');
            unlink($this->path('/a.php'));
            $this->expectEvents('unlink /a.php');
        });

        $this->assertSame([Event::ADD, Event::UNLINK], $chosen);
    }

    public function test_it_reports_the_content_of_a_moved_directory(): void
    {
        mkdir($this->root . '/outside/sub', 0777, true);
        file_put_contents($this->root . '/outside/sub/é.php', '');

        $this->play($this->driver(), function () {
            rename($this->root . '/outside', $this->path('/inside'));
            $this->expectEvents('add_dir /inside', 'add_dir /inside/sub', 'add /inside/sub/é.php');

            rename($this->path('/inside'), $this->root . '/outside');
            $this->waitUntil(fn () => count($this->received) >= 3, 'The directory was not removed.');
            $this->assertSame(
                ['unlink /inside/sub/é.php', 'unlink_dir /inside/sub', 'unlink_dir /inside'],
                $this->received
            );
        });
    }

    public function test_it_follows_a_watched_directory_that_is_replaced(): void
    {
        $this->write('/a.php', age: 100);

        $this->play($this->driver(), function () {
            rename($this->path(), $this->root . '/moved');
            $this->expectEvents('unlink /a.php', 'unlink_dir');

            rename($this->root . '/moved', $this->path());
            $this->expectEvents('add_dir', 'add /a.php');

            $this->write('/b.php');
            $this->expectEvents('add /b.php');
        });
    }

    public function test_it_only_reports_files_that_match_the_regex(): void
    {
        $this->play($this->driver('\.php$'), function () {
            $this->write('/a.txt');
            $this->write('/b.php');
            $this->expectEvents('add /b.php');
            $this->write('/a.txt', 'longer');
            Coroutine::sleep(0.4);
            $this->assertStringNotContainsString('a.txt', implode(' ', $this->received));
        });
    }

    public function test_it_does_not_follow_links_to_directories(): void
    {
        mkdir($this->root . '/outside');
        file_put_contents($this->root . '/outside/a.php', '');

        $this->play($this->driver(), function () {
            symlink($this->root . '/outside', $this->path('/link'));
            symlink($this->root . '/missing', $this->path('/broken'));
            Coroutine::sleep(0.4);
            $this->assertSame([], $this->received);
        });
    }

    public function test_a_file_replaced_by_a_directory_is_removed_then_added(): void
    {
        $this->write('/a', age: 100);
        $driver = $this->driver();

        $this->play($driver, function () use ($driver) {
            unlink($this->path('/a'));
            mkdir($this->path('/a'));
            $this->send($driver, '/a', 0);
            $this->assertSame(['unlink /a', 'add_dir /a'], $this->received);
        });
    }

    public function test_it_scans_a_directory_again_when_the_system_dropped_events(): void
    {
        mkdir($this->path('/sub/deep'), 0777, true);
        foreach (['changed', 'removed', 'same'] as $name) {
            $this->write("/sub/deep/$name.php", age: 100);
        }
        $driver = $this->driver();

        $this->play($driver, function () use ($driver) {
            $this->write('/sub/deep/changed.php', 'longer');
            unlink($this->path('/sub/deep/removed.php'));
            $this->write('/sub/deep/new.php');
            $this->send($driver, '', self::MUST_SCAN_SUB_DIRS);

            $this->assertEqualsCanonicalizing(
                ['change /sub/deep/changed.php', 'unlink /sub/deep/removed.php', 'add /sub/deep/new.php'],
                $this->received
            );
        });
    }

    public function test_a_write_in_the_same_second_with_the_same_size_is_a_change(): void
    {
        $this->write('/recent.php', age: -100);
        $this->write('/old.php', age: 100);
        $driver = $this->driver();

        $this->play($driver, function () use ($driver) {
            // Nothing differs on the disk: only the flag tells
            $this->send($driver, '/recent.php', self::MODIFIED);
            $this->assertSame(['change /recent.php'], $this->received);

            $this->received = [];
            $this->send($driver, '/recent.php', self::CHANGE_OWNER);
            $this->send($driver, '/old.php', self::MODIFIED);
            $this->assertSame([], $this->received);
        });
    }

    public function test_it_survives_a_failing_callback(): void
    {
        $driver = (new FSEvents())
            ->add($this->path())
            ->on(Event::ADD, function () {
                $this->captureOutput();
                throw new \RuntimeException('broken callback');
            })
            ->on(Event::ALL, $this->record(...));

        $this->play($driver, function () {
            $this->write('/a.php');
            $this->expectEvents('add /a.php');
        });

        $this->assertSame('[Watcher Error] broken callback' . PHP_EOL, $this->output);
    }

    public function test_timers_run_while_it_waits_for_events(): void
    {
        // debounce() depends on it
        $this->play($this->driver(), function () {
            $fired = false;
            Timer::after(50, static function () use (&$fired) {
                $fired = true;
            });
            $this->waitUntil(static function () use (&$fired) {
                return $fired;
            }, 'The timer did not run.');
        });
    }

    public function test_it_can_run_again_after_stop(): void
    {
        $driver = $this->driver()->on(Event::READY, static function () use (&$driver) {
            $driver->stop();
        });
        $driver->run();
        $driver->run();

        $this->assertSame(['ready', 'ready'], $this->received);
    }

    public function test_it_needs_an_existing_directory(): void
    {
        $this->write('/a.php');
        $driver = (new FSEvents())->add($this->path('/missing'))->add($this->path('/a.php'));

        $this->expectException(AddWatchException::class);
        $this->expectExceptionMessage('no existing directory');
        $driver->run();
    }

    public function test_it_fails_when_the_system_refuses_the_stream(): void
    {
        $driver = new class () extends FSEvents {
            protected function startStream(CData $stream): bool
            {
                parent::startStream($stream);
                $this->ffi->FSEventStreamStop($stream);

                return false;
            }
        };

        $this->expectException(AddWatchException::class);
        $this->expectExceptionMessage('Failed to watch ' . $this->path());
        $driver->add($this->path())->run();
    }
}
