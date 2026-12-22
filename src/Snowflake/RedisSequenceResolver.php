<?php

namespace Ryra\Core\Snowflake;

use Ryra\Core\Redis\RedisManager;

/**
 * Counts the ids of each time unit in Redis, so every process and server that shares the
 * Redis database and the datacenter/worker ids gets its own sequence numbers.
 */
class RedisSequenceResolver implements SequenceResolver
{
    private const string LUA = <<<'LUA'
if redis.call('SET', KEYS[1], 0, 'EX', ARGV[1], 'NX') then
    return 0
end
return redis.call('INCR', KEYS[1])
LUA;

    /**
     * @param int $ttl Seconds a counter is kept: a clock going back by less never repeats a number.
     */
    public function __construct(
        private RedisManager $redis,
        private ?string $connection = null,
        private string $prefix = 'snowflake:',
        private int $ttl = 10,
    ) {}

    public function sequence(int $currentTime): int
    {
        return (int) $this->redis->connection($this->connection)->eval(self::LUA, [$this->prefix . $currentTime], [$this->ttl]);
    }
}
