<?php

namespace Ryra\Core\Jwt\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Jwt\Blacklist\BlacklistInterface;
use Ryra\Core\Jwt\Blacklist\BlacklistManager;
use Ryra\Core\Jwt\Exception\JWTException;
use Ryra\Core\Jwt\Token;
use Ryra\Core\Jwt\Tests\Support\FakeContainer;

class BlacklistManagerTest extends TestCase
{
    public function test_extended_driver_is_returned_and_cached(): void
    {
        $manager = new BlacklistManager(new FakeContainer());
        $driver = new MemoryBlacklist();

        $manager->extend('memory', $driver);

        $this->assertSame($driver, $manager->driver('memory'));
        $this->assertSame($driver, $manager->driver('memory'));
    }

    public function test_default_driver_can_be_changed(): void
    {
        $manager = new BlacklistManager(new FakeContainer());
        $driver = new MemoryBlacklist();

        $manager->extend('memory', $driver);
        $manager->setDefaultDriver('memory');

        $this->assertSame($driver, $manager->driver());
        $this->assertSame($driver, $manager->driver(null));
    }

    public function test_extend_overrides_driver(): void
    {
        $manager = new BlacklistManager(new FakeContainer());
        $first = new MemoryBlacklist();
        $second = new MemoryBlacklist();

        $manager->extend('memory', $first);
        $manager->driver('memory');
        $manager->extend('memory', $second);

        $this->assertSame($second, $manager->driver('memory'));
    }

    public function test_unknown_driver_throws(): void
    {
        $this->expectException(JWTException::class);
        $this->expectExceptionMessage('not supported');

        (new BlacklistManager(new FakeContainer()))->driver('memcached');
    }
}

class MemoryBlacklist implements BlacklistInterface
{
    public array $added = [];

    public array $hashed = [];

    public int $flushed = 0;

    public function add(Token $token): void
    {
        $this->added[] = $token->identifiedBy();
    }

    public function has(Token $token): bool
    {
        $this->hashed[] = $token->identifiedBy();

        return false;
    }

    public function flush(): void
    {
        $this->flushed++;
    }
}
