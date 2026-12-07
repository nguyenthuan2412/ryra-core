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
     * Ghi sitemap. Khoá atomic (mkdir) đảm bảo mỗi lúc chỉ một worker ghi file.
     */
    public function write(): void
    {
        $this->withLock(fn() => $this->writeUrls());
    }

    /**
     * Chỉ ghi khi file chưa có, rỗng, cũ hơn $ttl giây hoặc cũ hơn $sourceMtime.
     * Kiểm tra lại sau khi lấy khoá để nhiều worker không cùng ghi.
     *
     * @return bool true nếu lần gọi này thực sự ghi file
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
        // Mỗi lần ghi dùng writer mới để không dính trạng thái file của lần trước.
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
     * Chạy callback trong khoá file. mkdir là atomic trên mọi filesystem nên
     * chỉ một worker/coroutine được ghi sitemap tại một thời điểm.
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

        // Dọn lock dạng file của bản cũ nếu có.
        if (is_file($lockDir)) {
            $this->quietly(static fn(): bool => unlink($lockDir));
        }

        $acquired = false;
        if (!is_dir($lockDir)) {
            $acquired = $this->quietly(static fn(): bool => mkdir($lockDir, 0755));
        }

        if (!$acquired) {
            $mtime = $this->quietly(static fn() => filemtime($lockDir));

            // Lock quá cũ (tiến trình giữ lock bị chết) thì dọn và thử lại.
            if ($mtime !== false && $mtime < time() - 30) {
                $this->quietly(static fn(): bool => rmdir($lockDir));
                if (!is_dir($lockDir)) {
                    $acquired = $this->quietly(static fn(): bool => mkdir($lockDir, 0755));
                }
            }
        }

        if (!$acquired) {
            // Worker/coroutine khác đang ghi: chờ tối đa ~3 giây rồi đọc file hiện có.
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
     * Chạy thao tác filesystem có thể phát warning (mkdir/rmdir/unlink/filemtime)
     * mà không để ErrorHandler của app biến warning thành exception.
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
