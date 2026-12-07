<?php

namespace Ryra\Core\Hashing\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Hashing\Hasher\BcryptHasher;

class BcryptHasherTest extends TestCase
{
    private function hasher(int $rounds = 4): BcryptHasher
    {
        return new BcryptHasher($rounds);
    }

    public function test_make_returns_a_bcrypt_hash(): void
    {
        $hash = $this->hasher()->make('secret-password');

        $this->assertStringStartsWith('$2y$', $hash);
        $this->assertSame(60, strlen($hash));
    }

    public function test_make_uses_configured_rounds(): void
    {
        $hash = $this->hasher(4)->make('secret-password');

        $this->assertSame(['cost' => 4], $this->hasher()->info($hash)['options']);
    }

    public function test_check_verifies_correct_password(): void
    {
        $hasher = $this->hasher();
        $hash = $hasher->make('secret-password');

        $this->assertTrue($hasher->check('secret-password', $hash));
        $this->assertFalse($hasher->check('wrong-password', $hash));
        $this->assertFalse($hasher->check('secret-password', ''));
    }

    public function test_info_reports_bcrypt_algorithm(): void
    {
        $hash = $this->hasher()->make('secret-password');
        $info = $this->hasher()->info($hash);

        $this->assertSame('bcrypt', $info['algoName']);
        $this->assertNotSame(0, $info['algo']);
    }

    public function test_needs_rehash_detects_cost_change(): void
    {
        $hash = $this->hasher(4)->make('secret-password');

        $this->assertFalse($this->hasher(4)->needsRehash($hash));
        $this->assertTrue($this->hasher(5)->needsRehash($hash));
    }

    public function test_options_override_rounds(): void
    {
        $hasher = $this->hasher(4);

        $this->assertSame(6, $hasher->cost(['rounds' => 6]));
        $this->assertSame(4, $hasher->cost());

        $hash = $hasher->make('secret-password', ['rounds' => 6]);

        $this->assertSame(['cost' => 6], $hasher->info($hash)['options']);
    }

    public function test_set_rounds_is_fluent(): void
    {
        $hasher = $this->hasher(4);

        $this->assertSame($hasher, $hasher->setRounds(5));
        $this->assertSame(5, $hasher->cost());
    }
}
