<?php

namespace Ryra\Core\RateLimit\Drivers;

use Ryra\Core\Database\Connection;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Support\PortableTable;
use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;

/**
 * Database driver — works on MySQL, PostgreSQL and SQLite.
 * Best for: projects without Redis, persistence across restarts.
 *
 * Counters are updated under a row lock (SELECT ... FOR UPDATE; SQLite
 * serializes writers itself), so concurrent requests never lose increments.
 */
class DatabaseDriver implements RateLimiterDriverInterface
{
    public function __construct(
        private Connection $connection,
        private string $table = 'rate_limits',
        private string $prefix = 'rl:',
    ) {
        PortableTable::ensure($connection, $table, [
            'key' => 'string:255',
            'value' => 'text',
            'expires_at' => 'bigint|default:0',
        ], primary: ['key'], indexes: [['expires_at']]);
    }

    private function key(string $key): string
    {
        return $this->prefix . $key;
    }

    private function query(): Builder
    {
        return $this->connection->table($this->table);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function expired(array $row, int $now): bool
    {
        $expiresAt = (int) $row['expires_at'];

        return $expiresAt > 0 && $expiresAt <= $now;
    }

    /**
     * {@inheritdoc}
     */
    public function increment(string $key, int $ttl): int
    {
        $fullKey = $this->key($key);

        return $this->connection->transaction(function () use ($fullKey, $ttl): int {
            $now = time();

            // Two passes at most: if another request creates the row between
            // our read and our insert, the second pass locks and increments it.
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $row = $this->query()->where('key', $fullKey)->lockForUpdate()->first();

                if ($row === null) {
                    $inserted = $this->query()->insertOrIgnore([
                        'key' => $fullKey,
                        'value' => '1',
                        'expires_at' => $now + $ttl,
                    ]);

                    if ($inserted === 1) {
                        return 1;
                    }

                    continue;
                }

                if ($this->expired($row, $now)) {
                    $this->query()->where('key', $fullKey)->update(['value' => '1', 'expires_at' => $now + $ttl]);

                    return 1;
                }

                $count = (int) $row['value'] + 1;
                $this->query()->where('key', $fullKey)->update(['value' => (string) $count]);

                return $count;
            }

            throw new \RuntimeException('Unable to increment the rate limit counter for ['.$fullKey.'].');
        }, 3);
    }

    /**
     * {@inheritdoc}
     */
    public function getData(string $key): ?array
    {
        $row = $this->query()->where('key', $this->key($key))->first();

        if ($row === null) {
            return null;
        }

        if ($this->expired($row, time())) {
            $this->reset($key);

            return null;
        }

        $data = json_decode((string) $row['value'], true);

        return is_array($data) ? $data : null;
    }

    /**
     * {@inheritdoc}
     */
    public function setData(string $key, array $data, int $ttl): bool
    {
        $this->query()->upsert(
            ['key' => $this->key($key), 'value' => json_encode($data, JSON_THROW_ON_ERROR), 'expires_at' => time() + $ttl],
            ['key'],
            ['value', 'expires_at'],
        );

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function reset(string $key): bool
    {
        return (bool) $this->query()->where('key', $this->key($key))->delete();
    }

    /**
     * {@inheritdoc}
     */
    public function ttl(string $key): int
    {
        $row = $this->query()->select(['expires_at'])->where('key', $this->key($key))->first();

        if ($row === null) {
            return -2;
        }

        $expiresAt = (int) $row['expires_at'];

        if ($expiresAt === 0) {
            return -1;
        }

        $remaining = $expiresAt - time();

        return $remaining > 0 ? $remaining : -2;
    }

    /**
     * Delete expired counters (run periodically from a scheduled task).
     */
    public function prune(): int
    {
        return $this->query()
            ->where('expires_at', '>', 0)
            ->where('expires_at', '<=', time())
            ->delete();
    }
}
