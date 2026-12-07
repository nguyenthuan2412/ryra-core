<?php

namespace Ryra\Core\Hashing\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Hashing\Hasher\Argon2IdHasher;

class Argon2IdHasherTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('PASSWORD_ARGON2ID')) {
            $this->markTestSkipped('this PHP build has no Argon2id support');
        }
    }

    private function hasher(int $memory = 8192, int $time = 1, int $threads = 1): Argon2IdHasher
    {
        return new Argon2IdHasher($memory, $time, $threads);
    }

    public function test_make_returns_an_argon2id_hash(): void
    {
        $hash = $this->hasher()->make('secret-password');

        $this->assertStringStartsWith('$argon2id$', $hash);
    }

    public function test_check_verifies_correct_password(): void
    {
        $hasher = $this->hasher();
        $hash = $hasher->make('secret-password');

        $this->assertTrue($hasher->check('secret-password', $hash));
        $this->assertFalse($hasher->check('wrong', $hash));
    }

    public function test_info_reports_argon2id(): void
    {
        $hash = $this->hasher()->make('secret-password');

        $this->assertSame('argon2id', $this->hasher()->info($hash)['algoName']);
    }

    public function test_needs_rehash_detects_option_change(): void
    {
        $hash = $this->hasher()->make('secret-password');

        $this->assertFalse($this->hasher()->needsRehash($hash));
        $this->assertTrue($this->hasher(16384)->needsRehash($hash));
    }

    public function test_inherits_argon_option_accessors(): void
    {
        $hasher = $this->hasher(4096, 1, 1);

        $this->assertSame(4096, $hasher->memoryCost());
        $this->assertSame(1, $hasher->timeCost());
        $this->assertSame(1, $hasher->threads());

        $hasher->setMemoryCost(8192)->setTimeCost(2)->setThreads(2);

        $this->assertSame(8192, $hasher->memoryCost());
        $this->assertSame(2, $hasher->timeCost());
        $this->assertSame(2, $hasher->threads());
    }
}
