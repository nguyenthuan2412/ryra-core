<?php

namespace Ryra\Core\RateLimit\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;
use Ryra\Core\RateLimit\RateLimiter;
use Swoole\Coroutine;

/**
 * The same behaviour on every driver.
 */
trait RateLimitBehaviour
{
    abstract protected function limitDriver(): RateLimiterDriverInterface;

    /**
     * The driver the coroutines of the concurrency tests share.
     */
    protected function concurrentDriver(): RateLimiterDriverInterface
    {
        return $this->limitDriver();
    }

    /**
     * Run $fn in a coroutine and return its result.
     */
    protected function inCoroutine(callable $fn): mixed
    {
        $result = $error = null;
        Coroutine\run(static function () use ($fn, &$result, &$error) {
            try {
                $result = $fn();
            } catch (\Throwable $e) {
                $error = $e;
            }
        });

        if ($error !== null) {
            throw $error;
        }

        return $result;
    }

    public static function algorithms(): array
    {
        return ['fixed window' => ['fixed_window'], 'sliding window' => ['sliding_window'], 'token bucket' => ['token_bucket']];
    }

    // ==================== Driver ====================

    public function test_increment_counts_and_sets_the_ttl_once(): void
    {
        $driver = $this->limitDriver();

        $this->assertSame(1, $driver->increment('n', 60));
        $this->assertSame(2, $driver->increment('n', 5));
        $this->assertEqualsWithDelta(60, $driver->ttl('n'), 2);
    }

    public function test_data_is_stored_with_its_ttl(): void
    {
        $driver = $this->limitDriver();

        $this->assertNull($driver->getData('d'));
        $this->assertSame(-2, $driver->ttl('d'));
        $this->assertTrue($driver->setData('d', ['tokens' => 1.5, 'list' => [1, 2]], 30));
        $this->assertSame(['tokens' => 1.5, 'list' => [1, 2]], $driver->getData('d'));
        $this->assertEqualsWithDelta(30, $driver->ttl('d'), 2);
        $driver->reset('d');
        $this->assertNull($driver->getData('d'));
        $this->assertSame(-2, $driver->ttl('d'));
    }

    public function test_update_gives_the_current_data_and_stores_the_new_one(): void
    {
        $driver = $this->limitDriver();
        $seen   = [];

        $first = $driver->update('u', 30, function (?array $data) use (&$seen) {
            $seen[] = $data;

            return [['n' => 1], 'first'];
        });
        $second = $driver->update('u', 30, function (?array $data) use (&$seen) {
            $seen[] = $data;

            return [['n' => $data['n'] + 1], 'second'];
        });

        $this->assertSame(['first', 'second'], [$first, $second]);
        $this->assertSame([null, ['n' => 1]], $seen);
        $this->assertSame(['n' => 2], $driver->getData('u'));
        $this->assertEqualsWithDelta(30, $driver->ttl('u'), 2);
    }

    public function test_keys_expire(): void
    {
        $driver = $this->limitDriver();
        $driver->increment('e1', 1);
        $driver->setData('e2', ['a' => 1], 1);
        $driver->update('e3', 1, fn () => [['a' => 1], null]);

        usleep(2_100_000);

        $this->assertSame(1, $driver->increment('e1', 60));
        $this->assertSame(-2, $driver->ttl('e2'));
        $this->assertNull($driver->getData('e2'));
        $this->assertNull($driver->update('e3', 60, fn (?array $data) => [['a' => 2], $data]));
    }

    public function test_concurrent_updates_are_never_lost(): void
    {
        $driver = $this->concurrentDriver();
        $driver->reset('race');

        $this->inCoroutine(function () use ($driver) {
            $wg = new Coroutine\WaitGroup();
            for ($i = 0; $i < 30; $i++) {
                $wg->add();
                Coroutine::create(function () use ($driver, $wg) {
                    $driver->update('race', 60, fn (?array $data) => [['n' => ($data['n'] ?? 0) + 1], null]);
                    $wg->done();
                });
            }
            $wg->wait();
        });

        $this->assertSame(['n' => 30], $driver->getData('race'));
    }

    // ==================== Algorithms ====================

    #[DataProvider('algorithms')]
    public function test_the_limit_is_enforced(string $algorithm): void
    {
        $limiter = new RateLimiter($this->limitDriver());

        $results = array_map(fn () => $limiter->attempt('k', 3, 60, $algorithm), range(1, 4));

        $this->assertSame([true, true, true, false], array_map(fn ($r) => $r->allowed, $results));
        $this->assertSame([2, 1, 0, 0], array_map(fn ($r) => $r->remaining, $results));
        $this->assertSame([0, 0, 0], array_map(fn ($r) => $r->retryAfter, array_slice($results, 0, 3)));
        $this->assertGreaterThanOrEqual(1, $results[3]->retryAfter);
        $this->assertArrayHasKey('Retry-After', $results[3]->headers());
        $this->assertArrayNotHasKey('Retry-After', $results[0]->headers());
        $this->assertSame(3, $results[0]->limit);
    }

    #[DataProvider('algorithms')]
    public function test_keys_are_counted_apart(string $algorithm): void
    {
        $limiter = new RateLimiter($this->limitDriver());

        $limiter->attempt('a', 1, 60, $algorithm);

        $this->assertFalse($limiter->attempt('a', 1, 60, $algorithm)->allowed);
        $this->assertTrue($limiter->attempt('b', 1, 60, $algorithm)->allowed);
    }

    #[DataProvider('algorithms')]
    public function test_peek_does_not_record(string $algorithm): void
    {
        $limiter = new RateLimiter($this->limitDriver());

        $this->assertSame(2, $limiter->remaining('p', 2, 60, $algorithm));
        $this->assertFalse($limiter->tooManyAttempts('p', 2, 60, $algorithm));
        $this->assertTrue($limiter->peek('p', 2, 60, $algorithm)->allowed);

        $limiter->attempt('p', 2, 60, $algorithm);
        $this->assertSame(1, $limiter->remaining('p', 2, 60, $algorithm));
        $limiter->attempt('p', 2, 60, $algorithm);

        $this->assertTrue($limiter->tooManyAttempts('p', 2, 60, $algorithm));
        $this->assertSame(0, $limiter->remaining('p', 2, 60, $algorithm));
        $this->assertFalse($limiter->peek('p', 2, 60, $algorithm)->allowed);
    }

    #[DataProvider('algorithms')]
    public function test_reset_frees_the_key(string $algorithm): void
    {
        $limiter = new RateLimiter($this->limitDriver());

        $limiter->attempt('r', 1, 10, $algorithm);
        $this->assertTrue($limiter->reset('r', $algorithm));

        $this->assertTrue($limiter->attempt('r', 1, 10, $algorithm)->allowed);
    }

    #[DataProvider('algorithms')]
    public function test_the_key_lives_as_long_as_its_window(string $algorithm): void
    {
        $driver  = $this->limitDriver();
        $limiter = new RateLimiter($driver);
        $suffix  = ['fixed_window' => ':fw', 'sliding_window' => ':sw', 'token_bucket' => ':tb'][$algorithm];
        $longest = ['fixed_window' => 60, 'sliding_window' => 61, 'token_bucket' => 61][$algorithm];

        $limiter->attempt('ttl', 6, 60, $algorithm);

        $this->assertGreaterThanOrEqual($longest - 1, $driver->ttl('ttl' . $suffix));
        $this->assertLessThanOrEqual($longest, $driver->ttl('ttl' . $suffix));
    }

    #[DataProvider('algorithms')]
    public function test_concurrent_attempts_never_exceed_the_limit(string $algorithm): void
    {
        $limiter = new RateLimiter($this->concurrentDriver());

        $allowed = $this->inCoroutine(function () use ($limiter, $algorithm) {
            $allowed = 0;
            $wg      = new Coroutine\WaitGroup();
            for ($i = 0; $i < 40; $i++) {
                $wg->add();
                Coroutine::create(function () use ($limiter, $algorithm, &$allowed, $wg) {
                    $allowed += (int) $limiter->attempt('concurrent', 10, 60, $algorithm)->allowed;
                    $wg->done();
                });
            }
            $wg->wait();

            return $allowed;
        });

        $this->assertSame(10, $allowed);
    }

    public function test_fixed_window_starts_again_after_the_window(): void
    {
        $driver  = $this->limitDriver();
        $limiter = new RateLimiter($driver);
        $now     = time();

        $driver->setData('f:fw', ['start' => $now - 30, 'count' => 5], 60);
        $denied = $limiter->attempt('f', 5, 60, 'fixed_window');

        $this->assertFalse($denied->allowed);
        $this->assertSame($now + 30, $denied->resetTime);
        $this->assertEqualsWithDelta(30, $denied->retryAfter, 1);

        $driver->setData('f:fw', ['start' => $now - 60, 'count' => 5], 60);
        $allowed = $limiter->attempt('f', 5, 60, 'fixed_window');

        $this->assertTrue($allowed->allowed);
        $this->assertSame(4, $allowed->remaining);
        $this->assertEqualsWithDelta($now + 60, $allowed->resetTime, 1);
    }

    public function test_sliding_window_drops_requests_that_left_the_window(): void
    {
        $driver  = $this->limitDriver();
        $limiter = new RateLimiter($driver);
        $now     = time();

        $driver->setData('s:sw', ['timestamps' => [$now - 60, $now - 50, $now - 10]], 61);
        $result = $limiter->attempt('s', 3, 60, 'sliding_window');

        $this->assertTrue($result->allowed);
        $this->assertSame(0, $result->remaining);
        $this->assertSame($now + 10, $result->resetTime);
        $this->assertSame(['timestamps' => [$now - 50, $now - 10, $now]], $driver->getData('s:sw'));

        $denied = $limiter->attempt('s', 2, 60, 'sliding_window');
        $this->assertFalse($denied->allowed);
        $this->assertEqualsWithDelta(10, $denied->retryAfter, 1);
        $this->assertSame(['timestamps' => [$now - 50, $now - 10, $now]], $driver->getData('s:sw'));
    }

    public function test_token_bucket_refills_limit_tokens_per_window(): void
    {
        $driver  = $this->limitDriver();
        $limiter = new RateLimiter($driver);

        // 120 per 60s: two tokens per second.
        $driver->setData('t:tb', ['tokens' => 0.0, 'last_refill' => microtime(true) - 2.5], 61);
        $result = $limiter->attempt('t', 120, 60, 'token_bucket');

        $this->assertTrue($result->allowed);
        $this->assertSame(4, $result->remaining);

        $driver->setData('t:tb', ['tokens' => 0.25, 'last_refill' => microtime(true)], 61);
        $denied = $limiter->attempt('t', 120, 60, 'token_bucket');

        $this->assertFalse($denied->allowed);
        $this->assertSame(1, $denied->retryAfter);
        $this->assertEqualsWithDelta(time() + 60, $denied->resetTime, 1);
    }

    public function test_token_bucket_never_moves_the_refill_back(): void
    {
        $driver  = $this->limitDriver();
        $limiter = new RateLimiter($driver);
        $later   = microtime(true) + 5;

        // Another request already refilled at a later clock reading.
        $driver->setData('late:tb', ['tokens' => 0.5, 'last_refill' => $later], 61);
        $this->assertFalse($limiter->attempt('late', 60, 60, 'token_bucket')->allowed);

        $data = $driver->getData('late:tb');
        $this->assertEqualsWithDelta($later, $data['last_refill'], 0.001);
        $this->assertEqualsWithDelta(0.5, $data['tokens'], 0.001);
    }

    public function test_token_bucket_never_holds_more_than_its_capacity(): void
    {
        $driver = $this->limitDriver();
        $driver->setData('cap:tb', ['tokens' => 1.0, 'last_refill' => microtime(true) - 3600], 61);

        $this->assertSame(4, (new RateLimiter($driver))->attempt('cap', 5, 60, 'token_bucket')->remaining);
    }

    public function test_token_bucket_with_its_own_refill_rate_is_kept_until_full(): void
    {
        $driver  = $this->limitDriver();
        $limiter = (new RateLimiter($driver))->tokenBucket(0.5);

        $limiter->attempt('slow', 2, 1, 'token_bucket');
        $limiter->attempt('slow', 2, 1, 'token_bucket');
        $denied = $limiter->attempt('slow', 2, 1, 'token_bucket');

        $this->assertFalse($denied->allowed);
        $this->assertSame(2, $denied->retryAfter);
        // 2 tokens at 0.5/s: full after 4s, so the bucket must outlive the 1s window.
        $this->assertEqualsWithDelta(5, $driver->ttl('slow:tb'), 1);
    }
}
