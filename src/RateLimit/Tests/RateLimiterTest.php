<?php

namespace Ryra\Core\RateLimit\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;
use Ryra\Core\RateLimit\Algorithms\TokenBucket;
use Ryra\Core\RateLimit\Contracts\AlgorithmInterface;
use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;
use Ryra\Core\RateLimit\Drivers\DatabaseDriver;
use Ryra\Core\RateLimit\Drivers\FileDriver;
use Ryra\Core\RateLimit\Drivers\MemoryDriver;
use Ryra\Core\RateLimit\Drivers\RedisDriver;
use Ryra\Core\RateLimit\Facade\RateLimit;
use Ryra\Core\RateLimit\Middleware\ThrottleRequests;
use Ryra\Core\RateLimit\RateLimiter;
use Ryra\Core\RateLimit\RateLimitManager;
use Ryra\Core\RateLimit\RateLimitResult;
use Ryra\Core\RateLimit\RateLimitServiceProvider;

class RateLimiterTest extends TestCase
{
    private mixed $previousApp;

    private App $app;

    protected function setUp(): void
    {
        MemoryDriver::flush();

        $instance          = new \ReflectionProperty(App::class, 'instance');
        $this->previousApp = $instance->getValue();
        $instance->setValue(null, null);

        $this->app = App::getInstance();
        $this->config([]);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(App::class, 'instance'))->setValue(null, $this->previousApp);
    }

    private function bind(string $id, mixed $value): void
    {
        unset($this->app[$id]);
        $this->app->singleton($id, static fn () => $value);
    }

    private function config(array $rateLimit): void
    {
        $config = new Repository();
        $config->set('rate_limit', $rateLimit);
        $this->bind('config', $config);
    }

    // ==================== RateLimiter ====================

    public static function invalidLimits(): array
    {
        return [
            'limit 0'     => [0, 60, 'The limit must be at least 1, 0 given.'],
            'negative'    => [-1, 60, 'The limit must be at least 1, -1 given.'],
            'window 0'    => [1, 0, 'The window must be at least 1 second, 0 given.'],
        ];
    }

    #[DataProvider('invalidLimits')]
    public function test_invalid_limits_are_rejected(int $limit, int $window, string $message): void
    {
        $limiter = new RateLimiter(new MemoryDriver());

        foreach (['attempt', 'peek', 'tooManyAttempts', 'remaining'] as $method) {
            try {
                $limiter->{$method}('k', $limit, $window);
                $this->fail("{$method} accepted it.");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function test_an_unknown_algorithm_is_rejected(): void
    {
        $this->expectExceptionMessage('Unknown rate limit algorithm: [leaky]. Available: fixed_window, sliding_window, token_bucket');
        (new RateLimiter(new MemoryDriver()))->attempt('k', 1, 60, 'leaky');
    }

    public function test_the_default_algorithm_is_sliding_window(): void
    {
        $driver = new MemoryDriver();
        (new RateLimiter($driver))->attempt('k', 1, 60);

        $this->assertNotNull($driver->getData('k:sw'));
        $this->assertTrue((new RateLimiter($driver))->reset('k'));
        $this->assertNull($driver->getData('k:sw'));
    }

    public function test_a_custom_algorithm(): void
    {
        $limiter = new RateLimiter(new MemoryDriver());
        $limiter->registerAlgorithm('always', new class implements AlgorithmInterface {
            public function check(RateLimiterDriverInterface $driver, string $key, int $limit, int $windowSeconds): RateLimitResult
            {
                return new RateLimitResult(true, $limit, $limit, 0, 0);
            }

            public function peek(RateLimiterDriverInterface $driver, string $key, int $limit, int $windowSeconds): RateLimitResult
            {
                return new RateLimitResult(false, $limit, 0, 0, 1);
            }

            public function reset(RateLimiterDriverInterface $driver, string $key): bool
            {
                return false;
            }
        });

        $this->assertTrue($limiter->attempt('k', 1, 60, 'always')->allowed);
        $this->assertTrue($limiter->tooManyAttempts('k', 1, 60, 'always'));
        $this->assertFalse($limiter->reset('k', 'always'));
    }

    public function test_with_driver_and_token_bucket_return_copies(): void
    {
        $first   = new MemoryDriver('a:');
        $second  = new MemoryDriver('b:');
        $limiter = new RateLimiter($first);

        $other = $limiter->withDriver($second);
        $other->attempt('k', 1, 60);
        $this->assertNull($first->getData('k:sw'));
        $this->assertNotNull($second->getData('k:sw'));

        $fast = $limiter->tokenBucket(1000.0);
        $fast->attempt('t', 1, 3600, 'token_bucket');
        usleep(5_000);
        $this->assertTrue($fast->attempt('t', 1, 3600, 'token_bucket')->allowed);

        $limiter->attempt('u', 1, 3600, 'token_bucket');
        $this->assertFalse($limiter->attempt('u', 1, 3600, 'token_bucket')->allowed, 'The original keeps its rate.');
    }

    public function test_a_refill_rate_must_be_positive(): void
    {
        $this->expectExceptionMessage('The refill rate must be greater than 0, 0 given.');
        new TokenBucket(0.0);
    }

    public function test_headers(): void
    {
        $this->assertSame(
            ['X-RateLimit-Limit' => '5', 'X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '100', 'Retry-After' => '7'],
            (new RateLimitResult(false, 5, 0, 100, 7))->headers(),
        );
        $this->assertSame(
            ['X-RateLimit-Limit' => '5', 'X-RateLimit-Remaining' => '4', 'X-RateLimit-Reset' => '100'],
            (new RateLimitResult(true, 5, 4, 100, 0))->headers(),
        );
    }

    // ==================== Manager ====================

    private function manager(): RateLimitManager
    {
        return new RateLimitManager($this->app);
    }

    private function driverOf(RateLimiter $limiter): RateLimiterDriverInterface
    {
        return (new \ReflectionProperty(RateLimiter::class, 'driver'))->getValue($limiter);
    }

    public function test_the_manager_builds_each_driver_once(): void
    {
        $this->config(['default' => 'memory', 'prefix' => 'p:', 'stores' => ['file' => ['path' => sys_get_temp_dir() . '/rl-manager']]]);
        $manager = $this->manager();

        $this->assertSame($manager->driver('memory'), $manager->driver());
        $this->assertInstanceOf(MemoryDriver::class, $this->driverOf($manager->driver('memory')));
        $this->assertInstanceOf(FileDriver::class, $this->driverOf($manager->driver('file')));
        $this->assertSame($manager->driver('file'), $manager->driver('file'));

        $manager->attempt('k', 1, 60);
        $this->assertNotNull((new MemoryDriver('p:'))->getData('k:sw'));
    }

    public function test_the_manager_defaults(): void
    {
        (new \ReflectionProperty(App::class, 'basePath'))->setValue($this->app, '/srv/app');
        $this->bind('redis', $this->createStub(\Ryra\Core\Redis\RedisManager::class));
        $manager = $this->manager();

        $redis = $this->driverOf($manager->driver());
        $this->assertInstanceOf(RedisDriver::class, $redis);
        $this->assertSame('cache', (new \ReflectionProperty(RedisDriver::class, 'connection'))->getValue($redis));
        $this->assertSame('rl:', (new \ReflectionProperty(RedisDriver::class, 'prefix'))->getValue($redis));

        $file = $this->driverOf($manager->driver('file'));
        $this->assertSame('/srv/app/storage/rate_limit', (new \ReflectionProperty(FileDriver::class, 'folder'))->getValue($file));
    }

    public function test_the_manager_builds_a_database_driver_by_connection_name(): void
    {
        \Ryra\Core\Database\DB::configure(['rl' => ['driver' => 'sqlite', 'database' => ':memory:']], 'rl');

        try {
            $this->config(['stores' => ['database' => ['connection' => 'rl', 'table' => 'limits']]]);
            $driver = $this->driverOf($this->manager()->driver('database'));

            $this->assertInstanceOf(DatabaseDriver::class, $driver);
            $this->assertSame('rl', (new \ReflectionProperty(DatabaseDriver::class, 'connection'))->getValue($driver));
            $this->assertSame(1, $driver->increment('k', 60));
            $this->assertSame('1', (string) \Ryra\Core\Database\DB::table('limits')->where('key', 'rl:k')->value('value'));
        } finally {
            \Ryra\Core\Database\DB::purge();
            \Ryra\Core\Database\Support\PortableTable::forget();
        }
    }

    public function test_an_unknown_driver_is_rejected(): void
    {
        $this->expectExceptionMessage('Unknown rate limit driver: [mongo]');
        $this->manager()->driver('mongo');
    }

    public function test_service_provider_and_facade(): void
    {
        $this->config(['default' => 'memory']);
        (new RateLimitServiceProvider($this->app))->register();

        $this->assertSame($this->app->get('rate_limit'), $this->app->get(RateLimitManager::class));
        $this->assertTrue(RateLimit::attempt('f', 1, 60)->allowed);
        $this->assertTrue(RateLimit::tooManyAttempts('f', 1, 60));
        $this->assertSame(0, RateLimit::remaining('f', 1, 60));
        $this->assertFalse(RateLimit::peek('f', 1, 60)->allowed);
        $this->assertTrue(RateLimit::reset('f'));
        $this->assertInstanceOf(RateLimiter::class, RateLimit::driver('memory'));
    }

    // ==================== Middleware ====================

    private function request(string $ip = '203.0.113.7'): Request
    {
        $swoole         = new \Swoole\Http\Request();
        $swoole->fd     = 1;
        $swoole->header = [];
        $swoole->server = ['request_method' => 'GET', 'request_uri' => '/', 'remote_addr' => $ip];

        $request = new Request();
        $request->initRequest($swoole);

        return $request;
    }

    private function throttle(Request $request, mixed ...$options): Response
    {
        $this->config(['default' => 'memory']);

        return (new ThrottleRequests($this->manager()))->handle($request, static fn () => new Response('ok'), ...$options);
    }

    public function test_the_middleware_refuses_past_the_limit(): void
    {
        $first  = $this->throttle($this->request(), 2, 60);
        $second = $this->throttle($this->request(), 2, 60);
        $third  = $this->throttle($this->request(), 2, 60);

        $this->assertSame([200, 200, 429], [$first->getStatusCode(), $second->getStatusCode(), $third->getStatusCode()]);
        $this->assertSame(['1', '0'], [$first->headers->get('X-RateLimit-Remaining'), $second->headers->get('X-RateLimit-Remaining')]);
        $this->assertNull($first->headers->get('Retry-After'));
        $this->assertSame('60', $third->headers->get('Retry-After'));
        $this->assertSame(['result' => 'error', 'message' => 'Too many requests. Please slow down.'], json_decode($third->getContent(), true));
    }

    public function test_the_middleware_allows_60_requests_a_minute_by_default(): void
    {
        $response = $this->throttle($this->request());

        $this->assertSame(['60', '59'], [$response->headers->get('X-RateLimit-Limit'), $response->headers->get('X-RateLimit-Remaining')]);
        $this->assertEqualsWithDelta(time() + 60, (int) $response->headers->get('X-RateLimit-Reset'), 1);
    }

    public function test_the_middleware_counts_each_client_and_each_setting_apart(): void
    {
        $this->throttle($this->request('198.51.100.1'), 1, 60);

        $this->assertSame(429, $this->throttle($this->request('198.51.100.1'), 1, 60)->getStatusCode());
        $this->assertSame(200, $this->throttle($this->request('198.51.100.2'), 1, 60)->getStatusCode());
        $this->assertSame(200, $this->throttle($this->request('198.51.100.1'), 1, 3600)->getStatusCode());
        $this->assertSame(200, $this->throttle($this->request('198.51.100.1'), 1, 60, 'memory', 'sliding_window', 'login')->getStatusCode());
        $this->assertSame(200, $this->throttle($this->request('198.51.100.1'), 1, 60, 'default', 'fixed_window')->getStatusCode());
    }

    public function test_the_middleware_by_user(): void
    {
        $id = 42;
        $this->bind('auth', new class ($id) {
            public function __construct(public mixed $id) {}

            public function guard(): object
            {
                return new class ($this->id) {
                    public function __construct(private mixed $id) {}

                    public function id(): mixed
                    {
                        return $this->id;
                    }
                };
            }
        });

        // One user from two addresses shares a counter.
        $this->throttle($this->request('198.51.100.1'), 1, 60, 'default', 'sliding_window', 'user');
        $this->assertSame(429, $this->throttle($this->request('198.51.100.2'), 1, 60, 'default', 'sliding_window', 'user')->getStatusCode());
        $this->assertNotNull((new MemoryDriver())->getData('user:42:1:60:sw'));

        // A guest is counted by address.
        $this->app->get('auth')->id = null;
        $this->assertSame(200, $this->throttle($this->request('198.51.100.3'), 1, 60, 'default', 'sliding_window', 'user')->getStatusCode());
        $this->assertNotNull((new MemoryDriver())->getData('ip:198.51.100.3:1:60:sw'));
    }

    public function test_the_middleware_by_user_without_auth_counts_by_address(): void
    {
        $this->throttle($this->request('198.51.100.9'), 1, 60, 'default', 'sliding_window', 'user');

        $this->assertNotNull((new MemoryDriver())->getData('ip:198.51.100.9:1:60:sw'));
    }
}
