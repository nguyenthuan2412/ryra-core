<?php

namespace Ryra\Core\RateLimit\Drivers;

use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;

/**
 * File driver — no external dependencies.
 * Best for: small/medium traffic, single-server, dev environments.
 *
 * Every change happens under an exclusive lock on the key's file, so concurrent requests and
 * workers never lose an update. Run prune() from a scheduled task to delete expired files.
 */
class FileDriver implements RateLimiterDriverInterface
{
    public function __construct(
        private string $folder,
        private string $prefix = 'rl:',
    ) {}

    private function filePath(string $key): string
    {
        $hash = sha1($this->prefix . $key);

        return $this->folder . '/' . substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $hash . '.rl';
    }

    /**
     * Run $callback(?array $entry) under a lock on the file of $path. The callback returns
     * [entry to write or null to keep the file, false to delete it; result].
     */
    private function locked(string $path, callable $callback): mixed
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            // Another worker may create it at the same time.
            @mkdir($directory, 0777, true);
        }

        while (true) {
            $handle = fopen($path, 'c+');
            flock($handle, LOCK_EX);

            // Deleted by another request while we waited for the lock: its file is not ours.
            clearstatcache(true, $path);
            if (fstat($handle)['ino'] === (@stat($path)['ino'] ?? null)) {
                break;
            }

            fclose($handle);
        }

        try {
            $entry = json_decode((string) stream_get_contents($handle), true);
            if (!is_array($entry) || $entry['expires_at'] <= time()) {
                $entry = null;
            }

            [$write, $result] = $callback($entry);

            if ($write === false) {
                unlink($path);
            } elseif ($write !== null) {
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, json_encode($write));
            }

            return $result;
        } finally {
            fclose($handle);
        }
    }

    private function read(string $key): ?array
    {
        $path = $this->filePath($key);

        return is_file($path) ? $this->locked($path, static fn (?array $entry) => [null, $entry]) : null;
    }

    public function increment(string $key, int $ttl): int
    {
        return $this->locked($this->filePath($key), static function (?array $entry) use ($ttl) {
            $entry ??= ['count' => 0, 'expires_at' => time() + $ttl];
            $entry['count']++;

            return [$entry, $entry['count']];
        });
    }

    public function getData(string $key): ?array
    {
        return $this->read($key)['payload'] ?? null;
    }

    public function setData(string $key, array $data, int $ttl): bool
    {
        return $this->update($key, $ttl, static fn () => [$data, true]);
    }

    public function update(string $key, int $ttl, callable $callback): mixed
    {
        return $this->locked($this->filePath($key), static function (?array $entry) use ($ttl, $callback) {
            [$data, $result] = $callback($entry['payload'] ?? null);

            return [['payload' => $data, 'expires_at' => time() + $ttl], $result];
        });
    }

    public function reset(string $key): bool
    {
        $path = $this->filePath($key);

        return !is_file($path) || $this->locked($path, static fn () => [false, true]);
    }

    public function ttl(string $key): int
    {
        $entry = $this->read($key);

        return $entry === null ? -2 : $entry['expires_at'] - time();
    }

    /**
     * Delete the files of expired keys. Returns how many were deleted.
     */
    public function prune(): int
    {
        $deleted = 0;

        foreach (glob($this->folder . '/*/*/*.rl') ?: [] as $path) {
            $deleted += $this->locked($path, static fn (?array $entry) => $entry === null ? [false, 1] : [null, 0]);
        }

        return $deleted;
    }
}
