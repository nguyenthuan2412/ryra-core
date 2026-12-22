<?php

namespace Ryra\Core\RateLimit;

/**
 * Immutable result object returned from rate limiter.
 */
readonly class RateLimitResult
{
    public function __construct(
        /** Whether the request is allowed */
        public bool $allowed,

        /** Maximum requests in the window */
        public int $limit,

        /** Remaining requests in current window */
        public int $remaining,

        /** Unix timestamp when the window resets */
        public int $resetTime,

        /** Seconds until retry allowed (0 if allowed) */
        public int $retryAfter,
    ) {}

    /**
     * From the reply of an algorithm script: {allowed (0|1), remaining, resetTime, retryAfter}.
     */
    public static function fromScript(array $reply, int $limit): self
    {
        return new self((bool) $reply[0], $limit, (int) $reply[1], (int) $reply[2], (int) $reply[3]);
    }

    /**
     * Rate limit headers; Retry-After (RFC 9110) only when the request is refused.
     */
    public function headers(): array
    {
        $headers = [
            'X-RateLimit-Limit'     => (string) $this->limit,
            'X-RateLimit-Remaining' => (string) $this->remaining,
            'X-RateLimit-Reset'     => (string) $this->resetTime,
        ];

        if (!$this->allowed) {
            $headers['Retry-After'] = (string) $this->retryAfter;
        }

        return $headers;
    }
}
