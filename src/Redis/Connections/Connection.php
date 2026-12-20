<?php

namespace Ryra\Core\Redis\Connections;

use Closure;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * The commands behave the same on every client:
 *  - a missing value is null, a command refused by Redis throws the client's exception
 *  - key names never contain the configured prefix, in both directions
 *  - inside MULTI a command returns a placeholder (true, 0, [] or null); exec() returns the real values
 */
abstract class Connection
{
    protected object $client;

    protected ?string $name = null;

    protected int $lastQueryTime;

    protected bool $inTransaction = false;

    /** @var array<int, Closure> Converters of the commands queued by MULTI */
    protected array $queue = [];

    /** The connection may have another database, a WATCH or a MULTI that this class did not see. */
    protected bool $dirty = false;

    public function __construct(object $client)
    {
        $this->client = $client;
        $this->lastQueryTime = time();
    }

    /**
     * Get the raw client.
     */
    public function client(): object
    {
        $this->dirty = true;
        return $this->client;
    }

    /**
     * Set connection name.
     */
    public function setName(string $name): static
    {
        $this->name = $name;
        return $this;
    }

    /**
     * Get connection name.
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * Execute Redis command.
     */
    public function command(string $method, array $parameters = []): mixed
    {
        $this->dirty = true;
        $this->lastQueryTime = time();

        if ($this->inTransaction) {
            $this->queue[] = static fn($value) => $value;
        }

        return $this->client->{$method}(...$parameters);
    }

    /**
     * Time of the last command.
     */
    public function getLastQueryTime(): int
    {
        return $this->lastQueryTime;
    }

    /**
     * Prepare a connection that waited in the pool for its next user.
     */
    public function refresh(): void
    {
    }

    /**
     * Clean the connection before another user gets it: no open transaction, the given database.
     */
    public function reset(int $database = 0): void
    {
        if ($this->inTransaction) {
            $this->discard();
        }

        if (!$this->dirty) {
            return;
        }

        try {
            $this->client->discard();
        } catch (Throwable) {
            // No transaction was opened on the raw client.
        }

        $this->bool('unwatch');
        $this->select($database);
        $this->dirty = false;
    }

    /**
     * Ping Redis server.
     */
    abstract public function ping(): bool;

    /**
     * Close the connection.
     */
    abstract public function disconnect(): void;

    /**
     * Close the connection. Called by the pool when it is flushed.
     */
    public function close(): void
    {
        $this->disconnect();
    }

    // ==================== String Commands ====================

    /**
     * Get a value from Redis.
     */
    public function get(string $key): mixed
    {
        return $this->value('get', $key);
    }

    /**
     * Set a value in Redis.
     *
     * $options: seconds (60), or NX, XX, KEEPTTL and EX, PX, EXAT, PXAT with their value,
     * written as ['NX', 'EX' => 60] or ['NX', 'EX', 60].
     */
    public function set(string $key, mixed $value, mixed $options = null): bool
    {
        return $this->bool('set', $key, $value, ...$this->setArguments($options));
    }

    /**
     * Set a value with expiration.
     */
    public function setex(string $key, int $seconds, mixed $value): bool
    {
        return $this->bool('setex', $key, $seconds, $value);
    }

    /**
     * Set value only if key does not exist.
     */
    public function setnx(string $key, mixed $value): bool
    {
        return $this->bool('setnx', $key, $value);
    }

    /**
     * Delete keys.
     */
    public function del(string ...$keys): int
    {
        return $keys === [] ? 0 : $this->int('del', ...array_values($keys));
    }

    /**
     * Check if key exists.
     */
    public function exists(string $key): bool
    {
        return $this->bool('exists', $key);
    }

    /**
     * Set expiration on key.
     */
    public function expire(string $key, int $seconds): bool
    {
        return $this->bool('expire', $key, $seconds);
    }

    /**
     * Get TTL of key.
     */
    public function ttl(string $key): int
    {
        return $this->int('ttl', $key);
    }

    /**
     * Set expiration in milliseconds.
     */
    public function pexpire(string $key, int $milliseconds): bool
    {
        return $this->bool('pexpire', $key, $milliseconds);
    }

    /**
     * Get TTL in milliseconds.
     */
    public function pttl(string $key): int
    {
        return $this->int('pttl', $key);
    }

    /**
     * Remove expiration from key.
     */
    public function persist(string $key): bool
    {
        return $this->bool('persist', $key);
    }

    /**
     * Get multiple values.
     */
    public function mget(array $keys): array
    {
        return $keys === [] ? [] : $this->values('mget', array_values($keys));
    }

    /**
     * Set multiple values.
     */
    public function mset(array $dictionary): bool
    {
        return $this->bool('mset', $dictionary);
    }

    /**
     * Increment value.
     */
    public function incr(string $key): int
    {
        return $this->int('incr', $key);
    }

    /**
     * Increment by value.
     */
    public function incrby(string $key, int $value): int
    {
        return $this->int('incrby', $key, $value);
    }

    /**
     * Increment by float.
     */
    public function incrbyfloat(string $key, float $value): float
    {
        return $this->float('incrbyfloat', $key, $value);
    }

    /**
     * Decrement value.
     */
    public function decr(string $key): int
    {
        return $this->int('decr', $key);
    }

    /**
     * Decrement by value.
     */
    public function decrby(string $key, int $value): int
    {
        return $this->int('decrby', $key, $value);
    }

    /**
     * Append value to key.
     */
    public function append(string $key, string $value): int
    {
        return $this->int('append', $key, $value);
    }

    /**
     * Get string length of value.
     */
    public function strlen(string $key): int
    {
        return $this->int('strlen', $key);
    }

    // ==================== Key Commands ====================

    /**
     * Get keys by pattern.
     */
    public function keys(string $pattern): array
    {
        return $this->execute('keys', [$pattern], fn($keys) => $this->withoutPrefix($keys ?: []), []);
    }

    /**
     * Scan keys. Start with a null cursor; false means that everything has been read:
     *
     *   $cursor = null;
     *   while (($keys = $redis->scan($cursor, 'user:*')) !== false) { ... }
     */
    public function scan(?int &$cursor, string $pattern = '*', int $count = 10): array|false
    {
        if ($this->inTransaction) {
            throw new LogicException('SCAN cannot be used inside a transaction.');
        }

        if ($cursor === 0) {
            return false;
        }

        return $this->withoutPrefix($this->scanPage($cursor, $pattern, $count));
    }

    /**
     * Read the next page that has keys, or the last page.
     */
    abstract protected function scanPage(?int &$cursor, string $pattern, int $count): array;

    /**
     * Get key type.
     */
    abstract public function type(string $key): string;

    /**
     * Rename key.
     */
    public function rename(string $key, string $newKey): bool
    {
        return $this->bool('rename', $key, $newKey);
    }

    /**
     * Rename key only if new key does not exist.
     */
    public function renamenx(string $key, string $newKey): bool
    {
        return $this->bool('renamenx', $key, $newKey);
    }

    /**
     * Select database.
     */
    public function select(int $database): bool
    {
        $this->dirty = true;
        return $this->bool('select', $database);
    }

    /**
     * Flush database.
     */
    public function flushdb(): bool
    {
        return $this->bool('flushdb');
    }

    // ==================== Hash Commands ====================

    /**
     * Hash set.
     */
    public function hset(string $key, string $field, mixed $value): int|bool
    {
        return $this->int('hset', $key, $field, $value);
    }

    /**
     * Hash get.
     */
    public function hget(string $key, string $field): mixed
    {
        return $this->value('hget', $key, $field);
    }

    /**
     * Hash get all.
     */
    public function hgetall(string $key): array
    {
        return $this->list('hgetall', $key);
    }

    /**
     * Hash exists.
     */
    public function hexists(string $key, string $field): bool
    {
        return $this->bool('hexists', $key, $field);
    }

    /**
     * Hash delete.
     */
    public function hdel(string $key, string ...$fields): int
    {
        return $fields === [] ? 0 : $this->int('hdel', $key, ...array_values($fields));
    }

    /**
     * Hash multiple set.
     */
    public function hmset(string $key, array $dictionary): bool
    {
        return $this->bool('hmset', $key, $dictionary);
    }

    /**
     * Hash multiple get.
     */
    public function hmget(string $key, array $fields): array
    {
        if ($fields === []) {
            return [];
        }

        $fields = array_values($fields);

        return $this->execute(
            'hmget',
            [$key, $fields],
            fn($values) => array_combine($fields, $this->nullable(array_values($values))),
            [],
        );
    }

    /**
     * Hash increment by integer.
     */
    public function hincrby(string $key, string $field, int $value): int
    {
        return $this->int('hincrby', $key, $field, $value);
    }

    /**
     * Hash increment by float.
     */
    public function hincrbyfloat(string $key, string $field, float $value): float
    {
        return $this->float('hincrbyfloat', $key, $field, $value);
    }

    /**
     * Hash length (number of fields).
     */
    public function hlen(string $key): int
    {
        return $this->int('hlen', $key);
    }

    /**
     * Hash keys.
     */
    public function hkeys(string $key): array
    {
        return $this->list('hkeys', $key);
    }

    /**
     * Hash values.
     */
    public function hvals(string $key): array
    {
        return $this->list('hvals', $key);
    }

    /**
     * Hash set if not exists.
     */
    public function hsetnx(string $key, string $field, mixed $value): bool
    {
        return $this->bool('hsetnx', $key, $field, $value);
    }

    // ==================== List Commands ====================

    /**
     * List push left.
     */
    public function lpush(string $key, mixed ...$values): int
    {
        return $this->int('lpush', $key, ...array_values($values));
    }

    /**
     * List push right.
     */
    public function rpush(string $key, mixed ...$values): int
    {
        return $this->int('rpush', $key, ...array_values($values));
    }

    /**
     * List pop left.
     */
    public function lpop(string $key): mixed
    {
        return $this->value('lpop', $key);
    }

    /**
     * List pop right.
     */
    public function rpop(string $key): mixed
    {
        return $this->value('rpop', $key);
    }

    /**
     * Blocking list pop left.
     */
    public function blpop(array $keys, int|float $timeout): ?array
    {
        return $this->blockingPop('blpop', $keys, $timeout);
    }

    /**
     * Blocking list pop right.
     */
    public function brpop(array $keys, int|float $timeout): ?array
    {
        return $this->blockingPop('brpop', $keys, $timeout);
    }

    /**
     * List length.
     */
    public function llen(string $key): int
    {
        return $this->int('llen', $key);
    }

    /**
     * List range.
     */
    public function lrange(string $key, int $start, int $stop): array
    {
        return $this->list('lrange', $key, $start, $stop);
    }

    /**
     * Get element by index.
     */
    public function lindex(string $key, int $index): mixed
    {
        return $this->value('lindex', $key, $index);
    }

    /**
     * Set element by index.
     */
    public function lset(string $key, int $index, mixed $value): bool
    {
        return $this->bool('lset', $key, $index, $value);
    }

    /**
     * Remove elements from list.
     */
    public function lrem(string $key, int $count, mixed $value): int
    {
        return $this->int('lrem', $key, $count, $value);
    }

    // ==================== Set Commands ====================

    /**
     * Set add.
     */
    public function sadd(string $key, mixed ...$members): int
    {
        return $this->int('sadd', $key, ...array_values($members));
    }

    /**
     * Set remove.
     */
    public function srem(string $key, mixed ...$members): int
    {
        return $this->int('srem', $key, ...array_values($members));
    }

    /**
     * Set members.
     */
    public function smembers(string $key): array
    {
        return $this->list('smembers', $key);
    }

    /**
     * Set is member.
     */
    public function sismember(string $key, mixed $member): bool
    {
        return $this->bool('sismember', $key, $member);
    }

    /**
     * Set cardinality.
     */
    public function scard(string $key): int
    {
        return $this->int('scard', $key);
    }

    /**
     * Set union.
     */
    public function sunion(string ...$keys): array
    {
        return $this->list('sunion', ...array_values($keys));
    }

    /**
     * Set intersection.
     */
    public function sinter(string ...$keys): array
    {
        return $this->list('sinter', ...array_values($keys));
    }

    /**
     * Set difference.
     */
    public function sdiff(string ...$keys): array
    {
        return $this->list('sdiff', ...array_values($keys));
    }

    /**
     * Remove and return random member. With a count above 1, returns a list.
     */
    public function spop(string $key, int $count = 1): mixed
    {
        return $count > 1 ? $this->list('spop', $key, $count) : $this->value('spop', $key);
    }

    /**
     * Get random member without removing.
     */
    public function srandmember(string $key, ?int $count = null): mixed
    {
        return $count !== null ? $this->list('srandmember', $key, $count) : $this->value('srandmember', $key);
    }

    // ==================== Sorted Set Commands ====================

    /**
     * Add member to sorted set.
     */
    public function zadd(string $key, float $score, mixed $member, mixed ...$extra): int
    {
        return $this->int('zadd', $key, $score, $member, ...array_values($extra));
    }

    /**
     * Remove member from sorted set.
     */
    public function zrem(string $key, mixed ...$members): int
    {
        return $this->int('zrem', $key, ...array_values($members));
    }

    /**
     * Get score of member.
     */
    public function zscore(string $key, mixed $member): ?float
    {
        return $this->execute('zscore', [$key, $member], static fn($score) => is_numeric($score) ? (float) $score : null, null);
    }

    /**
     * Get rank of member (ascending).
     */
    public function zrank(string $key, mixed $member): ?int
    {
        return $this->rank('zrank', $key, $member);
    }

    /**
     * Get rank of member (descending).
     */
    public function zrevrank(string $key, mixed $member): ?int
    {
        return $this->rank('zrevrank', $key, $member);
    }

    /**
     * Get range by rank (ascending).
     */
    public function zrange(string $key, int $start, int $stop, bool $withScores = false): array
    {
        return $this->range('zrange', [$key, $start, $stop], ['withscores' => $withScores]);
    }

    /**
     * Get range by rank (descending).
     */
    public function zrevrange(string $key, int $start, int $stop, bool $withScores = false): array
    {
        return $this->range('zrevrange', [$key, $start, $stop], ['withscores' => $withScores]);
    }

    /**
     * Get range by score.
     */
    public function zrangebyscore(string $key, string $min, string $max, array $options = []): array
    {
        return $this->range('zrangebyscore', [$key, $min, $max], $options);
    }

    /**
     * Get reverse range by score.
     */
    public function zrevrangebyscore(string $key, string $max, string $min, array $options = []): array
    {
        return $this->range('zrevrangebyscore', [$key, $max, $min], $options);
    }

    /**
     * Get sorted set cardinality.
     */
    public function zcard(string $key): int
    {
        return $this->int('zcard', $key);
    }

    /**
     * Count members in score range.
     */
    public function zcount(string $key, string $min, string $max): int
    {
        return $this->int('zcount', $key, $min, $max);
    }

    /**
     * Increment score of member.
     */
    public function zincrby(string $key, float $increment, mixed $member): float
    {
        return $this->float('zincrby', $key, $increment, $member);
    }

    /**
     * Remove members by rank range.
     */
    public function zremrangebyrank(string $key, int $start, int $stop): int
    {
        return $this->int('zremrangebyrank', $key, $start, $stop);
    }

    /**
     * Remove members by score range.
     */
    public function zremrangebyscore(string $key, string $min, string $max): int
    {
        return $this->int('zremrangebyscore', $key, $min, $max);
    }

    // ==================== Transaction Commands ====================

    /**
     * Start transaction.
     */
    public function multi(): static
    {
        $this->execute('multi', [], static fn() => null, null);
        $this->inTransaction = true;
        $this->queue = [];

        return $this;
    }

    /**
     * Execute transaction. Returns false when a watched key has changed.
     *
     * Redis does not roll back: when one command fails this throws, and the others are applied.
     */
    public function exec(): array|false
    {
        $queue = $this->queue;
        $this->inTransaction = false;
        $this->queue = [];
        $this->lastQueryTime = time();

        $results = $this->execTransaction();

        // Commands sent directly on the raw client have no converter.
        if ($results === false || count($results) !== count($queue)) {
            return $results;
        }

        return array_map(static fn($convert, $value) => $convert($value), $queue, $results);
    }

    /**
     * Send EXEC. Returns the values as the client gives them.
     */
    abstract protected function execTransaction(): array|false;

    /**
     * Discard transaction.
     */
    public function discard(): bool
    {
        $this->inTransaction = false;
        $this->queue = [];

        return $this->bool('discard');
    }

    /**
     * Execute callback within a transaction.
     */
    public function transaction(Closure $callback): array|false
    {
        $this->multi();

        try {
            $callback($this);
        } catch (Throwable $e) {
            try {
                $this->discard();
            } catch (Throwable) {
                // The connection is lost, and the transaction with it. Report the first error.
                $this->disconnect();
            }

            throw $e;
        }

        return $this->exec();
    }

    // ==================== Lua Scripting ====================

    /**
     * Execute Lua script.
     */
    abstract public function eval(string $script, array $keys = [], array $args = []): mixed;

    /**
     * Execute cached Lua script by SHA.
     */
    abstract public function evalsha(string $sha, array $keys = [], array $args = []): mixed;

    // ==================== Pub/Sub Commands ====================

    /**
     * Publish message to channel.
     *
     * @return int Number of subscribers receiving the message
     */
    public function publish(string $channel, string $message): int
    {
        return $this->int('publish', $channel, $message);
    }

    /**
     * Subscribe to channels.
     *
     * Callback received: function(string $channel, string $message)
     * Note: This method blocks until the callback throws; the connection is then closed.
     */
    public function subscribe(array $channels, Closure $callback): void
    {
        $this->listen('subscribe', $channels, $callback);
    }

    /**
     * Subscribe to channels by pattern.
     *
     * Callback received: function(string $channel, string $message, string $pattern)
     * Note: This method blocks until the callback throws; the connection is then closed.
     */
    public function psubscribe(array $patterns, Closure $callback): void
    {
        $this->listen('psubscribe', $patterns, $callback);
    }

    protected function listen(string $method, array $channels, Closure $callback): void
    {
        $this->dirty = true;

        try {
            $this->readMessages(
                $method,
                array_values($channels),
                fn(string $channel, string $message, ?string $pattern = null) => $callback(...array_filter(
                    [$this->stripPrefix($channel), $message, $pattern === null ? null : $this->stripPrefix($pattern)],
                    static fn($argument) => $argument !== null,
                )),
            );
        } finally {
            // A subscribed connection cannot run other commands.
            $this->disconnect();
        }
    }

    /**
     * Pass every message to $receive(channel, message, pattern).
     */
    abstract protected function readMessages(string $method, array $channels, Closure $receive): void;

    // ==================== Execution ====================

    /**
     * Run a command and convert its result, or queue the converter and return $queued inside MULTI.
     */
    abstract protected function execute(string $method, array $arguments, Closure $convert, mixed $queued): mixed;

    /**
     * The prefix that the client adds to the keys.
     */
    abstract protected function prefix(): string;

    protected function bool(string $method, mixed ...$arguments): bool
    {
        return $this->execute($method, $arguments, static fn($value) => (bool) $value, true);
    }

    protected function int(string $method, mixed ...$arguments): int
    {
        return $this->execute($method, $arguments, static fn($value) => (int) $value, 0);
    }

    protected function float(string $method, mixed ...$arguments): float
    {
        return $this->execute($method, $arguments, static fn($value) => (float) $value, 0.0);
    }

    protected function value(string $method, mixed ...$arguments): mixed
    {
        return $this->execute($method, $arguments, static fn($value) => $value === false ? null : $value, null);
    }

    protected function list(string $method, mixed ...$arguments): array
    {
        return $this->execute($method, $arguments, static fn($value) => $value ?: [], []);
    }

    protected function values(string $method, mixed ...$arguments): array
    {
        return $this->execute($method, $arguments, fn($values) => $this->nullable($values ?: []), []);
    }

    protected function rank(string $method, string $key, mixed $member): ?int
    {
        return $this->execute($method, [$key, $member], static fn($rank) => is_int($rank) ? $rank : null, null);
    }

    /**
     * Sorted set range; with scores the result is [member => float score].
     */
    protected function range(string $method, array $arguments, array $options): array
    {
        $options = array_change_key_case($options);
        $withScores = !empty($options['withscores']) || in_array('withscores', $options, true);
        $options = array_filter([
            'withscores' => $withScores,
            'limit' => $options['limit'] ?? null,
        ]);

        if ($options !== []) {
            $arguments[] = $options;
        }

        return $this->execute(
            $method,
            $arguments,
            static fn($members) => $withScores ? array_map(floatval(...), $members ?: []) : ($members ?: []),
            [],
        );
    }

    protected function blockingPop(string $method, array $keys, int|float $timeout): ?array
    {
        return $this->execute(
            $method,
            [array_values($keys), $timeout],
            fn($item) => $item ? [$this->stripPrefix($item[0]), $item[1]] : null,
            null,
        );
    }

    protected function nullable(array $values): array
    {
        return array_map(static fn($value) => $value === false ? null : $value, $values);
    }

    protected function withoutPrefix(array $keys): array
    {
        return array_map($this->stripPrefix(...), $keys);
    }

    protected function stripPrefix(string $key): string
    {
        $prefix = $this->prefix();

        return $prefix !== '' && str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key;
    }

    /**
     * Arguments of SET after the key and the value.
     */
    protected function setArguments(mixed $options): array
    {
        $arguments = [];

        foreach ($this->parseSetOptions($options) as $name => $value) {
            array_push($arguments, ...(is_string($name) ? [$name, $value] : [$value]));
        }

        return $arguments;
    }

    /**
     * Bring the accepted forms of the SET options to ['NX', 'EX' => 60].
     */
    protected function parseSetOptions(mixed $options): array
    {
        if (is_numeric($options)) {
            $options = ['EX' => $options];
        }

        $parsed = [];
        $waiting = null;

        foreach ((array) $options as $key => $value) {
            if (is_string($key)) {
                $waiting = strtoupper($key);
            }

            if ($waiting === null) {
                $name = strtoupper((string) $value);

                if (in_array($name, ['EX', 'PX', 'EXAT', 'PXAT'], true)) {
                    $waiting = $name;
                    continue;
                }

                $value = true;
            } else {
                $name = $waiting;
                $waiting = null;
            }

            if (in_array($name, ['NX', 'XX', 'KEEPTTL'], true)) {
                if ($value) {
                    $parsed[] = $name;
                }
            } elseif (in_array($name, ['EX', 'PX', 'EXAT', 'PXAT'], true) && is_numeric($value) && $value >= 1) {
                $parsed[$name] = (int) $value;
            } else {
                throw new InvalidArgumentException("Invalid SET option [$name].");
            }
        }

        if ($waiting !== null) {
            throw new InvalidArgumentException("SET option [$waiting] needs a value.");
        }

        return $parsed;
    }

    /**
     * Forward calls to client.
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->command($method, $parameters);
    }
}
