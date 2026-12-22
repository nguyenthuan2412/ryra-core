<?php

namespace Ryra\Core\RateLimit\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;
use Ryra\Core\RateLimit\Drivers\MemoryDriver;

class MemoryDriverTest extends TestCase
{
    use RateLimitBehaviour;

    protected function setUp(): void
    {
        MemoryDriver::flush();
    }

    protected function limitDriver(): RateLimiterDriverInterface
    {
        return new MemoryDriver();
    }

    public function test_prefixes_keep_drivers_apart(): void
    {
        (new MemoryDriver('a:'))->increment('k', 60);

        $this->assertSame(1, (new MemoryDriver('b:'))->increment('k', 60));
        $this->assertSame(2, (new MemoryDriver('a:'))->increment('k', 60));
    }

    public function test_expired_keys_that_are_never_read_again_are_removed(): void
    {
        $driver = new MemoryDriver();
        $store  = new \ReflectionProperty(MemoryDriver::class, 'store');
        $writes = new \ReflectionProperty(MemoryDriver::class, 'writes');
        $writes->setValue(null, 0);

        for ($i = 0; $i < 10; $i++) {
            $driver->setData("old{$i}", ['a' => 1], -1);
        }
        for ($i = 0; $i < 989; $i++) {
            $driver->increment("ip{$i}", 60);
        }
        $this->assertCount(999, $store->getValue());

        // The 1000th write sweeps the expired keys.
        $driver->increment('last', 60);
        $this->assertCount(990, $store->getValue());
    }

    public function test_flush_forgets_everything(): void
    {
        $driver = new MemoryDriver();
        $driver->increment('k', 60);
        MemoryDriver::flush();

        $this->assertSame(-2, $driver->ttl('k'));
    }
}
