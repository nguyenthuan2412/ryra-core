<?php

namespace Ryra\Core\Jwt\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Jwt\Blacklist\BlacklistInterface;
use Ryra\Core\Jwt\Blacklist\BlacklistManager;
use Ryra\Core\Jwt\Builder;
use Ryra\Core\Jwt\Config;
use Ryra\Core\Jwt\JWTManager;
use Ryra\Core\Jwt\Token;
use Ryra\Core\Jwt\Tests\Support\FakeContainer;

class JWTManagerTest extends TestCase
{
    private function manager(): JWTManager
    {
        return new JWTManager(new BlacklistManager(new FakeContainer()));
    }

    public function test_builder_returns_builder(): void
    {
        $this->assertInstanceOf(Builder::class, $this->manager()->builder());
    }

    public function test_config_builds_parsable_config(): void
    {
        $manager = $this->manager();
        $token = $manager->builder()
            ->issuedBy('ryra')
            ->signedWith('secret')
            ->toString();

        $parsed = $manager->config('secret')->parse($token);

        $this->assertInstanceOf(Token::class, $parsed);
        $this->assertTrue($parsed->isIssuedBy('ryra'));
    }

    public function test_config_casts_algorithms_and_forwards_options(): void
    {
        $manager = $this->manager();
        $token = $manager->builder()
            ->issuedBy('issuer')
            ->permittedFor('api')
            ->signedWith('secret', 'HS512')
            ->toString();

        $config = $manager->config('secret', 'HS512', 'issuer', 'api', 15);
        $parsed = $config->parse($token);

        $this->assertSame('HS512', $parsed->header('alg'));
        $this->assertTrue($parsed->isIssuedBy('issuer'));
        $this->assertTrue($parsed->isPermittedFor('api'));
    }

    public function test_config_rejects_other_algorithm(): void
    {
        $manager = $this->manager();
        $token = $manager->builder()->signedWith('secret', 'HS256')->toString();

        $this->expectException(\Ryra\Core\Jwt\Exception\InvalidTokenException::class);

        $manager->config('secret', 'HS512')->parse($token);
    }

    public function test_blacklist_proxies_to_manager(): void
    {
        $manager = new JWTManager($blacklist = new BlacklistManager(new FakeContainer()));
        $driver = new NullBlacklist();

        $blacklist->extend('null', $driver);
        $blacklist->setDefaultDriver('null');

        $this->assertSame($driver, $manager->blacklist());
        $this->assertSame($driver, $manager->blacklist('null'));
    }
}

class NullBlacklist implements BlacklistInterface
{
    public function add(Token $token): void
    {
    }

    public function has(Token $token): bool
    {
        return false;
    }

    public function flush(): void
    {
    }
}
