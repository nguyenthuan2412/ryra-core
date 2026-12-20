<?php

namespace Ryra\Core\Redis\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Ryra\Core\Cache\Drivers\RedisDriver as CacheDriver;
use Ryra\Core\Cache\Marshallers\SerializeMarshaller;
use Ryra\Core\Contracts\Container\Container;
use Ryra\Core\Jwt\Blacklist\BlacklistManager;
use Ryra\Core\Jwt\Blacklist\RedisBlacklist;
use Ryra\Core\Jwt\Token;
use Ryra\Core\RateLimit\Drivers\RedisDriver as RateLimitDriver;
use Ryra\Core\RateLimit\RateLimiter;
use Ryra\Core\Redis\RedisManager;

/**
 * The drivers of the other modules on a real server, with and without a prefix.
 */
class RedisDriversTest extends RedisTestCase
{
    public static function prefixes(): array
    {
        return ['no prefix' => [''], 'prefix' => ['app:']];
    }

    // ==================== Cache ====================

    private function cache(string $prefix, ?string $cachePrefix = 'cache:'): CacheDriver
    {
        return new CacheDriver($this->manager(['prefix' => $prefix]), 'default', new SerializeMarshaller(), $cachePrefix);
    }

    #[DataProvider('prefixes')]
    public function test_cache(string $prefix): void
    {
        $cache = $this->cache($prefix);
        $this->assertTrue($cache->set('a', ['x' => 1], 60));
        $this->assertTrue($cache->set('false', false));
        $this->assertSame(['x' => 1], $cache->get('a'));
        $this->assertFalse($cache->get('false', 'default'));
        $this->assertSame('default', $cache->get('missing', 'default'));
        $this->assertTrue($cache->setMultiple(['b' => 2, 'c' => 3], 60));
        $this->assertSame(['b' => 2, 'missing' => null], [...$cache->getMultiple(['b', 'missing'])]);
        $this->assertTrue($cache->has('a'));
        $this->assertTrue($cache->delete('a'));
        $this->assertFalse($cache->has('a'));
        $this->assertTrue($cache->deleteMultiple(['b', 'c']));
        $this->assertFalse($cache->has('b'));
    }

    #[DataProvider('prefixes')]
    public function test_cache_clear_deletes_only_the_cache(string $prefix): void
    {
        $cache = $this->cache($prefix);
        $other = $this->connect(['prefix' => $prefix]);
        $other->set('session:1', 'stays');

        for ($i = 0; $i < 2500; $i++) {
            $cache->set("k:$i", $i, 60);
        }

        $this->assertTrue($cache->clear());
        $this->assertSame(['session:1'], $other->keys('*'));
    }

    #[DataProvider('prefixes')]
    public function test_cache_flush_by_pattern(string $prefix): void
    {
        $cache = $this->cache($prefix);
        $cache->setMultiple(['user:1' => 1, 'user:2' => 2, 'post:1' => 3]);
        $this->assertTrue($cache->flush('user:*'));
        $this->assertSame(['cache:post:1'], $this->connect(['prefix' => $prefix])->keys('*'));
    }

    public function test_cache_clear_stays_inside_the_redis_prefix(): void
    {
        $this->connect()->set('other-app', '1');
        $cache = $this->cache('app:', null);
        $cache->set('k', 1);
        $cache->clear();
        $this->assertSame(['other-app'], $this->connect()->keys('*'));
    }

    // ==================== Rate limit ====================

    #[DataProvider('prefixes')]
    public function test_rate_limit_driver(string $prefix): void
    {
        $driver = new RateLimitDriver($this->manager(['prefix' => $prefix]), 'default');
        $this->assertSame(1, $driver->increment('ip', 60));
        $this->assertSame(2, $driver->increment('ip', 60));
        $this->assertEqualsWithDelta(60, $driver->ttl('ip'), 2);
        $this->assertNull($driver->getData('data'));
        $this->assertTrue($driver->setData('data', ['tokens' => 3], 60));
        $this->assertSame(['tokens' => 3], $driver->getData('data'));
        $this->assertTrue($driver->reset('ip'));
        $this->assertFalse($driver->reset('ip'));
    }

    public static function algorithms(): array
    {
        return [['fixed_window'], ['sliding_window'], ['token_bucket']];
    }

    #[DataProvider('algorithms')]
    public function test_rate_limiter(string $algorithm): void
    {
        $limiter = new RateLimiter(new RateLimitDriver($this->manager(), 'default'));
        $allowed = [];

        for ($i = 0; $i < 4; $i++) {
            $allowed[] = $limiter->attempt('ip', 3, 60, $algorithm)->allowed;
        }

        $this->assertSame([true, true, true, false], $allowed);
    }

    // ==================== JWT blacklist ====================

    private function token(string $id): Token
    {
        $token = $this->createStub(Token::class);
        $token->method('identifiedBy')->willReturn($id);
        $token->method('expiresAt')->willReturn(time() + 60);

        return $token;
    }

    #[DataProvider('prefixes')]
    public function test_jwt_blacklist(string $prefix): void
    {
        $redis = $this->connect(['prefix' => $prefix]);
        $redis->set('other', 'stays');
        $blacklist = new RedisBlacklist($redis);
        $blacklist->flush();

        for ($i = 0; $i < 250; $i++) {
            $blacklist->add($this->token("t$i"));
        }

        $this->assertTrue($blacklist->has($this->token('t1')));
        $this->assertFalse($blacklist->has($this->token('unknown')));
        $this->assertEqualsWithDelta(60, $redis->ttl('jwt:blacklist:t1'), 2);

        $blacklist->flush();
        $this->assertFalse($blacklist->has($this->token('t1')));
        $this->assertSame(['other'], $redis->keys('*'));
    }

    public function test_the_shared_jwt_blacklist_takes_the_connection_of_each_coroutine(): void
    {
        $redis = $this->manager(['pool_options' => [
            'min_connections' => 1, 'max_connections' => 2, 'wait_timeout' => 1, 'heartbeat' => 0,
        ]]);
        $container = $this->createStub(Container::class);
        $container->method('get')->willReturn($redis);
        $blacklist = (new BlacklistManager($container))->driver('redis');
        $token = $this->token('t');

        $used = $this->coroutines(...array_fill(0, 2, function () use ($redis, $blacklist, $token) {
            $blacklist->add($token);

            return [$blacklist->has($token), count($this->borrowed($redis))];
        }));

        $this->assertSame([[true, 1], [true, 1]], $used);
        $this->assertSame([], $this->borrowed($redis));
    }

    private function borrowed(RedisManager $redis): array
    {
        return (new \ReflectionProperty($redis, 'pooled'))->getValue($redis);
    }
}
