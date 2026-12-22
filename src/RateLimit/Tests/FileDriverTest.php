<?php

namespace Ryra\Core\RateLimit\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;
use Ryra\Core\RateLimit\Drivers\FileDriver;

class FileDriverTest extends TestCase
{
    use RateLimitBehaviour;

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/rl-test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->folder)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->folder);
        }
    }

    protected function limitDriver(): RateLimiterDriverInterface
    {
        return new FileDriver($this->folder);
    }

    private function files(): array
    {
        return glob($this->folder . '/*/*/*.rl') ?: [];
    }

    public function test_reading_a_missing_key_creates_no_file(): void
    {
        $driver = $this->limitDriver();

        $this->assertNull($driver->getData('none'));
        $this->assertSame(-2, $driver->ttl('none'));
        $this->assertTrue($driver->reset('none'));
        $this->assertSame([], $this->files());
    }

    public function test_reset_deletes_the_file(): void
    {
        $driver = $this->limitDriver();
        $driver->increment('k', 60);
        $this->assertCount(1, $this->files());

        $this->assertTrue($driver->reset('k'));
        $this->assertSame([], $this->files());
    }

    public function test_a_corrupt_file_counts_as_missing(): void
    {
        $driver = $this->limitDriver();
        $driver->increment('k', 60);
        file_put_contents($this->files()[0], 'not json');

        $this->assertNull($driver->getData('k'));
        $this->assertSame(1, $driver->increment('k', 60));
    }

    public function test_prune_deletes_only_expired_files(): void
    {
        $driver = new FileDriver($this->folder);
        $driver->increment('old', 1);
        $driver->increment('new', 60);

        usleep(1_100_000);

        $this->assertSame(1, $driver->prune());
        $this->assertCount(1, $this->files());
        $this->assertSame(2, $driver->increment('new', 60));
        $this->assertSame(0, (new FileDriver($this->folder . '/missing'))->prune());
    }

    public function test_a_file_deleted_while_waiting_for_the_lock_is_not_written(): void
    {
        $driver = $this->limitDriver();

        // While one coroutine holds the lock, another waits; the first deletes the file.
        $this->inCoroutine(function () use ($driver) {
            $driver->increment('k', 60);
            $path = $this->files()[0];
            $wg   = new \Swoole\Coroutine\WaitGroup(2);

            \Swoole\Coroutine::create(function () use ($path, $wg) {
                $handle = fopen($path, 'c+');
                flock($handle, LOCK_EX);
                \Swoole\Coroutine::sleep(0.1);
                unlink($path);
                fclose($handle);
                $wg->done();
            });
            \Swoole\Coroutine::create(function () use ($driver, $wg) {
                \Swoole\Coroutine::sleep(0.02);
                $driver->increment('k', 60);
                $wg->done();
            });
            $wg->wait();
        });

        // The waiting increment wrote a new file, not the deleted one (where its count would be lost).
        $this->assertCount(1, $this->files());
        $this->assertSame(2, $driver->increment('k', 60));
    }

    public function test_concurrent_processes_never_lose_an_update(): void
    {
        $children = [];
        for ($p = 0; $p < 4; $p++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $driver = new FileDriver($this->folder);
                for ($i = 0; $i < 25; $i++) {
                    $driver->update('procs', 60, fn (?array $data) => [['n' => ($data['n'] ?? 0) + 1], null]);
                }
                exit(0);
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $this->assertSame(['n' => 100], $this->limitDriver()->getData('procs'));
    }
}
