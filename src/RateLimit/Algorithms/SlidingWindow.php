<?php

namespace Ryra\Core\RateLimit\Algorithms;

use Ryra\Core\RateLimit\Contracts\AlgorithmInterface;
use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;
use Ryra\Core\RateLimit\Contracts\ScriptDriver;
use Ryra\Core\RateLimit\RateLimitResult;

/**
 * Sliding Window Log algorithm.
 *
 * Save timestamp of each request in a sliding time window.
 * Remove older timestamps (now - window) before each check.
 *
 * Pros: Most accurate, no double-burst.
 * Disadvantage: Consumes more memory than Fixed Window (save each timestamp).
 *
 * Used for: Login throttle, public API anti-abuse, anywhere burst blocking is needed.
 */
class SlidingWindow implements AlgorithmInterface
{
    /**
     * evaluate() in Lua. ARGV: ttl, now, limit, window.
     */
    private const string LUA = <<<'LUA'
local now, limit, window = tonumber(ARGV[2]), tonumber(ARGV[3]), tonumber(ARGV[4])
local ok, data = pcall(cjson.decode, redis.call('GET', KEYS[1]) or '')
local timestamps = {}
if ok and type(data) == 'table' and type(data.timestamps) == 'table' then
    for _, t in ipairs(data.timestamps) do
        if t > now - window then
            timestamps[#timestamps + 1] = t
        end
    end
end
local allowed = #timestamps < limit
if allowed then
    timestamps[#timestamps + 1] = now
end
-- A refused request records nothing, so the stored log stays as it is.
if allowed then
    redis.call('SET', KEYS[1], cjson.encode({timestamps = timestamps}), 'EX', ARGV[1])
end
local oldest = now
for _, t in ipairs(timestamps) do
    oldest = math.min(oldest, t)
end
local reset = oldest + window
return {allowed and 1 or 0, math.max(0, limit - #timestamps), reset, allowed and 0 or math.max(1, reset - now)}
LUA;

    public function check(
        RateLimiterDriverInterface $driver,
        string $key,
        int $limit,
        int $windowSeconds,
    ): RateLimitResult {
        // Stored with a 1s buffer so the oldest timestamp outlives its window.
        if ($driver instanceof ScriptDriver) {
            return RateLimitResult::fromScript($driver->script(self::LUA, $key . ':sw', [$windowSeconds + 1, time(), $limit, $windowSeconds]), $limit);
        }

        return $driver->update(
            $key . ':sw',
            $windowSeconds + 1,
            fn (?array $data) => $this->evaluate($data, time(), $limit, $windowSeconds, true),
        );
    }

    public function peek(
        RateLimiterDriverInterface $driver,
        string $key,
        int $limit,
        int $windowSeconds,
    ): RateLimitResult {
        return $this->evaluate($driver->getData($key . ':sw'), time(), $limit, $windowSeconds, false)[1];
    }

    public function reset(RateLimiterDriverInterface $driver, string $key): bool
    {
        return $driver->reset($key . ':sw');
    }

    /**
     * @return array{0: array, 1: RateLimitResult}
     */
    private function evaluate(?array $data, int $now, int $limit, int $windowSeconds, bool $record): array
    {
        $windowStart = $now - $windowSeconds;
        $timestamps  = array_values(array_filter($data['timestamps'] ?? [], fn ($t) => $t > $windowStart));
        $allowed     = count($timestamps) < $limit;

        if ($allowed && $record) {
            $timestamps[] = $now;
        }

        // The window frees a request when its oldest one leaves it.
        $resetTime = ($timestamps === [] ? $now : min($timestamps)) + $windowSeconds;

        return [['timestamps' => $timestamps], new RateLimitResult(
            allowed: $allowed,
            limit: $limit,
            remaining: max(0, $limit - count($timestamps)),
            resetTime: $resetTime,
            retryAfter: $allowed ? 0 : max(1, $resetTime - $now),
        )];
    }
}
