<?php

namespace Ryra\Core\Hashing\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Hashing\Hasher\ArgonHasher;

class ArgonHasherTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('PASSWORD_ARGON2I')) {
            $this->markTestSkipped('this PHP build has no Argon2i support');
        }
    }

    private function hasher(int $memory = 8192, int $time = 1, int $threads = 1): ArgonHasher
    {
        return new ArgonHasher($memory, $time, $threads);
    }

    public function test_make_returns_an_argon2i_hash(): void
    {
        $hash = $this->hasher()->make('secret-password');

        $this->assertStringStartsWith('$argon2i$', $hash);
    }

    public function test_check_verifies_correct_password(): void
    {
        $hasher = $this->hasher();
        $hash = $hasher->make('secret-password');

        $this->assertTrue($hasher->check('secret-password', $hash));
        $this->assertFalse($hasher->check('nope', $hash));
        $this->assertFalse($hasher->check('secret-password', ''));
    }

    public function test_make_uses_configured_options(): void
    {
        $hash = $this->hasher()->make('secret-password');
        $options = $this->hasher()->info($hash)['options'];

        $this->assertSame(8192, $options['memory_cost']);
        $this->assertSame(1, $options['time_cost']);
    }

    public function test_needs_rehash_detects_option_change(): void
    {
        $hash = $this->hasher()->make('secret-password');

        $this->assertFalse($this->hasher()->needsRehash($hash));
        $this->assertTrue($this->hasher(16384)->needsRehash($hash));
        $this->assertTrue($this->hasher(8192, 2)->needsRehash($hash));
    }

    public function test_info_reports_argon2i(): void
    {
        $hash = $this->hasher()->make('secret-password');

        $this->assertSame('argon2i', $this->hasher()->info($hash)['algoName']);
    }

    public function test_option_getters_and_setters(): void
    {
        $hasher = $this->hasher(4096, 1, 1);

        $this->assertSame(4096, $hasher->memoryCost());
        $this->assertSame(1, $hasher->timeCost());
        $this->assertSame(1, $hasher->threads());

        $this->assertSame($hasher, $hasher->setMemoryCost(8192));
        $this->assertSame($hasher, $hasher->setTimeCost(2));
        $this->assertSame($hasher, $hasher->setThreads(2));

        $this->assertSame(8192, $hasher->memoryCost());
        $this->assertSame(2, $hasher->timeCost());
        $this->assertSame(2, $hasher->threads());

        $this->assertSame(4096, $hasher->memoryCost(['memory_cost' => 4096]));
        $this->assertSame(1, $hasher->timeCost(['time_cost' => 1]));
        $this->assertSame(1, $hasher->threads(['threads' => 1]));
    }
}
