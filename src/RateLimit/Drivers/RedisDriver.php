<?php

namespace Ryra\Core\RateLimit\Drivers;

use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;
use Ryra\Core\RateLimit\Contracts\ScriptDriver;
use Ryra\Core\Redis\RedisManager;

/**
 * Redis driver — production-ready, atomic via Lua scripts.
 * Best for: distributed systems, high traffic.
 */
class RedisDriver implements RateLimiterDriverInterface, ScriptDriver
{
    /**
     * Lua: atomic INCR + EXPIRE on first write.
     * Returns new counter value.
     */
    private const LUA_INCREMENT = <<<'LUA'
local current = redis.call('INCR', KEYS[1])
if current == 1 then
    redis.call('EXPIRE', KEYS[1], tonumber(ARGV[1]))
end
return current
LUA;

    /**
     * Lua: store ARGV[2] for ARGV[3] seconds only if the key still holds ARGV[1] ('' = missing).
     */
    private const LUA_COMPARE_AND_SET = <<<'LUA'
local current = redis.call('GET', KEYS[1])
if (current or '') ~= ARGV[1] then
    return 0
end
redis.call('SET', KEYS[1], ARGV[2], 'EX', tonumber(ARGV[3]))
return 1
LUA;

    /** Compare-and-set attempts before giving up, when other requests keep changing the key. */
    private const int MAX_ATTEMPTS = 100;

    public function __construct(
        private RedisManager $redis,
        private string $connection = 'cache',
        private string $prefix = 'rl:',
    ) {}

    private function conn(): object
    {
        return $this->redis->connection($this->connection);
    }

    private function key(string $key): string
    {
        return $this->prefix . $key;
    }

    /**
     * {@inheritdoc}
     * Uses Lua script for atomic INCR + EXPIRE.
     */
    public function increment(string $key, int $ttl): int
    {
        return (int) $this->conn()->eval(
            self::LUA_INCREMENT,
            [$this->key($key)],
            [$ttl],
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getData(string $key): ?array
    {
        $value = $this->conn()->get($this->key($key));

        if ($value === false || $value === null) {
            return null;
        }

        return json_decode($value, true);
    }

    /**
     * {@inheritdoc}
     */
    public function setData(string $key, array $data, int $ttl): bool
    {
        return (bool) $this->conn()->setex(
            $this->key($key),
            $ttl,
            json_encode($data),
        );
    }

    /**
     * {@inheritdoc}
     */
    public function script(string $lua, string $key, array $args): array
    {
        return (array) $this->conn()->eval($lua, [$this->key($key)], $args);
    }

    /**
     * {@inheritdoc}
     * Optimistic: computed from the value read, stored only if nobody changed it meanwhile.
     * The built-in algorithms use script() instead: many requests on one key would keep
     * invalidating each other here.
     */
    public function update(string $key, int $ttl, callable $callback): mixed
    {
        $fullKey = $this->key($key);

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $current = $this->conn()->get($fullKey);
            $current = is_string($current) ? $current : '';
            $data    = json_decode($current, true);

            [$data, $result] = $callback(is_array($data) ? $data : null);

            if ($this->conn()->eval(self::LUA_COMPARE_AND_SET, [$fullKey], [$current, json_encode($data), $ttl])) {
                return $result;
            }
        }

        throw new \RuntimeException('Unable to update the rate limit data for ['.$fullKey.'].');
    }

    /**
     * {@inheritdoc}
     */
    public function reset(string $key): bool
    {
        return (bool) $this->conn()->del($this->key($key));
    }

    /**
     * {@inheritdoc}
     */
    public function ttl(string $key): int
    {
        return (int) $this->conn()->ttl($this->key($key));
    }
}
