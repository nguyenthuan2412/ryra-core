<?php

namespace Ryra\Core\Auth\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Auth\Contracts\Authenticatable;
use Ryra\Core\Auth\Providers\ModelUserProvider;
use Ryra\Core\Hashing\Hasher\BcryptHasher;

final class RehashUser implements Authenticatable
{
    public function __construct(public ?string $password)
    {
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): mixed
    {
        return 1;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): ?string
    {
        return $this->password;
    }
}

final class RecordingProvider extends ModelUserProvider
{
    /** @var list<array{string, mixed}> */
    public array $updates = [];

    public function updateAuthAttribute(Authenticatable $user, string $key, mixed $value): void
    {
        $this->updates[] = [$key, $value];
    }
}

class RehashPasswordTest extends TestCase
{
    private function provider(int $rounds = 5): RecordingProvider
    {
        return new RecordingProvider(RehashUser::class, new BcryptHasher($rounds));
    }

    public function test_a_hash_with_old_options_is_replaced_at_login(): void
    {
        $user = new RehashUser(password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]));
        $provider = $this->provider();

        $this->assertTrue($provider->validateCredentials($user, ['password' => 'secret']));
        $provider->rehashPasswordIfRequired($user, ['password' => 'secret']);

        $this->assertCount(1, $provider->updates);
        [$key, $hash] = $provider->updates[0];
        $this->assertSame('password', $key);
        $this->assertTrue(password_verify('secret', $hash));
        $this->assertSame(5, password_get_info($hash)['options']['cost']);
    }

    public function test_an_up_to_date_hash_is_kept_unless_forced(): void
    {
        $provider = $this->provider();
        $user = new RehashUser(new BcryptHasher(5)->make('secret'));

        $provider->rehashPasswordIfRequired($user, ['password' => 'secret']);
        $this->assertSame([], $provider->updates);

        $provider->rehashPasswordIfRequired($user, ['password' => 'secret'], force: true);
        $this->assertCount(1, $provider->updates);
    }

    public function test_a_long_password_hashed_before_still_logs_in(): void
    {
        // Made by an older version, which cut the password at 72 bytes.
        $long = str_repeat('p', 80);
        $user = new RehashUser(password_hash($long, PASSWORD_BCRYPT, ['cost' => 4]));
        $provider = $this->provider();

        $this->assertTrue($provider->validateCredentials($user, ['password' => $long]));
        $provider->rehashPasswordIfRequired($user, ['password' => $long]);

        $this->assertSame([], $provider->updates, 'the old hash is kept');
    }

    public function test_nothing_to_rehash_without_password(): void
    {
        $provider = $this->provider();

        foreach ([[new RehashUser('x'), []], [new RehashUser('x'), ['password' => '']], [new RehashUser(null), ['password' => 'x']]] as [$user, $credentials]) {
            $provider->rehashPasswordIfRequired($user, $credentials, force: true);
        }

        $this->assertSame([], $provider->updates);
    }
}
