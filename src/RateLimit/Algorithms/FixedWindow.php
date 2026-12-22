<?php

namespace Ryra\Core\RateLimit\Algorithms;

use Ryra\Core\RateLimit\Contracts\AlgorithmInterface;
use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;
use Ryra\Core\RateLimit\Contracts\ScriptDriver;
use Ryra\Core\RateLimit\RateLimitResult;

/**
 * Fixed Window algorithm.
 *
 * A window starts with the first request of a key and lasts $windowSeconds; the counter
 * starts again from 0 with the next window.
 *
 * Pros: Simple, uses least memory.
 * Disadvantage: Double-burst at the window boundary.
 *
 * Used for: Daily/monthly quota, billing limit, internal service throttle.
 */
class FixedWindow implements AlgorithmInterface
{
    /**
     * evaluate() in Lua. ARGV: ttl, now, limit, window.
     */
    private const string LUA = <<<'LUA'
local now, limit, window = tonumber(ARGV[2]), tonumber(ARGV[3]), tonumber(ARGV[4])
local ok, data = pcall(cjson.decode, redis.call('GET', KEYS[1]) or '')
if not ok or type(data) ~= 'table' or type(data.start) ~= 'number' or data.start + window <= now then
    data = {start = now, count = 0}
end
local allowed = data.count < limit
if allowed then
    data.count = data.count + 1
end
redis.call('SET', KEYS[1], cjson.encode(data), 'EX', ARGV[1])
local reset = data.start + window
return {allowed and 1 or 0, math.max(0, limit - data.count), reset, allowed and 0 or math.max(1, reset - now)}
LUA;

    public function check(
        RateLimiterDriverInterface $driver,
        string $key,
        int $limit,
        int $windowSeconds,
    ): RateLimitResult {
        if ($driver instanceof ScriptDriver) {
            return RateLimitResult::fromScript($driver->script(self::LUA, $key . ':fw', [$windowSeconds, time(), $limit, $windowSeconds]), $limit);
        }

        return $driver->update(
            $key . ':fw',
            $windowSeconds,
            fn (?array $data) => $this->evaluate($data, time(), $limit, $windowSeconds, true),
        );
    }

    public function peek(
        RateLimiterDriverInterface $driver,
        string $key,
        int $limit,
        int $windowSeconds,
    ): RateLimitResult {
        return $this->evaluate($driver->getData($key . ':fw'), time(), $limit, $windowSeconds, false)[1];
    }

    public function reset(RateLimiterDriverInterface $driver, string $key): bool
    {
        return $driver->reset($key . ':fw');
    }

    /**
     * @return array{0: array, 1: RateLimitResult}
     */
    private function evaluate(?array $data, int $now, int $limit, int $windowSeconds, bool $record): array
    {
        if ($data === null || $data['start'] + $windowSeconds <= $now) {
            $data = ['start' => $now, 'count' => 0];
        }

        $allowed = $data['count'] < $limit;

        if ($allowed && $record) {
            $data['count']++;
        }

        $resetTime = $data['start'] + $windowSeconds;

        return [$data, new RateLimitResult(
            allowed: $allowed,
            limit: $limit,
            remaining: max(0, $limit - $data['count']),
            resetTime: $resetTime,
            retryAfter: $allowed ? 0 : max(1, $resetTime - $now),
        )];
    }
}
