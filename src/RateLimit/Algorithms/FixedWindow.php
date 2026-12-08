<?php

namespace Ryra\Core\RateLimit\Algorithms;

use Ryra\Core\RateLimit\Contracts\AlgorithmInterface;
use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;
use Ryra\Core\RateLimit\RateLimitResult;

/**
 * Fixed Window algorithm.
 *
 * Divide time into fixed windows (eg: 0-59s, 60-119s...).
 * Counter resets to 0 when entering a new window.
 *
 * Pros: Simple, uses least memory.
 * Disadvantage: Double-burst at the window boundary.
 *
 * Used for: Daily/monthly quota, billing limit, internal service throttle.
 */
class FixedWindow implements AlgorithmInterface
{
    public function check(
        RateLimiterDriverInterface $driver,
        string $key,
        int $limit,
        int $windowSeconds,
    ): RateLimitResult {
        $now         = time();
        $windowIndex = (int) floor($now / $windowSeconds);
        $windowKey   = $key . ':fw:' . $windowIndex;
        $windowStart = $windowIndex * $windowSeconds;
        $resetTime   = $windowStart + $windowSeconds;

        $count     = $driver->increment($windowKey, $windowSeconds);
        $allowed   = $count <= $limit;
        $remaining = max(0, $limit - $count);

        return new RateLimitResult(
            allowed: $allowed,
            limit: $limit,
            remaining: $remaining,
            resetTime: $resetTime,
            retryAfter: $allowed ? 0 : max(1, $resetTime - $now),
        );
    }

    public function reset(RateLimiterDriverInterface $driver, string $key): bool
    {
        $windowIndex = (int) floor(time() / 60);
        return $driver->reset($key . ':fw:' . $windowIndex);
    }
}
