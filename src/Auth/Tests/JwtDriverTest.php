<?php

namespace Ryra\Core\Auth\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Auth\Contracts\Authenticatable;
use Ryra\Core\Auth\Contracts\JwtSubject;
use Ryra\Core\Auth\Contracts\UserProvider;
use Ryra\Core\Auth\Drivers\JwtDriver;
use Ryra\Core\Auth\Exception\AuthenticationException;
use Ryra\Core\Auth\Exception\InvalidGuardException;
use Ryra\Core\Http\Request;
use Ryra\Core\Jwt\Blacklist\BlacklistInterface;
use Ryra\Core\Jwt\Blacklist\BlacklistManager;
use Ryra\Core\Jwt\JWTManager;
use Ryra\Core\Jwt\Tests\Support\FakeContainer;
use Ryra\Core\Jwt\Token;

class JwtDriverTest extends TestCase
{
    private const string KEY = 'a-secret-that-is-long-enough-for-hs256';

    private mixed $previousApp;

    private App $app;

    private JWTManager $jwt;

    private BlacklistInterface $blacklist;

    /** @var array<int, Authenticatable> */
    private array $users = [];

    protected function setUp(): void
    {
        $instance          = new \ReflectionProperty(App::class, 'instance');
        $this->previousApp = $instance->getValue();
        $instance->setValue(null, null);
        $this->app = App::getInstance();

        $this->blacklist = new class implements BlacklistInterface {
            /** @var array<string, true> */
            public array $revoked = [];

            public function add(Token $token): void
            {
                $this->revoked[$token->identifiedBy()] = true;
            }

            public function has(Token $token): bool
            {
                return isset($this->revoked[$token->identifiedBy()]);
            }

            public function flush(): void
            {
                $this->revoked = [];
            }
        };
        $manager = new BlacklistManager(new FakeContainer());
        $manager->extend('memory', $this->blacklist);
        $this->jwt = new JWTManager($manager);

        $this->users = [1 => $this->user(1, 'an@example.com', 'secret'), 2 => $this->user(2, 'binh@example.com', 'other')];
        $this->request();
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(App::class, 'instance'))->setValue(null, $this->previousApp);
    }

    private function user(int $id, string $email, string $password, array $claims = []): Authenticatable
    {
        return new class ($id, $email, $password, $claims) implements Authenticatable, JwtSubject {
            public function __construct(public int $id, public string $email, public string $password, public array $claims) {}

            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): mixed
            {
                return $this->id;
            }

            public function getAuthPasswordName(): string
            {
                return 'password';
            }

            public function getAuthPassword(): ?string
            {
                return $this->password;
            }

            public function getJwtIdentifier(): string|int
            {
                return $this->id;
            }

            public function getJwtCustomClaims(): array
            {
                return $this->claims;
            }
        };
    }

    private function plainUser(int $id): Authenticatable
    {
        return new class ($id) implements Authenticatable {
            public function __construct(private int $id) {}

            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): mixed
            {
                return $this->id;
            }

            public function getAuthPasswordName(): string
            {
                return 'password';
            }

            public function getAuthPassword(): ?string
            {
                return null;
            }
        };
    }

    private function provider(): UserProvider
    {
        $users = &$this->users;

        return new class ($users) implements UserProvider {
            public array $rehashed = [];

            public function __construct(private array &$users) {}

            public function retrieveById(mixed $identifier): ?Authenticatable
            {
                return $this->users[(int) $identifier] ?? null;
            }

            public function retrieveByCredentials(array $credentials): ?Authenticatable
            {
                foreach ($this->users as $user) {
                    if (($user->email ?? null) === ($credentials['email'] ?? null)) {
                        return $user;
                    }
                }

                return null;
            }

            public function validateCredentials(Authenticatable $user, array $credentials): bool
            {
                return $user->getAuthPassword() === ($credentials['password'] ?? null);
            }

            public function rehashPasswordIfRequired(Authenticatable $user, array $credentials, bool $force = false): void
            {
                $this->rehashed[] = $user->getAuthIdentifier();
            }

            public function updateAuthAttribute(Authenticatable $user, string $key, mixed $value): void {}
        };
    }

    private function guard(array $config = [], string $name = 'api'): JwtDriver
    {
        return new JwtDriver($name, $this->provider(), $config + ['key' => self::KEY], $this->jwt);
    }

    /**
     * The request of the current coroutine, as the guard reads it.
     */
    private function request(array $headers = [], array $query = [], array $cookies = []): void
    {
        $swoole         = new \Swoole\Http\Request();
        $swoole->fd     = 1;
        $swoole->header = array_change_key_case($headers);
        $swoole->get    = $query;
        $swoole->cookie = $cookies;
        $swoole->server = ['request_method' => 'GET', 'request_uri' => '/', 'remote_addr' => '127.0.0.1'];

        $request = new Request();
        $request->initRequest($swoole);

        unset($this->app['request']);
        $this->app->singleton('request', static fn () => $request);
    }

    private function bearer(string $token): void
    {
        $this->request(['Authorization' => "Bearer $token"]);
    }

    private function decode(string $token): array
    {
        return json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
    }

    // ==================== Issuing ====================

    public function test_attempt_issues_a_token_for_the_right_password(): void
    {
        $guard = $this->guard(['ttl' => 600]);

        $token = $guard->attempt(['email' => 'an@example.com', 'password' => 'secret']);

        $claims = $this->decode($token);
        $this->assertSame('1', $claims['sub']);
        $this->assertSame(32, strlen($claims['jti']));
        $this->assertEqualsWithDelta(time(), $claims['iat'], 1);
        $this->assertSame($claims['iat'] + 600, $claims['exp']);
        $this->assertSame(1, $guard->user()->getAuthIdentifier());
    }

    public function test_attempt_refuses_wrong_or_missing_credentials(): void
    {
        $guard = $this->guard();

        $this->assertNull($guard->attempt(['email' => 'an@example.com', 'password' => 'wrong']));
        $this->assertNull($guard->attempt(['email' => 'nobody@example.com', 'password' => 'secret']));
        $this->assertNull($guard->attempt([]));
        $this->assertNull($guard->user());
    }

    public function test_every_token_has_its_own_id(): void
    {
        $guard = $this->guard();

        $this->assertNotSame($this->decode($guard->login($this->users[1]))['jti'], $this->decode($guard->login($this->users[1]))['jti']);
    }

    public function test_login_using_id(): void
    {
        $guard = $this->guard();

        $claims = $this->decode($guard->loginUsingId(2));
        $this->assertSame('2', $claims['sub']);
        $this->assertSame($claims['iat'] + 3600, $claims['exp']);
        $this->assertNull($guard->loginUsingId(99));
    }

    public function test_the_token_carries_the_subject_claims_the_guard_claims_issuer_and_audience(): void
    {
        $this->users[1] = $this->user(1, 'an@example.com', 'secret', ['role' => 'admin', 'tenant' => 7, 'dropped' => null]);
        $guard = $this->guard(['claims' => ['scope' => 'admin-api'], 'issuer' => 'https://id.example.com', 'audience' => ['api', 'web']]);

        $claims = $this->decode($guard->login($this->users[1]));

        $this->assertSame(['admin', 7, 'admin-api'], [$claims['role'], $claims['tenant'], $claims['scope']]);
        $this->assertArrayNotHasKey('dropped', $claims);
        $this->assertSame('https://id.example.com', $claims['iss']);
        $this->assertSame(['api', 'web'], $claims['aud']);
    }

    public function test_a_user_without_jwt_subject_is_identified_by_its_auth_id(): void
    {
        $this->users[3] = $this->plainUser(3);
        $guard          = $this->guard();

        $token = $guard->login($this->users[3]);

        $this->assertSame('3', $this->decode($token)['sub']);
        $this->bearer($token);
        $this->assertSame(3, $this->guard()->user()->getAuthIdentifier());
    }

    public function test_a_guard_without_key_refuses_to_work(): void
    {
        $this->expectException(InvalidGuardException::class);
        $this->expectExceptionMessage('Guard [api] is missing a JWT signing key. Please set JWT_SECRET.');

        (new JwtDriver('api', $this->provider(), [], $this->jwt))->login($this->users[1]);
    }

    // ==================== Reading the request ====================

    public function test_a_bearer_token_authenticates_the_request(): void
    {
        $token = $this->guard()->login($this->users[2]);
        $this->bearer($token);
        $guard = $this->guard();

        $this->assertSame(2, $guard->user()->getAuthIdentifier());
        $this->assertSame($token, $guard->token());
        $this->assertSame('2', $guard->payload()->relatedTo());
        $this->assertSame('2', $guard->claim('sub'));
        $this->assertSame('none', $guard->claim('missing', 'none'));
    }

    public function test_the_token_can_come_from_the_query_or_a_cookie_when_configured(): void
    {
        $token = $this->guard()->login($this->users[1]);

        $this->request(query: ['token' => $token]);
        $this->assertNull($this->guard()->user());
        $this->assertSame(1, $this->guard(['input_key' => 'token'])->user()->getAuthIdentifier());

        $this->request(cookies: ['jwt' => $token]);
        $this->assertNull($this->guard(['input_key' => 'token'])->user());
        $this->assertSame(1, $this->guard(['cookie' => 'jwt'])->user()->getAuthIdentifier());
    }

    public function test_the_header_wins_over_the_query_and_the_cookie(): void
    {
        $one = $this->guard()->login($this->users[1]);
        $two = $this->guard()->login($this->users[2]);
        $this->request(['Authorization' => "Bearer $one"], ['token' => $two], ['jwt' => $two]);

        $this->assertSame(1, $this->guard(['input_key' => 'token', 'cookie' => 'jwt'])->user()->getAuthIdentifier());
    }

    public function test_without_a_token_there_is_no_user(): void
    {
        $guard = $this->guard();

        $this->assertNull($guard->user());
        $this->assertNull($guard->token());
        $this->assertNull($guard->payload());
        $this->assertNull($guard->claim('sub'));
    }

    public static function junk(): array
    {
        return [
            'not a jwt'       => ['hello'],
            'two parts'       => ['a.b'],
            'bad base64'      => ['@@@.@@@.@@@'],
            'json is no list' => [rtrim(strtr(base64_encode('"x"'), '+/', '-_'), '=') . '.e30.c2ln'],
        ];
    }

    #[DataProvider('junk')]
    public function test_a_junk_token_is_no_user(string $token): void
    {
        $this->bearer($token);

        $this->assertNull($this->guard()->user());
    }

    public function test_a_token_signed_with_another_key_is_refused(): void
    {
        $this->bearer($this->guard(['key' => 'another-secret-that-is-long-enough'])->login($this->users[1]));

        $this->assertNull($this->guard()->user());
    }

    public function test_a_tampered_token_is_refused(): void
    {
        [$header, , $signature] = explode('.', $this->guard()->login($this->users[1]));
        $forged                 = rtrim(strtr(base64_encode(json_encode(['sub' => '2', 'exp' => time() + 60])), '+/', '-_'), '=');
        $this->bearer("$header.$forged.$signature");

        $this->assertNull($this->guard()->user());
    }

    public function test_an_expired_token_is_refused_unless_within_the_leeway(): void
    {
        $this->bearer($this->guard(['ttl' => -10])->login($this->users[1]));

        $this->assertNull($this->guard()->user());
        $this->assertSame(1, $this->guard(['leeway' => 30])->user()->getAuthIdentifier());
    }

    public function test_issuer_and_audience_must_match(): void
    {
        $this->bearer($this->guard(['issuer' => 'https://other.example.com', 'audience' => 'web'])->login($this->users[1]));

        $this->assertNull($this->guard(['issuer' => 'https://id.example.com'])->user());
        $this->assertNull($this->guard(['audience' => 'api'])->user());
        $this->assertSame(1, $this->guard(['issuer' => 'https://other.example.com', 'audience' => 'web'])->user()->getAuthIdentifier());
    }

    public function test_a_token_of_another_guard_is_refused_by_its_claims(): void
    {
        $this->bearer($this->guard(['claims' => ['guard' => 'user']])->login($this->users[1]));

        $this->assertNull($this->guard(['claims' => ['guard' => 'admin']])->user());
        $this->assertSame(1, $this->guard(['claims' => ['guard' => 'user', 'unset' => null]])->user()->getAuthIdentifier());
    }

    public function test_a_token_of_a_deleted_user_is_no_user(): void
    {
        $this->bearer($this->guard()->login($this->users[2]));
        unset($this->users[2]);

        $this->assertNull($this->guard()->user());
    }

    public function test_rs256_signs_with_the_private_key(): void
    {
        $key     = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $config  = ['key' => $pem, 'alg' => 'RS256'];

        $token = $this->guard($config)->login($this->users[1]);
        $this->bearer($token);

        $this->assertSame('RS256', json_decode(base64_decode(explode('.', $token)[0]), true)['alg']);
        $this->assertSame(1, $this->guard($config)->user()->getAuthIdentifier());
        // An HS256 guard does not accept it, whatever key it has.
        $this->assertNull($this->guard()->user());
    }

    // ==================== Logout and refresh ====================

    public function test_logout_revokes_the_token_when_the_blacklist_is_on(): void
    {
        $token = $this->guard()->login($this->users[1]);
        $this->bearer($token);
        $guard = $this->guard(['blacklist' => true, 'blacklist_driver' => 'memory']);
        $this->assertNotNull($guard->user());

        $guard->logout();

        $this->assertNull($guard->user());
        $this->assertNull($this->guard(['blacklist' => true, 'blacklist_driver' => 'memory'])->user());
        $this->assertCount(1, $this->blacklist->revoked);
    }

    public function test_without_the_blacklist_a_token_stays_valid_until_it_expires(): void
    {
        $this->bearer($this->guard()->login($this->users[1]));
        $guard = $this->guard();

        $guard->logout();

        $this->assertSame([], $this->blacklist->revoked);
        $this->assertSame(1, $this->guard()->user()->getAuthIdentifier());
    }

    public function test_logout_without_a_token_only_forgets_the_user(): void
    {
        $guard = $this->guard(['blacklist' => true, 'blacklist_driver' => 'memory']);
        $guard->login($this->users[1]);

        $guard->logout();

        $this->assertNull($guard->user());
        $this->assertSame([], $this->blacklist->revoked);
    }

    public function test_refresh_revokes_the_old_token_and_issues_a_new_one(): void
    {
        $config = ['blacklist' => true, 'blacklist_driver' => 'memory'];
        $old    = $this->guard()->login($this->users[1]);
        $this->bearer($old);

        $new = $this->guard($config)->refresh();

        $this->assertNotSame($this->decode($old)['jti'], $this->decode($new)['jti']);
        $this->assertNull($this->guard($config)->user());
        $this->bearer($new);
        $this->assertSame(1, $this->guard($config)->user()->getAuthIdentifier());
    }

    public function test_refresh_right_after_login_issues_another_token(): void
    {
        $guard = $this->guard();
        $first = $guard->login($this->users[2]);

        $this->assertSame('2', $this->decode($guard->refresh())['sub']);
        $this->assertNotSame($first, $guard->refresh());
    }

    public function test_refresh_needs_a_valid_token(): void
    {
        $this->bearer($this->guard(['ttl' => -10])->login($this->users[1]));

        $this->expectException(AuthenticationException::class);

        $this->guard()->refresh();
    }
}
