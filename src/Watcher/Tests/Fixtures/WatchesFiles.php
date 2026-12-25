<?php

namespace Ryra\Core\Watcher\Tests\Fixtures;

use Ryra\Core\Watcher\Drivers\DriverInterface;
use Ryra\Core\Watcher\Event;
use Swoole\Coroutine;

/**
 * Runs a driver on a real folder, and changes the folder while the driver runs.
 */
trait WatchesFiles
{
    private string $root;

    /** @var string[] Events received, as "add /a.php" */
    private array $received = [];

    private string $output = '';

    protected function setUp(): void
    {
        // Real path: the temporary folder of macOS is behind a link
        $this->root = realpath(sys_get_temp_dir()) . '/ryra-watcher-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/watched', 0777, true);
        $this->received = [];
        $this->output = '';
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function path(string $path = ''): string
    {
        return $this->root . '/watched' . $path;
    }

    private function write(string $path, string $content = 'x', int $age = 0): void
    {
        file_put_contents($this->path($path), $content);
        if ($age) {
            touch($this->path($path), time() - $age);
        }
    }

    private function record(Event $event, ?string $path): void
    {
        $this->received[] = trim($event->value . ' ' . str_replace($this->path(), '', (string) $path));
    }

    /**
     * Swoole gives each coroutine its own output buffers: call it in the coroutine that prints.
     */
    private function captureOutput(): void
    {
        ob_start(function (string $output) {
            $this->output .= $output;

            return '';
        }, 1);
    }

    /**
     * Run the driver, call $scenario once it is ready, then stop the driver.
     */
    private function watch(DriverInterface $driver, callable $scenario, callable $stop): void
    {
        $failure = null;
        $driver->on(Event::READY, function () use ($scenario, $stop, &$failure) {
            Coroutine::create(static function () use ($scenario, $stop, &$failure) {
                try {
                    $scenario();
                } catch (\Throwable $e) {
                    $failure = $e;
                } finally {
                    $stop();
                }
            });
        });

        // The handler of PHPUnit looks for the test in the call stack, and a coroutine has its own
        set_error_handler(static function (int $level, string $message, string $file, int $line) {
            if (error_reporting() & $level) {
                throw new \ErrorException($message, 0, $level, $file, $line);
            }

            return true;
        });
        try {
            $driver->run();
        } finally {
            restore_error_handler();
        }

        if ($failure) {
            throw $failure;
        }
    }

    private function waitUntil(callable $condition, string $message): void
    {
        for ($i = 0; $i < 500 && !$condition(); $i++) {
            Coroutine::sleep(0.01);
        }

        $this->assertTrue($condition(), $message . ' Received: ' . json_encode($this->received, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Wait for these events, and forget the ones received so far.
     */
    private function expectEvents(string ...$events): void
    {
        $this->waitUntil(
            fn () => !array_diff($events, $this->received),
            'Expected: ' . json_encode($events, JSON_UNESCAPED_SLASHES) . '.'
        );
        $this->received = [];
    }
}
