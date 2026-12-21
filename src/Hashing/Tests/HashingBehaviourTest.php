<?php

namespace Ryra\Core\Hashing\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Ryra\Core\App;
use Ryra\Core\Hashing\Facade\Hash;
use Ryra\Core\Hashing\HashManager;
use Ryra\Core\Hashing\HashServiceProvider;
use Ryra\Core\Hashing\Hasher\AbstractHasher;
use Ryra\Core\Hashing\Hasher\Argon2IdHasher;
use Ryra\Core\Hashing\Hasher\ArgonHasher;
use Ryra\Core\Hashing\Hasher\BcryptHasher;

class HashingBehaviourTest extends TestCase
{
    public function test_bcrypt_refuses_what_it_would_cut(): void
    {
        $hasher = new BcryptHasher(4);
        $hash = $hasher->make(str_repeat('a', 72));
        $this->assertTrue($hasher->check(str_repeat('a', 72), $hash));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Bcrypt can only hash values of up to 72 bytes.');
        $hasher->make(str_repeat('a', 72) . 'b');
    }

    public function test_the_limit_counts_bytes_not_characters(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BcryptHasher(4)->make(str_repeat('é', 37));
    }

    public function test_bcrypt_takes_the_php_option_name_too(): void
    {
        $hasher = new BcryptHasher(4);
        $hash = $hasher->make('x', ['cost' => 5]);

        $this->assertSame(['cost' => 5], $hasher->info($hash)['options']);
        $this->assertFalse($hasher->needsRehash($hash, ['cost' => 5]));
        $this->assertTrue($hasher->needsRehash($hash));
        $this->assertSame(6, $hasher->cost(['rounds' => '6', 'cost' => 7]), 'rounds first');
    }

    public function test_argon_options_from_strings(): void
    {
        $hasher = new Argon2IdHasher(1024, 1, 1);
        $hash = $hasher->make('x', ['memory_cost' => '2048', 'time_cost' => '2', 'threads' => '1']);

        $this->assertSame(['memory_cost' => 2048, 'time_cost' => 2, 'threads' => 1], $hasher->info($hash)['options']);
        $this->assertSame('argon2id', $hasher->info($hash)['algoName']);
        $this->assertSame('argon2i', new ArgonHasher(1024, 1, 1)->info(new ArgonHasher(1024, 1, 1)->make('x'))['algoName']);
    }

    public function test_a_hash_of_another_algorithm_still_works_and_asks_for_a_rehash(): void
    {
        $argon = new Argon2IdHasher(1024, 1, 1)->make('secret');
        $bcrypt = new BcryptHasher(4);

        $this->assertTrue($bcrypt->check('secret', $argon));
        $this->assertFalse($bcrypt->check('other', $argon));
        $this->assertTrue($bcrypt->needsRehash($argon));
        $this->assertFalse($bcrypt->check('secret', 'secret'), 'a plain text is no hash');
    }

    public function test_bcrypt_is_the_default_without_config(): void
    {
        $manager = new HashManager(new ArrayConfigRepository([]));

        $this->assertSame('bcrypt', $manager->getDefaultDriver());
        $this->assertInstanceOf(BcryptHasher::class, $manager->driver());
    }

    public function test_every_config_key_of_argon_is_read(): void
    {
        foreach (['argon', 'argon2i'] as $driver) {
            foreach (['argon', 'argon2i'] as $key) {
                $hasher = new HashManager(new ArrayConfigRepository(['hashing' => [$key => ['memory_cost' => 2048, 'time_cost' => 3, 'threads' => 2]]]))->driver($driver);
                $this->assertSame([2048, 3, 2], [$hasher->memoryCost(), $hasher->timeCost(), $hasher->threads()], "$driver from $key");
            }
        }

        foreach (['argon2_id', 'argon2id'] as $key) {
            $hasher = new HashManager(new ArrayConfigRepository(['hashing' => [$key => ['memory_cost' => 4096, 'time_cost' => 2, 'threads' => 3]]]))->driver('argon2id');
            $this->assertSame([4096, 2, 3], [$hasher->memoryCost(), $hasher->timeCost(), $hasher->threads()], $key);
        }
    }

    public function test_argon_defaults_are_the_ones_of_php(): void
    {
        $manager = new HashManager(new ArrayConfigRepository([]));
        $expected = [PASSWORD_ARGON2_DEFAULT_MEMORY_COST, PASSWORD_ARGON2_DEFAULT_TIME_COST, PASSWORD_ARGON2_DEFAULT_THREADS];

        foreach (['argon', 'argon2id'] as $driver) {
            $hasher = $manager->driver($driver);
            $this->assertSame($expected, [$hasher->memoryCost(), $hasher->timeCost(), $hasher->threads()], $driver);
        }
    }

    public function test_the_threads_reach_the_hash(): void
    {
        $hasher = new ArgonHasher(1024, 1, 2);
        $this->assertSame(2, $hasher->info($hasher->make('x'))['options']['threads']);
        $this->assertFalse($hasher->needsRehash($hasher->make('x')));
        $this->assertTrue($hasher->needsRehash($hasher->make('x'), ['threads' => 1]));
    }

    public function test_hashers_cannot_be_made_without_an_algorithm(): void
    {
        $this->assertTrue(new \ReflectionClass(AbstractHasher::class)->isAbstract());
    }

    public function test_service_provider_and_facade(): void
    {
        $instance = new ReflectionProperty(App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);

        try {
            $app = App::getInstance();
            $app->singleton('config', static fn () => new ArrayConfigRepository(['hashing' => ['default' => 'argon2id', 'argon2id' => ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]]]));
            new HashServiceProvider($app)->register();

            $this->assertInstanceOf(HashManager::class, $app->get('hash'));
            $this->assertInstanceOf(Argon2IdHasher::class, $app->get('hash.driver'));
            $this->assertSame($app->get('hash.driver'), $app->get('hash.driver'));

            $hash = Hash::make('secret');
            $this->assertTrue(Hash::check('secret', $hash));
            $this->assertSame('argon2id', Hash::info($hash)['algoName']);
            $this->assertInstanceOf(BcryptHasher::class, Hash::driver('bcrypt'));
            $this->assertInstanceOf(Argon2IdHasher::class, Hash::driver());
        } finally {
            $instance->setValue(null, $previous);
        }
    }
}
