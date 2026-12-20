<?php

declare(strict_types=1);

namespace Ryra\Core\Session\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Session\FileSessionHandler;
use Ryra\Core\Session\NullSessionHandler;

final class FileSessionHandlerTest extends TestCase
{
    use InteractsWithSession;

    private FileSessionHandler $handler;

    protected function setUp(): void
    {
        $this->bootSession();
        $this->handler = new FileSessionHandler(App::getInstance(), $this->files, 120);
    }

    protected function tearDown(): void
    {
        $this->shutdownSession();
    }

    private function age(string $id, int $seconds): void
    {
        \touch("{$this->files}/$id", \time() - $seconds);
        \clearstatcache();
    }

    public function test_write_creates_the_folder_and_read_returns_the_payload(): void
    {
        $this->assertTrue($this->handler->open('', 'sid'));
        $this->assertSame('', $this->handler->read('a'));

        $this->assertTrue($this->handler->write('a', 'one'));
        $this->assertTrue($this->handler->write('a', "two ✓ \0"));
        $this->assertSame("two ✓ \0", $this->handler->read('a'));
        $this->assertTrue($this->handler->close());

        $this->assertSame(['.', '..', 'a'], \scandir($this->files), 'no temporary file is left');
    }

    public function test_write_creates_nested_folders(): void
    {
        $handler = new FileSessionHandler(App::getInstance(), $this->files . '/web/admin', 120);

        $this->assertTrue($handler->write('a', 'x'));
        $this->assertSame('x', $handler->read('a'));
    }

    public function test_write_returns_false_when_the_folder_cannot_be_used(): void
    {
        \touch($this->root . '/file');
        $handler = new FileSessionHandler(App::getInstance(), $this->root . '/file', 120);

        $this->assertFalse(@$handler->write('a', 'x'));
    }

    public function test_write_removes_the_temporary_file_when_it_cannot_be_renamed(): void
    {
        \mkdir($this->files . '/a', recursive: true);

        $this->assertFalse(@$this->handler->write('a', 'x'));
        $this->assertSame(['.', '..', 'a'], \scandir($this->files));
    }

    public function test_gc_deletes_only_old_sessions(): void
    {
        foreach (['old', 'older', 'new'] as $id) {
            $this->handler->write($id, $id);
        }
        $this->age('old', 61);
        $this->age('older', 3600);
        $this->age('new', 50);

        $this->assertSame(2, $this->handler->gc(60));
        $this->assertSame(['.', '..', 'new'], \scandir($this->files));
        $this->assertSame(0, $this->handler->gc(60));
    }

    public function test_null_handler_stores_nothing(): void
    {
        $handler = new NullSessionHandler();

        $this->assertTrue($handler->open('', 'sid'));
        $this->assertTrue($handler->write('a', 'x'));
        $this->assertSame('', $handler->read('a'));
        $this->assertTrue($handler->destroy('a'));
        $this->assertSame(0, $handler->gc(1));
        $this->assertTrue($handler->close());
    }

    public function test_destroy_deletes_the_session(): void
    {
        $this->handler->write('a', 'x');

        $this->assertTrue($this->handler->destroy('a'));
        $this->assertSame('', $this->handler->read('a'));
        $this->assertTrue($this->handler->destroy('missing'));
    }

    public function test_an_expired_session_reads_as_empty(): void
    {
        $this->handler->write('a', 'x');
        $this->age('a', 119 * 60);
        $this->assertSame('x', $this->handler->read('a'));

        $this->age('a', 121 * 60);
        $this->assertSame('', $this->handler->read('a'));
    }

    public function test_gc_before_the_first_session(): void
    {
        $this->assertSame(0, $this->handler->gc(60));
    }

    public function test_touch_keeps_a_session_alive_but_never_creates_one(): void
    {
        $this->handler->write('a', 'x');
        $this->age('a', 119 * 60);

        $this->assertTrue($this->handler->touch('a'));
        \clearstatcache();
        $this->assertEqualsWithDelta(\time(), \filemtime($this->files . '/a'), 2);
        $this->assertSame('x', $this->handler->read('a'));

        $this->assertFalse($this->handler->touch('missing'));
        $this->assertFileDoesNotExist($this->files . '/missing');
    }

    public function test_deleting_a_missing_session_with_the_framework_error_handler(): void
    {
        $this->assertTrue($this->withFrameworkErrorHandler(fn () => $this->handler->destroy('missing')));
    }

    public function test_gc_keeps_hidden_files_and_folders(): void
    {
        \mkdir($this->files . '/folder', recursive: true);
        foreach (['.gitignore', 'folder'] as $name) {
            $name === 'folder' ?: \touch("{$this->files}/$name");
            $this->age($name, 3600);
        }

        $this->assertSame(0, $this->handler->gc(60));
        $this->assertSame(['.', '..', '.gitignore', 'folder'], \scandir($this->files));
    }

    /**
     * Login deletes the old session while other requests of the same browser read it.
     */
    public function test_a_file_deleted_between_the_check_and_the_read(): void
    {
        $handler = new class (App::getInstance(), $this->files, 120) extends FileSessionHandler {
            public int $checks = 0;

            protected function modifiedAt(string $path): ?int
            {
                return $this->checks++ === 0 ? \time() : parent::modifiedAt($path);
            }
        };

        $this->assertSame('', $this->withFrameworkErrorHandler(static fn () => $handler->read('a')));
    }

    public function test_an_existing_file_that_cannot_be_read_is_an_error(): void
    {
        VanishingFile::$status = \PHP_INT_MAX;
        $this->expectException(\ErrorException::class);
        $this->withVanishingFile(static fn (FileSessionHandler $handler) => $handler->read('a'));
    }

    public function test_a_folder_that_cannot_be_created_is_an_error_when_writing(): void
    {
        \touch($this->root . '/file');
        $handler = new FileSessionHandler(App::getInstance(), $this->root . '/file', 120);

        $this->expectException(\ErrorException::class);
        $this->expectExceptionMessageMatches('/^file_put_contents/');
        $this->withFrameworkErrorHandler(static fn () => $handler->write('a', 'x'));
    }

    private function withVanishingFile(callable $callback): mixed
    {
        \stream_wrapper_register('vanishing', VanishingFile::class);

        try {
            $handler = new FileSessionHandler(App::getInstance(), 'vanishing:/', 120);

            return $this->withFrameworkErrorHandler(static fn () => $callback($handler));
        } finally {
            \stream_wrapper_unregister('vanishing');
        }
    }

    public function test_a_file_deleted_while_it_is_touched(): void
    {
        VanishingFile::$status = \PHP_INT_MAX;

        $this->assertFalse($this->withVanishingFile(static fn (FileSessionHandler $handler) => $handler->touch('a')));
    }

    public function test_an_unchanged_session_deleted_during_save_is_reported_as_destroyed(): void
    {
        $handler = new class (App::getInstance(), $this->files, 120) extends FileSessionHandler {
            public bool $gone = false;

            public function touch(string $sessionId): bool
            {
                return !$this->gone && parent::touch($sessionId);
            }
        };
        $id = \str_repeat('a', 40);
        $save = static function () use ($handler, $id): bool {
            $session = new \Ryra\Core\Session\Session('sid', $handler, $id);
            $session->start();
            $session->save();

            return $session->isDestroyed();
        };
        $save();
        $save();

        $this->assertFalse($save());
        $handler->gone = true;
        $this->assertTrue($save());
    }

    public function test_a_revoked_session_cannot_be_read_touched_or_written(): void
    {
        $this->handler->write('a', 'x');
        $this->assertFalse($this->handler->isRevoked('a'));

        $this->assertTrue($this->handler->revoke('a'));
        $this->assertTrue($this->handler->isRevoked('a'));
        $this->assertSame('', $this->handler->read('a'));
        $this->assertFalse($this->handler->touch('a'));
        $this->assertFalse($this->handler->write('a', 'back again'));
        $this->assertFileDoesNotExist($this->files . '/a');
        $this->assertTrue($this->handler->write('b', 'y'), 'other sessions still work');
    }

    public function test_an_id_can_be_used_again_after_the_revoked_time(): void
    {
        $this->assertTrue($this->handler->revoke('a'));
        $this->age('a.revoked', 61);

        $this->assertFalse($this->handler->isRevoked('a'));
        $this->assertTrue($this->handler->write('a', 'x'));
        $this->assertSame('x', $this->handler->read('a'));

        $this->assertSame(1, $this->handler->gc(60));
        $this->assertFileDoesNotExist($this->files . '/a.revoked');
    }

    public function test_the_folder_is_created_when_another_request_is_creating_it_too(): void
    {
        \touch($this->root . '/file');
        $handler = new FileSessionHandler(App::getInstance(), $this->root . '/file/sub', 120);

        // mkdir() fails like it does when the folder has just been created: the write decides.
        $this->expectExceptionMessageMatches('/^file_put_contents/');
        $this->withFrameworkErrorHandler(static fn () => $handler->write('a', 'x'));
    }
}

/**
 * A file that exists for the first $status checks and can never be opened.
 */
final class VanishingFile
{
    public static int $status = 0;

    /** @var resource|null */
    public $context;

    public function url_stat(string $path, int $flags): array|false
    {
        return !\str_ends_with($path, '.revoked') && self::$status-- > 0 ? ['mode' => 0100644, 'mtime' => \time(), 'size' => 1] : false;
    }

    public function stream_open(): bool
    {
        return false;
    }
}
