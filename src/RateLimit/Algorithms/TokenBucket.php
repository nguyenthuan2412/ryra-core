<?php

namespace Ryra\Core\RateLimit\Algorithms;

use Ryra\Core\RateLimit\Contracts\AlgorithmInterface;
use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;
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
 *
 * @param float $refillRate tokens loaded per second (eg: 1.0 = 1 token/s, 0.5 = 1 token/2s)
 */
class TokenBucket implements AlgorithmInterface
{
    public function __construct(private float $refillRate = 1.0) {}

    public function check(
        RateLimiterDriverInterface $driver,
        string $key,
        int $limit,       // bucket capacity
        int $windowSeconds, // used as TTL storage
    ): RateLimitResult {
        $now        = microtime(true);
        $storageKey = $key . ':tb';

        $data = $driver->getData($storageKey);

        if ($data === null) {
            // First request: full bucket minus 1
            $tokens     = (float) ($limit - 1);
            $lastRefill = $now;
        } else {
            $elapsed  = $now - (float) ($data['last_refill'] ?? $now);
            $refilled = $elapsed * $this->refillRate;
            $tokens   = min((float) $limit, (float) ($data['tokens'] ?? $limit) + $refilled);

            if ($tokens < 1.0) {
                // Not enough tokens — denied
                $tokensNeeded = 1.0 - $tokens;
                $retryAfter   = (int) ceil($tokensNeeded / $this->refillRate);

                $driver->setData($storageKey, [
                    'tokens'      => $tokens,
                    'last_refill' => $now,
                ], $windowSeconds);

                return new RateLimitResult(
                    allowed: false,
                    limit: $limit,
                    remaining: 0,
                    resetTime: (int) ($now + $retryAfter),
                    retryAfter: $retryAfter,
                );
            }

            $tokens     -= 1.0;
            $lastRefill  = $now;
        }

        $driver->setData($storageKey, [
            'tokens'      => $tokens,
            'last_refill' => $lastRefill,
        ], $windowSeconds);

        $remaining     = (int) floor($tokens);
        $timeToFull    = ($limit - $tokens) / $this->refillRate;

        return new RateLimitResult(
            allowed: true,
            limit: $limit,
            remaining: $remaining,
            resetTime: (int) ($now + $timeToFull),
            retryAfter: 0,
        );
    }

    public function reset(RateLimiterDriverInterface $driver, string $key): bool
    {
        return $driver->reset($key . ':tb');
    }
}
