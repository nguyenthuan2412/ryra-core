<?php

namespace Ryra\Core\Hashing\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Contracts\Config\Repository;
use Ryra\Core\Hashing\HashManager;
use Ryra\Core\Hashing\Hasher\Argon2IdHasher;
use Ryra\Core\Hashing\Hasher\ArgonHasher;
use Ryra\Core\Hashing\Hasher\BcryptHasher;

class HashManagerTest extends TestCase
{
    private function manager(string $default = 'bcrypt', array $hashing = []): HashManager
    {
        return new HashManager(new ArrayConfigRepository([
            'hashing' => array_replace([
                'default'    => $default,
                'bcrypt'     => ['rounds' => 4],
                'argon'      => ['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1],
                'argon2_id'  => ['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1],
            ], $hashing),
        ]));
    }

    public function test_default_driver_comes_from_config(): void
    {
        $this->assertSame('bcrypt', $this->manager()->getDefaultDriver());
        $this->assertSame('argon', $this->manager('argon')->getDefaultDriver());
    }

    public function test_creates_bcrypt_driver_with_configured_rounds(): void
    {
        $hasher = $this->manager()->driver('bcrypt');

        $this->assertInstanceOf(BcryptHasher::class, $hasher);
        $this->assertSame(4, $hasher->cost());
    }

    public function test_creates_argon_driver_with_configured_options(): void
    {
        if (!defined('PASSWORD_ARGON2I')) {
            $this->markTestSkipped('this PHP build has no Argon2i support');
        }

        $hasher = $this->manager()->driver('argon');

        $this->assertInstanceOf(ArgonHasher::class, $hasher);
        $this->assertSame(8192, $hasher->memoryCost());
        $this->assertSame(1, $hasher->timeCost());
        $this->assertSame(1, $hasher->threads());
    }

    public function test_creates_argon2id_driver_from_snake_case_name(): void
    {
        if (!defined('PASSWORD_ARGON2ID')) {
            $this->markTestSkipped('this PHP build has no Argon2id support');
        }

        $this->assertInstanceOf(Argon2IdHasher::class, $this->manager()->driver('argon2_id'));
    }

    public function test_driver_name_is_case_insensitive_for_argon2id(): void
    {
        if (!defined('PASSWORD_ARGON2ID')) {
            $this->markTestSkipped('this PHP build has no Argon2id support');
        }

        $this->assertInstanceOf(Argon2IdHasher::class, $this->manager()->driver('argon2id'));
    }

    public function test_argon2id_reads_camel_case_config_alias(): void
    {
        if (!defined('PASSWORD_ARGON2ID')) {
            $this->markTestSkipped('this PHP build has no Argon2id support');
        }

        $manager = $this->manager('bcrypt', [
            'argon2_id' => null,
            'argon2id'  => ['memory_cost' => 16384, 'time_cost' => 2, 'threads' => 1],
        ]);

        $hasher = $manager->driver('argon2id');

        $this->assertSame(16384, $hasher->memoryCost());
        $this->assertSame(2, $hasher->timeCost());
    }

    public function test_argon2i_driver_alias(): void
    {
        if (!defined('PASSWORD_ARGON2I')) {
            $this->markTestSkipped('this PHP build has no Argon2i support');
        }

        $this->assertInstanceOf(ArgonHasher::class, $this->manager()->driver('argon2i'));
    }

    public function test_missing_config_falls_back_to_php_defaults(): void
    {
        if (!defined('PASSWORD_ARGON2ID')) {
            $this->markTestSkipped('this PHP build has no Argon2id support');
        }

        $hasher = $this->manager('bcrypt', ['argon2_id' => null])->driver('argon2_id');

        $this->assertSame(PASSWORD_ARGON2_DEFAULT_MEMORY_COST, $hasher->memoryCost());
        $this->assertSame(PASSWORD_ARGON2_DEFAULT_TIME_COST, $hasher->timeCost());
        $this->assertSame(PASSWORD_ARGON2_DEFAULT_THREADS, $hasher->threads());
    }

    public function test_missing_bcrypt_rounds_falls_back_to_php_default(): void
    {
        $hasher = $this->manager('bcrypt', ['bcrypt' => null])->driver('bcrypt');

        $this->assertSame(PASSWORD_BCRYPT_DEFAULT_COST, $hasher->cost());
    }

    public function test_unknown_driver_throws(): void
    {
        $this->expectException(\Error::class);

        $this->manager()->driver('md5');
    }

    public function test_calls_proxy_to_default_driver(): void
    {
        $manager = $this->manager();

        $hash = $manager->make('secret-password');

        $this->assertStringStartsWith('$2y$', $hash);
        $this->assertTrue($manager->check('secret-password', $hash));
        $this->assertFalse($manager->check('wrong', $hash));
        $this->assertFalse($manager->needsRehash($hash));
        $this->assertSame('bcrypt', $manager->info($hash)['algoName']);
    }

    public function test_default_driver_is_used_when_none_given(): void
    {
        if (!defined('PASSWORD_ARGON2I')) {
            $this->markTestSkipped('this PHP build has no Argon2i support');
        }

        $this->assertInstanceOf(ArgonHasher::class, $this->manager('argon')->driver());
    }
}

/**
 * Minimal dot-notation config repository for the manager tests.
 */
class ArrayConfigRepository implements Repository
{
    public function __construct(private array $items = []) {}

    public function get(string $name, mixed $default = null): mixed
    {
        $value = $this->items;

        foreach (explode('.', $name) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    public function set(string $name, mixed $config): static
    {
        $this->items[$name] = $config;

        return $this;
    }

    public function setOriginal(string $name, mixed $config): static
    {
        return $this->set($name, $config);
    }

    public function has(string $name): bool
    {
        return $this->get($name) !== null;
    }

    public function copy(string $from, string $to): bool
    {
        $this->set($to, $this->get($from));

        return true;
    }
}
