<?php

namespace Ryra\Core\SEOTool\Sitemap;

class Sitemap
{
    /**
     * @var \Ryra\Core\SEOTool\Sitemap\Url[]
     */
    protected array $staticUrls = [];

    /**
     * @var class-string<\Ryra\Core\Database\Model\Model>[]
     */
    protected array $models = [];

    public function __construct(
        protected string $file,
        protected int $maxUrls,
        protected bool $pretty = false
    ) {}

    public function addStatic(Url $url): static
    {
        $this->staticUrls[] = $url;
        return $this;
    }

    /**
     * @var class-string<\Ryra\Core\SEOTool\Sitemap\Sitemapable>;
     */
    public function addDynamic(string $model): static
    {
        $this->models[] = $model;
        return $this;
    }

    /**
     * Record sitemap. The atomic key (mkdir) ensures that only one worker writes the file at a time.
     */
    public function write(): void
    {
        $this->withLock(fn() => $this->writeUrls());
    }

    /**
     * Only write when the file does not exist, is empty, is older than $ttl seconds or older than $sourceMtime.
     * Check again after retrieving the key so that multiple workers do not write at the same time.
     *
     * @return bool true if this call actually writes the file
     */
    public function writeIfStale(int $ttl = 0, int $sourceMtime = 0): bool
    {
        if ($this->isFresh($ttl, $sourceMtime)) {
            return false;
        }

        return (bool) $this->withLock(function () use ($ttl, $sourceMtime): bool {
            if ($this->isFresh($ttl, $sourceMtime)) {
                return false;
            }

            $this->writeUrls();

            return true;
        });
    }

    protected function writeUrls(): void
    {
        // Use a new writer each time to write so that the file status of the previous time is not stuck.
        $writer = new SitemapWriter($this->file, $this->maxUrls, $this->pretty);

        foreach ($this->staticUrls as $url) {
            $writer->writeUrl($url);
        }

        foreach ($this->models as $class) {
            $query = (new $class())->query();
            $class::sitemapQuery($query);

            /**
             * @var \Ryra\Core\SEOTool\Sitemap\Sitemapable[]
             */
            $models = $query->cursor();
            foreach ($models as $model) {
                $writer->writeUrl($model->toSitemapTag());
            }
        }

        $writer->close();
    }

    protected function isFresh(int $ttl, int $sourceMtime): bool
    {
        clearstatcache(true, $this->file);

        if (!is_file($this->file)) {
            return false;
        }

        $size = $this->quietly(fn() => filesize($this->file));
        if ($size === false || $size === 0) {
            return false;
        }

        $mtime = $this->quietly(fn() => filemtime($this->file));
        if ($mtime === false) {
            return false;
        }

        if ($ttl > 0 && $mtime < time() - $ttl) {
            return false;
        }

        return $sourceMtime <= 0 || $mtime >= $sourceMtime;
    }

    /**
     * Run callback in file lock. mkdir is atomic on every filesystem so
     * Only one worker/coroutine can write the sitemap at a time.
     *
     * @param callable(): mixed $callback
     */
    protected function withLock(callable $callback): mixed
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !$this->quietly(static fn(): bool => mkdir($dir, 0755, true)) && !is_dir($dir)) {
            return false;
        }

        $lockDir = $this->file . '.lock';

        // Clean up file locks of the old version, if any.
        if (is_file($lockDir)) {
            $this->quietly(static fn(): bool => unlink($lockDir));
        }

        $acquired = false;
        if (!is_dir($lockDir)) {
            $acquired = $this->quietly(static fn(): bool => mkdir($lockDir, 0755));
        }

        if (!$acquired) {
            $mtime = $this->quietly(static fn() => filemtime($lockDir));

            // The lock is too old (the process holding the lock is dead), then clean it up and try again.
            if ($mtime !== false && $mtime < time() - 30) {
                $this->quietly(static fn(): bool => rmdir($lockDir));
                if (!is_dir($lockDir)) {
                    $acquired = $this->quietly(static fn(): bool => mkdir($lockDir, 0755));
                }
            }
        }

        if (!$acquired) {
            // Another worker/coroutine is writing: wait up to ~3 seconds then read the existing file.
            for ($i = 0; $i < 300 && is_dir($lockDir); $i++) {
                usleep(10000);
            }

            return false;
        }

        try {
            return $callback();
        } finally {
            $this->quietly(static fn(): bool => rmdir($lockDir));
        }
    }

    /**
     * Running a filesystem operation may generate a warning (mkdir/rmdir/unlink/filemtime)
     * without letting the app's ErrorHandler turn a warning into an exception.
     *
     * @param callable(): mixed $callback
     */
    protected function quietly(callable $callback): mixed
    {
        set_error_handler(static fn(): bool => true);

        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }
}
