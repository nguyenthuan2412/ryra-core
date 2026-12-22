<?php

namespace Ryra\Core\RateLimit\Drivers;

use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;

/**
 * In-memory driver — process-level storage, no persistence.
 * Best for: unit tests, local development, single-process Swoole workers.
 * Warning: resets on process restart; not suitable for multi-process production.
 *
 * Nothing here yields to another coroutine, so every operation is atomic within the worker.
 */
class MemoryDriver implements RateLimiterDriverInterface
{
    /** Expired entries are removed every SWEEP_EVERY writes, so keys that are never seen again do not pile up. */
    private const int SWEEP_EVERY = 1000;

    private static array $store = [];

    private static int $writes = 0;

    public function __construct(private string $prefix = 'rl:') {}

    private function key(string $key): string
    {
        return $this->prefix . $key;
    }

    private function isExpired(array $entry): bool
    {
        return $entry['expires_at'] <= time();
    }

    /**
     * The entry of a key, or null if missing or expired.
     */
    private function entry(string $fullKey): ?array
    {
        $entry = self::$store[$fullKey] ?? null;

        if ($entry !== null && $this->isExpired($entry)) {
            unset(self::$store[$fullKey]);

            return null;
        }

        return $entry;
    }

    private function write(string $fullKey, array $entry): void
    {
        self::$store[$fullKey] = $entry;

        if (++self::$writes % self::SWEEP_EVERY === 0) {
            foreach (self::$store as $key => $stored) {
                if ($this->isExpired($stored)) {
                    unset(self::$store[$key]);
                }
            }
        }
    }

    public function increment(string $key, int $ttl): int
    {
        $fullKey = $this->key($key);
        $entry   = $this->entry($fullKey) ?? ['count' => 0, 'expires_at' => time() + $ttl];
        $entry['count']++;
        $this->write($fullKey, $entry);

        return $entry['count'];
    }

    public function getData(string $key): ?array
    {
        return $this->entry($this->key($key))['payload'] ?? null;
    }

    public function setData(string $key, array $data, int $ttl): bool
    {
        $this->write($this->key($key), ['payload' => $data, 'expires_at' => time() + $ttl]);

        return true;
    }

    public function update(string $key, int $ttl, callable $callback): mixed
    {
        [$data, $result] = $callback($this->getData($key));
        $this->setData($key, $data, $ttl);

        return $result;
    }

    public function reset(string $key): bool
    {
        unset(self::$store[$this->key($key)]);

        return true;
    }

    public function ttl(string $key): int
    {
        $entry = $this->entry($this->key($key));

        return $entry === null ? -2 : max(0, $entry['expires_at'] - time());
    }

    /**
     * Clear all in-memory entries (useful in tests).
     */
    public static function flush(): void
    {
        self::$store = [];
    }
}
