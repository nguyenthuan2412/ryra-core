<?php

namespace Ryra\Core\RateLimit\Drivers;

use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DB;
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
    /**
     * @param Connection|string|null $connection A connection, or the name of one (null: the default).
     *                                           A name is resolved at each call, so a shared driver
     *                                           uses the connection of the current coroutine.
     */
    public function __construct(
        private Connection|string|null $connection = null,
        private string $table = 'rate_limits',
        private string $prefix = 'rl:',
    ) {
        PortableTable::ensure($this->connection(), $table, [
            'key' => 'string:255',
            'value' => 'text',
            'expires_at' => 'bigint|default:0',
        ], primary: ['key'], indexes: [['expires_at']]);
    }

    private function key(string $key): string
    {
        return $this->prefix . $key;
    }

    private function connection(): Connection
    {
        return $this->connection instanceof Connection ? $this->connection : DB::connection($this->connection);
    }

    private function query(): Builder
    {
        return $this->connection()->table($this->table);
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
     * Run $callback(?array $row) with the row of $fullKey locked (null: missing or expired), and
     * store the values it returns: [values to update, result].
     *
     * Only an existing row is locked. In MySQL, SELECT ... FOR UPDATE on a missing row takes a gap
     * lock, and two requests that then both INSERT deadlock. So an expired placeholder row is
     * inserted first, on its own without a transaction, where it holds no lock.
     */
    private function locked(string $fullKey, callable $callback): mixed
    {
        // Three passes: the row may be deleted (reset, prune) between the insert and the lock.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->query()->insertOrIgnore(['key' => $fullKey, 'value' => '', 'expires_at' => 1]);

            [$found, $result] = $this->connection()->transaction(function () use ($fullKey, $callback): array {
                $row = $this->query()->where('key', $fullKey)->lockForUpdate()->first();

                if ($row === null) {
                    return [false, null];
                }

                [$values, $result] = $callback($this->expired($row, time()) ? null : $row);
                $this->query()->where('key', $fullKey)->update($values);

                return [true, $result];
            }, 3);

            if ($found) {
                return $result;
            }
        }

        throw new \RuntimeException('Unable to lock the rate limit row for ['.$fullKey.'].');
    }

    /**
     * {@inheritdoc}
     */
    public function increment(string $key, int $ttl): int
    {
        return $this->locked($this->key($key), static function (?array $row) use ($ttl): array {
            if ($row === null) {
                return [['value' => '1', 'expires_at' => time() + $ttl], 1];
            }

            $count = (int) $row['value'] + 1;

            return [['value' => (string) $count], $count];
        });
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
    public function update(string $key, int $ttl, callable $callback): mixed
    {
        return $this->locked($this->key($key), static function (?array $row) use ($ttl, $callback): array {
            $data = $row === null ? null : json_decode((string) $row['value'], true);

            [$data, $result] = $callback(is_array($data) ? $data : null);

            return [['value' => json_encode($data, JSON_THROW_ON_ERROR), 'expires_at' => time() + $ttl], $result];
        });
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
