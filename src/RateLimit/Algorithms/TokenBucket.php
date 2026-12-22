<?php

namespace Ryra\Core\RateLimit\Algorithms;

use Ryra\Core\RateLimit\Contracts\AlgorithmInterface;
use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;
use Ryra\Core\RateLimit\Contracts\ScriptDriver;
use Ryra\Core\RateLimit\RateLimitResult;

/**
 * Token Bucket algorithm.
 *
 * Bucket has capacity token. Tokens are refilled continuously according to refillRate.
 * Each request consumes 1 token. Allow burst up to capacity.
 *
 * Pros: Most popular, natural burst control (no hard cutting).
 * Disadvantage: More complex logic, need to save state {tokens, last_refill}.
 *
 * Used for: API gateway, anywhere that needs to allow short bursts but limit overall rate.
 */
class TokenBucket implements AlgorithmInterface
{
    /**
     * evaluate() in Lua. ARGV: ttl, now, limit, rate.
     */
    private const string LUA = <<<'LUA'
local now, limit, rate = tonumber(ARGV[2]), tonumber(ARGV[3]), tonumber(ARGV[4])
local ok, data = pcall(cjson.decode, redis.call('GET', KEYS[1]) or '')
local tokens = limit
if ok and type(data) == 'table' and type(data.tokens) == 'number' and type(data.last_refill) == 'number' then
    -- A request that read the clock earlier, or on a server that is behind, must not move the refill back.
    now = math.max(now, data.last_refill)
    tokens = math.min(limit, data.tokens + (now - data.last_refill) * rate)
end
local allowed = tokens >= 1
if allowed then
    tokens = tokens - 1
end
-- Not cjson.encode: it keeps 14 digits, which rounds the timestamp and hands out extra tokens over time.
redis.call('SET', KEYS[1], string.format('{"tokens":%.17g,"last_refill":%.6f}', tokens, now), 'EX', ARGV[1])
return {allowed and 1 or 0, math.floor(tokens), math.ceil(now + (limit - tokens) / rate), allowed and 0 or math.ceil((1 - tokens) / rate)}
LUA;

    /**
     * @param float|null $refillRate Tokens added per second (0.5 = 1 token every 2s).
     *                               Null: $limit tokens per window, so the bucket fills in one window.
     */
    public function __construct(private ?float $refillRate = null)
    {
        if ($refillRate !== null && $refillRate <= 0) {
            throw new \InvalidArgumentException("The refill rate must be greater than 0, {$refillRate} given.");
        }
    }

    public function check(
        RateLimiterDriverInterface $driver,
        string $key,
        int $limit,
        int $windowSeconds,
    ): RateLimitResult {
        $rate = $this->rate($limit, $windowSeconds);
        // Kept until the bucket would be full again: after that, a missing bucket means the same.
        $ttl = (int) ceil($limit / $rate) + 1;

        if ($driver instanceof ScriptDriver) {
            // A float as a string keeps its microseconds (the default precision cuts them).
            $now = sprintf('%.6F', microtime(true));

            return RateLimitResult::fromScript($driver->script(self::LUA, $key . ':tb', [$ttl, $now, $limit, sprintf('%.12F', $rate)]), $limit);
        }

        return $driver->update(
            $key . ':tb',
            $ttl,
            fn (?array $data) => $this->evaluate($data, microtime(true), $limit, $rate, true),
        );
    }

    public function peek(
        RateLimiterDriverInterface $driver,
        string $key,
        int $limit,
        int $windowSeconds,
    ): RateLimitResult {
        $rate = $this->rate($limit, $windowSeconds);

        return $this->evaluate($driver->getData($key . ':tb'), microtime(true), $limit, $rate, false)[1];
    }

    public function reset(RateLimiterDriverInterface $driver, string $key): bool
    {
        return $driver->reset($key . ':tb');
    }

    private function rate(int $limit, int $windowSeconds): float
    {
        return $this->refillRate ?? $limit / $windowSeconds;
    }

    /**
     * @return array{0: array, 1: RateLimitResult}
     */
    private function evaluate(?array $data, float $now, int $limit, float $rate, bool $record): array
    {
        // A request that read the clock earlier, or on a server that is behind, must not move the refill back.
        if ($data !== null) {
            $now = max($now, (float) $data['last_refill']);
        }

        $tokens = $data === null
            ? (float) $limit
            : min((float) $limit, $data['tokens'] + ($now - $data['last_refill']) * $rate);

        $allowed = $tokens >= 1.0;

        if ($allowed && $record) {
            $tokens -= 1.0;
        }

        return [['tokens' => $tokens, 'last_refill' => $now], new RateLimitResult(
            allowed: $allowed,
            limit: $limit,
            remaining: (int) floor($tokens),
            // When the bucket is full again.
            resetTime: (int) ceil($now + ($limit - $tokens) / $rate),
            retryAfter: $allowed ? 0 : (int) ceil((1.0 - $tokens) / $rate),
        )];
    }
}
