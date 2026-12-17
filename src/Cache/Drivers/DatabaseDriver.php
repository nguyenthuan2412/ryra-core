<?php

namespace Ryra\Core\Cache\Drivers;

use DateInterval;
use Ryra\Core\Cache\Marshallers\MarshallerInterface;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Support\PortableTable;

/**
 * Cache store backed by a table (key, item, lifetime, time), portable across
 * MySQL, PostgreSQL and SQLite.
 *
 * "lifetime" is the TTL in seconds (0 = forever) and "time" the write time,
 * so an item is fresh while time() < time + lifetime.
 */
class DatabaseDriver extends AbstractDriver
{
    public function __construct(
        protected Connection $connection,
        protected string $table,
        MarshallerInterface $marshaller,
        ?string $prefix = null,
    ) {
        parent::__construct($marshaller, $prefix);

        PortableTable::ensure($connection, $table, [
            'key' => 'string:255',
            'item' => 'binary',
            'lifetime' => 'int|default:0',
            'time' => 'int|default:0',
        ], primary: ['key']);
    }

    protected function newQuery(): Builder
    {
        return $this->connection->table($this->table);
    }

    /**
     * Binary payloads: PostgreSQL BYTEA cannot take raw bytes as a text
     * parameter (NUL bytes, backslashes), so send its hex input format.
     */
    protected function encodePayload(string $payload): string
    {
        return $this->connection->driver() === 'pgsql' ? '\\x'.bin2hex($payload) : $payload;
    }

    /**
     * pdo_pgsql returns BYTEA columns as streams.
     */
    protected function decodePayload(mixed $payload): string
    {
        if (is_resource($payload)) {
            return (string) stream_get_contents($payload);
        }

        return (string) $payload;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function isFresh(array $row): bool
    {
        $lifetime = (int) $row['lifetime'];

        return $lifetime === 0 || \time() < (int) $row['time'] + $lifetime;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $row = $this->newQuery()->where('key', $this->getKey($key))->first();

        if ($row === null) {
            return $default;
        }

        if (!$this->isFresh($row)) {
            $this->delete($key);

            return $default;
        }

        return $this->marshaller->unmarshall($this->decodePayload($row['item']));
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        // One atomic statement instead of select-then-insert/update, which
        // races between concurrent writers of the same key.
        $this->newQuery()->upsert(
            [
                'key' => $this->getKey($key),
                'item' => $this->encodePayload($this->marshaller->marshall($value)),
                'lifetime' => $this->ttlToInt($ttl),
                'time' => \time(),
            ],
            ['key'],
            ['item', 'lifetime', 'time'],
        );

        return true;
    }

    public function delete(string $key): bool
    {
        $this->newQuery()->where('key', $this->getKey($key))->delete();

        // PSR-16: deleting a missing key is still a success.
        return true;
    }

    public function clear(): bool
    {
        if ($this->prefix === null || $this->prefix === '') {
            $this->newQuery()->truncate();

            return true;
        }

        // Only this store's keys: the table may be shared between prefixes.
        // substr() (same on every engine) avoids LIKE escaping differences.
        $column = $this->connection->getQueryGrammar()->wrap('key');
        $this->newQuery()
            ->whereRaw('substr('.$column.', 1, ?) = ?', [mb_strlen($this->prefix), $this->prefix])
            ->delete();

        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $keysList = iterator_to_list($keys);

        if ($keysList === []) {
            return [];
        }

        $rows = $this->newQuery()
            ->whereIn('key', \array_map([$this, 'getKey'], $keysList))
            ->get();

        $byKey = [];

        foreach ($rows as $row) {
            $byKey[$row['key']] = $row;
        }

        $results = [];
        $expired = [];

        foreach ($keysList as $key) {
            $row = $byKey[$this->getKey($key)] ?? null;

            if ($row === null) {
                $results[$key] = $default;
            } elseif (!$this->isFresh($row)) {
                $expired[] = $key;
                $results[$key] = $default;
            } else {
                $results[$key] = $this->marshaller->unmarshall($this->decodePayload($row['item']));
            }
        }

        if ($expired !== []) {
            $this->deleteMultiple($expired);
        }

        return $results;
    }

    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
    {
        $rows = [];
        $now = \time();
        $lifetime = $this->ttlToInt($ttl);

        foreach ($values as $key => $value) {
            $rows[$this->getKey((string) $key)] = [
                'key' => $this->getKey((string) $key),
                'item' => $this->encodePayload($this->marshaller->marshall($value)),
                'lifetime' => $lifetime,
                'time' => $now,
            ];
        }

        if ($rows !== []) {
            $this->newQuery()->upsert(array_values($rows), ['key'], ['item', 'lifetime', 'time']);
        }

        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        $keys = \array_map([$this, 'getKey'], iterator_to_list($keys));

        if ($keys !== []) {
            $this->newQuery()->whereIn('key', $keys)->delete();
        }

        return true;
    }

    public function has(string $key): bool
    {
        $row = $this->newQuery()
            ->select(['lifetime', 'time'])
            ->where('key', $this->getKey($key))
            ->first();

        if ($row === null) {
            return false;
        }

        if (!$this->isFresh($row)) {
            $this->delete($key);

            return false;
        }

        return true;
    }
}
