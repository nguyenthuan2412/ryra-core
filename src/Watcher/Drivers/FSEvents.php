<?php

namespace Ryra\Core\Watcher\Drivers;

use FFI;
use FFI\CData;
use Ryra\Core\Watcher\Event;
use Ryra\Core\Watcher\Exception\AddWatchException;
use Swoole\Coroutine;
use function Swoole\Coroutine\run;

/**
 * macOS driver, built on the native FSEvents API.
 *
 * FSEvents merges the flags of successive operations on a path (a new file that is then removed
 * reports "created|modified|removed"), so its flags only tell where to look. What happened is found
 * by comparing the disk with the last known state.
 */
class FSEvents implements DriverInterface
{
    protected const string LIBRARY = '/System/Library/Frameworks/CoreServices.framework/CoreServices';

    protected const int UTF8 = 0x08000100;
    protected const int SINCE_NOW = -1;
    protected const int RUN_LOOP_HANDLED_SOURCE = 4;

    // Stream options
    protected const int NO_DEFER = 0x02;
    protected const int WATCH_ROOT = 0x04;
    protected const int FILE_EVENTS = 0x10;

    // Event flags
    protected const int MUST_SCAN_SUB_DIRS = 0x01;
    protected const int ROOT_CHANGED = 0x20;
    protected const int ITEM_RENAMED = 0x0800;
    protected const int ITEM_MODIFIED = 0x1000;

    /** The content of the directory may have changed without an event for each entry. */
    protected const int RESCAN = self::MUST_SCAN_SUB_DIRS | self::ROOT_CHANGED | self::ITEM_RENAMED;

    /** Seconds FSEvents waits to group events. */
    protected const float LATENCY = 0.05;

    /** Seconds between two reads of the pending events. */
    protected const float READ_INTERVAL = 0.1;

    protected FFI $ffi;

    /** @var array<string, callable[]> */
    protected array $events = [];

    /** @var array<string, ?string> Directory => regex */
    protected array $paths = [];

    /** @var array<string, array{dir: bool, signature: int[], racy: bool}> */
    protected array $known = [];

    /** @var array<string, int> Path => flags received and not handled yet */
    protected array $pending = [];

    protected bool $running = false;

    public function __construct()
    {
        $this->ffi = FFI::cdef('
            typedef struct { long version; void *retain; void *release; void *describe; void *equal; } CFArrayCallBacks;
            typedef void (*FSEventStreamCallback)(
                void *stream, void *info, size_t count, void *paths, uint32_t *flags, uint64_t *ids
            );

            extern CFArrayCallBacks kCFTypeArrayCallBacks;
            extern void *kCFRunLoopDefaultMode;

            void *CFStringCreateWithCString(void *allocator, const char *string, uint32_t encoding);
            void *CFArrayCreateMutable(void *allocator, long capacity, const CFArrayCallBacks *callbacks);
            void CFArrayAppendValue(void *array, void *value);
            void CFRelease(void *object);
            void *CFRunLoopGetCurrent(void);
            int32_t CFRunLoopRunInMode(void *mode, double seconds, unsigned char returnAfterSourceHandled);

            void *FSEventStreamCreate(
                void *allocator, FSEventStreamCallback callback, void *context, void *paths,
                uint64_t since, double latency, uint32_t options
            );
            void FSEventStreamScheduleWithRunLoop(void *stream, void *runLoop, void *mode);
            unsigned char FSEventStreamStart(void *stream);
            void FSEventStreamStop(void *stream);
            void FSEventStreamInvalidate(void *stream);
            void FSEventStreamRelease(void *stream);
        ', self::LIBRARY);
    }

    public function on(Event|array $events, callable $callback): static
    {
        $events = is_array($events) ? $events : [$events];

        foreach ($events as $event) {
            $this->events[$event->value][] = $callback;
        }

        return $this;
    }

    public function add(string $path, ?string $regex = null): static
    {
        // FSEvents reports real paths: /tmp/a is received as /private/tmp/a
        $real = realpath($path);

        if ($real && is_dir($real)) {
            $this->paths[$real] = $regex;
        }

        return $this;
    }

    /**
     * Blocks until stop() is called.
     */
    public function run(): void
    {
        if (!$this->paths) {
            throw new AddWatchException('There is no existing directory to watch.');
        }

        // Started before the first scan, so a change made during the scan is not lost.
        $stream = $this->createStream();
        if (!$this->startStream($stream)) {
            $this->ffi->FSEventStreamInvalidate($stream);
            $this->ffi->FSEventStreamRelease($stream);

            throw new AddWatchException('Failed to watch ' . implode(', ', array_keys($this->paths)));
        }

        try {
            // The Swoole loop has to stay alive between two reads: callbacks may use its timers.
            run(function () {
                $this->known = [];
                foreach (array_keys($this->paths) as $path) {
                    $this->sync($path);
                }

                $this->running = true;
                $this->fireEvent(Event::READY);

                while ($this->running) {
                    $this->readEvents();
                    $this->handleEvents();
                    Coroutine::sleep(self::READ_INTERVAL);
                }
            });
        } finally {
            $this->running = false;
            $this->ffi->FSEventStreamStop($stream);
            $this->ffi->FSEventStreamInvalidate($stream);
            $this->ffi->FSEventStreamRelease($stream);
        }
    }

    public function stop(): void
    {
        $this->running = false;
    }

    protected function createStream(): CData
    {
        $paths = $this->ffi->CFArrayCreateMutable(null, 0, FFI::addr($this->ffi->kCFTypeArrayCallBacks));
        foreach (array_keys($this->paths) as $path) {
            $string = $this->ffi->CFStringCreateWithCString(null, $path, self::UTF8);
            $this->ffi->CFArrayAppendValue($paths, $string);
            $this->ffi->CFRelease($string);
        }

        $stream = $this->ffi->FSEventStreamCreate(
            null,
            $this->receive(...),
            null,
            $paths,
            self::SINCE_NOW,
            self::LATENCY,
            self::NO_DEFER | self::WATCH_ROOT | self::FILE_EVENTS
        );
        $this->ffi->CFRelease($paths);

        return $stream;
    }

    protected function startStream(CData $stream): bool
    {
        // A run loop calls back on this thread. A dispatch queue would use another one and crash PHP.
        $this->ffi->FSEventStreamScheduleWithRunLoop(
            $stream,
            $this->ffi->CFRunLoopGetCurrent(),
            $this->ffi->kCFRunLoopDefaultMode
        );

        return (bool) $this->ffi->FSEventStreamStart($stream);
    }

    /**
     * Called by FSEvents. An exception here is fatal, so it only stores what it receives.
     */
    protected function receive(?CData $stream, ?CData $info, int $count, CData $paths, CData $flags, CData $ids): void
    {
        $paths = $this->ffi->cast('char **', $paths);

        for ($i = 0; $i < $count; $i++) {
            $path = rtrim(FFI::string($paths[$i]), '/') ?: '/';
            $this->pending[$path] = ($this->pending[$path] ?? 0) | $flags[$i];
        }
    }

    protected function readEvents(): void
    {
        do {
            $result = $this->ffi->CFRunLoopRunInMode($this->ffi->kCFRunLoopDefaultMode, 0, 1);
        } while ($result === self::RUN_LOOP_HANDLED_SOURCE);
    }

    protected function handleEvents(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $path => $flags) {
            $this->sync($path, $flags);
        }
    }

    /**
     * Compare a path with its last known state and fire the matching event.
     */
    protected function sync(string $path, int $flags = 0): void
    {
        $before = $this->known[$path] ?? null;
        $after = $this->inspect($path);

        if ($before && $before['dir'] !== ($after['dir'] ?? null)) {
            $this->forget($path);
            $before = null;
        }

        if (!$after) {
            return;
        }

        $this->known[$path] = $after;

        if ($after['dir']) {
            if (!$before) {
                $this->fireEvent(Event::ADD_DIR, $path);
                $this->discover($path);
            } elseif ($flags & self::RESCAN) {
                foreach ($this->knownInside($path) as $child) {
                    $this->sync($child, self::ITEM_MODIFIED);
                }
                $this->discover($path);
            }
        } elseif (!$before) {
            $this->fireEvent(Event::ADD, $path);
        } elseif (
            $before['signature'] !== $after['signature']
            || ($before['racy'] && $flags & self::ITEM_MODIFIED)
        ) {
            $this->fireEvent(Event::CHANGE, $path);
        }
    }

    /**
     * Add what is in the directory and not known yet: a directory that is moved here
     * comes with a single event, for itself.
     */
    protected function discover(string $directory): void
    {
        // It may be gone already
        foreach (@scandir($directory) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = rtrim($directory, '/') . "/$name";
            if (!isset($this->known[$path])) {
                $this->sync($path);
            } elseif ($this->known[$path]['dir']) {
                $this->discover($path);
            }
        }
    }

    protected function forget(string $path): void
    {
        foreach ([...array_reverse($this->knownInside($path)), $path] as $item) {
            $event = $this->known[$item]['dir'] ? Event::UNLINK_DIR : Event::UNLINK;
            unset($this->known[$item]);
            $this->fireEvent($event, $item);
        }
    }

    /**
     * @return string[]
     */
    protected function knownInside(string $path): array
    {
        if (!$this->known[$path]['dir']) {
            return [];
        }

        $prefix = rtrim($path, '/') . '/';

        return array_values(array_filter(
            array_keys($this->known),
            static fn (string $item) => $item !== $path && str_starts_with($item, $prefix)
        ));
    }

    /**
     * State of a path on the disk, null when it does not exist or is not watched.
     *
     * @return array{dir: bool, signature: int[], racy: bool}|null
     */
    protected function inspect(string $path): ?array
    {
        clearstatcache();
        $now = time();
        $stat = @stat($path);

        if ($stat && is_dir($path)) {
            // As in the other drivers, links to directories are not followed
            return is_link($path) ? null : ['dir' => true, 'signature' => [], 'racy' => false];
        }

        if (!$stat || !is_file($path) || !$this->matches($path)) {
            return null;
        }

        return [
            'dir' => false,
            'signature' => [$stat['mtime'], $stat['size'], $stat['ino']],
            // mtime is in seconds: another write in this second could leave the same signature
            'racy' => $stat['mtime'] >= $now,
        ];
    }

    protected function matches(string $path): bool
    {
        foreach ($this->paths as $directory => $regex) {
            if (
                str_starts_with($path, rtrim($directory, '/') . '/')
                && (!$regex || preg_match("/{$regex}/", $path))
            ) {
                return true;
            }
        }

        return false;
    }

    protected function fireEvent(Event $event, ?string $path = null): void
    {
        // The first scan only records what exists
        if (!$this->running) {
            return;
        }

        $callbacks = [...$this->events[$event->value] ?? [], ...$this->events[Event::ALL->value] ?? []];

        foreach ($callbacks as $callback) {
            try {
                $callback($event, $path);
            } catch (\Throwable $e) {
                // One failing callback must not hide the other events
                echo '[Watcher Error] ' . $e->getMessage() . PHP_EOL;
            }
        }
    }
}
