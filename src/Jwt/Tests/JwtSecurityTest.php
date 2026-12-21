<?php

namespace Ryra\Core\Jwt\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Ryra\Core\App;
use Ryra\Core\Jwt\Blacklist\BlacklistManager;
use Ryra\Core\Jwt\Blacklist\DatabaseBlacklist;
use Ryra\Core\Jwt\Blacklist\FileBlacklist;
use Ryra\Core\Jwt\Blacklist\RedisBlacklist;
use Ryra\Core\Jwt\Builder;
use Ryra\Core\Jwt\Config;
use Ryra\Core\Jwt\Encoder;
use Ryra\Core\Jwt\Exception\InvalidTokenException;
use Ryra\Core\Jwt\Exception\JWTException;
use Ryra\Core\Jwt\Exception\SignatureException;
use Ryra\Core\Jwt\Facade\Jwt;
use Ryra\Core\Jwt\JWTManager;
use Ryra\Core\Jwt\JWTServiceProvider;
use Ryra\Core\Jwt\Tests\Support\FakeContainer;
use Ryra\Core\Jwt\Token;

/**
 * Tokens that an attacker makes or changes must never be accepted.
 */
class JwtSecurityTest extends TestCase
{
    private static string $private = '';

    private static string $public = '';

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, self::$private);
        self::$public = openssl_pkey_get_details($key)['key'];
    }

    /** A token signed with HMAC by someone who knows $secret. */
    private static function forge(array $header, array $payload, string $secret, string $algo = 'sha256'): string
    {
        $data = Encoder::json($header) . '.' . Encoder::json($payload);

        return $data . '.' . Encoder::base64(hash_hmac($algo, $data, $secret, true));
    }

    private function assertRejected(string $message, Config $config, string $token, string $class = InvalidTokenException::class): void
    {
        try {
            $config->parse($token);
        } catch (JWTException $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertSame($message, $e->getMessage());

            return;
        }
        $this->fail('The token must be rejected.');
    }

    /* keys and algorithms ----------------------------------------------------- */

    public function test_the_public_key_cannot_be_used_as_hmac_secret(): void
    {
        $this->expectException(JWTException::class);
        $this->expectExceptionMessage('HMAC (HS*) and RSA (RS*) algorithms cannot be accepted with the same key.');
        new Config(self::$public, ['RS256', 'HS256']);
    }

    public function test_a_pem_key_is_no_hmac_secret(): void
    {
        $this->expectException(JWTException::class);
        $this->expectExceptionMessage('A PEM key is not an HMAC secret');
        new Config(self::$public, ['HS256']);
    }

    public function test_an_empty_key_is_refused(): void
    {
        $this->expectException(JWTException::class);
        $this->expectExceptionMessage('The JWT key is empty');
        new Config('', ['HS256']);
    }

    public function test_an_unknown_algorithm_is_refused_in_the_config(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->expectExceptionMessage('Unsupported algorithm');
        new Config('secret', ['none']);
    }

    public function test_rsa_tokens_are_checked_with_the_public_or_the_private_key(): void
    {
        $token = Builder::create()->relatedTo('u1')->signedWith(self::$private, 'RS512')->toString();

        foreach ([self::$public, self::$private] as $key) {
            $this->assertSame('u1', new Config($key, ['RS256', 'RS512'])->parse($token)->relatedTo());
        }

        $other = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048]))['key'];
        $this->assertRejected('Invalid signature', new Config($other, ['RS512']), $token, SignatureException::class);
    }

    public function test_an_invalid_rsa_key_gives_a_jwt_error(): void
    {
        $token = Builder::create()->signedWith(self::$private, 'RS256')->toString();
        $this->assertRejected('The RSA public key is invalid.', new Config('not a key', ['RS256']), $token, JWTException::class);

        $this->expectException(JWTException::class);
        $this->expectExceptionMessage('The RSA private key is invalid.');
        Builder::create()->signedWith(self::$public, 'RS256')->toString();
    }

    public function test_the_header_alg_is_always_the_signing_one(): void
    {
        $token = Builder::create()->withHeaders(['alg' => 'none', 'kid' => 'k1'])->withHeader('alg', 'HS512')->signedWith('secret')->toString();
        $parsed = new Config('secret', ['HS256'])->parse($token);

        $this->assertSame(['typ' => 'JWT', 'alg' => 'HS256', 'kid' => 'k1'], $parsed->headers());
    }

    /* changed tokens ---------------------------------------------------------- */

    public function test_a_token_cannot_be_spelled_another_way(): void
    {
        $config = new Config('secret', ['HS256']);
        $token = Builder::create()->relatedTo(1)->signedWith('secret')->toString();
        [$header, $payload, $signature] = explode('.', $token);

        $this->assertSame('1', (string) $config->parse($token)->relatedTo());

        foreach (["$header.$payload.$signature*", "$header.$payload.{$signature}=", "$header.$payload.$signature\n", " $header.$payload.$signature", "$header.$payload.!!!"] as $changed) {
            $this->assertRejected('Invalid token encoding', $config, $changed);
        }
        $this->assertRejected('Invalid signature', $config, "$header.$payload.", SignatureException::class);

        // The last character holds unused bits: another one decodes to the same bytes.
        $last = substr($signature, -1);
        $twin = substr($signature, 0, -1) . (['A' => 'B', 'Q' => 'R', 'g' => 'h', 'w' => 'x'][$last] ?? $last);
        if ($twin !== $signature) {
            $this->assertRejected('Invalid token encoding', $config, "$header.$payload.$twin");
        }
    }

    #[DataProvider('notObjects')]
    public function test_header_and_payload_must_be_json_objects(string $json): void
    {
        $config = new Config('secret', ['HS256']);
        $header = Encoder::json(['alg' => 'HS256']);

        foreach (["$header." . Encoder::base64($json), Encoder::base64($json) . '.' . Encoder::json([])] as $data) {
            $token = $data . '.' . Encoder::base64(hash_hmac('sha256', $data, 'secret', true));
            $this->assertRejected('Invalid token format', $config, $token);
        }
    }

    public static function notObjects(): array
    {
        return [['123'], ['"text"'], ['[1,2]'], ['null'], ['{oops']];
    }

    public function test_an_empty_payload_is_allowed(): void
    {
        $token = self::forge(['alg' => 'HS256'], [], 'secret');
        $this->assertSame([], new Config('secret', ['HS256'])->parse($token)->claims());
    }

    public function test_the_algorithm_must_be_a_string(): void
    {
        $this->assertRejected('Algorithm not allowed', new Config('secret', ['HS256']), self::forge(['alg' => ['HS256']], [], 'secret'));
    }

    #[DataProvider('times')]
    public function test_time_claims_must_be_numbers(string $claim): void
    {
        $config = new Config('secret', ['HS256']);

        $this->assertRejected("The claim [$claim] must be a number", $config, self::forge(['alg' => 'HS256'], [$claim => 'never'], 'secret'));
        $this->assertRejected("The claim [$claim] must be a number", $config, self::forge(['alg' => 'HS256'], [$claim => [1]], 'secret'));
        $valid = ['exp' => time() + 60.5, 'nbf' => 1.5, 'iat' => 1.5][$claim];
        $this->assertSame($valid, $config->parse(self::forge(['alg' => 'HS256'], [$claim => $valid], 'secret'))->get($claim));
    }

    public static function times(): array
    {
        return [['exp'], ['nbf'], ['iat']];
    }

    public function test_the_audience_must_be_in_the_token(): void
    {
        $config = new Config('secret', ['HS256'], audience: ['api', 'web']);

        $this->assertSame(['web'], $config->parse(self::forge(['alg' => 'HS256'], ['aud' => 'web'], 'secret'))->permittedFor());
        $this->assertRejected('Invalid audience', $config, self::forge(['alg' => 'HS256'], [], 'secret'));
        $this->assertRejected('Invalid audience', new Config('secret', ['HS256'], audience: ''), self::forge(['alg' => 'HS256'], [], 'secret'));
    }

    public function test_claims_that_json_cannot_hold_are_refused(): void
    {
        $this->expectException(JWTException::class);
        $this->expectExceptionMessage('The claims cannot be encoded as JSON: Malformed UTF-8');
        Builder::create()->withClaim('name', "\xff")->signedWith('secret')->toString();
    }

    /* manager, provider, facade ---------------------------------------------- */

    public function test_the_manager_accepts_several_audiences(): void
    {
        $manager = new JWTManager(new BlacklistManager(new FakeContainer()));
        $token = $manager->builder()->permittedFor('b')->signedWith('secret')->toString();

        $this->assertSame(['b'], $manager->config('secret', 'HS256', null, ['a', 'b'])->parse($token)->permittedFor());
    }

    public function test_the_blacklist_drivers_of_the_manager(): void
    {
        $dir = sys_get_temp_dir() . '/ryra-jwt-manager-' . uniqid();
        $redis = new \Ryra\Core\Redis\Connections\PhpRedisConnection(new \Redis());
        $database = new \Ryra\Core\Database\Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        \Ryra\Core\Database\Support\PortableTable::forget();
        $container = new FakeContainer([
            'redis' => new class ($redis) {
                public array $names = [];

                public function __construct(private object $connection)
                {
                }

                public function connection(string $name): object
                {
                    $this->names[] = $name;

                    return $this->connection;
                }
            },
            'database' => new class ($database) {
                public function __construct(private object $connection)
                {
                }

                public function getConnection(?string $name): object
                {
                    return $this->connection;
                }
            },
        ]);
        $_SERVER['JWT_BLACKLIST_PATH'] = $dir;
        $_SERVER['JWT_BLACKLIST_TABLE'] = 'revoked';

        try {
            $manager = new BlacklistManager($container);
            $this->assertInstanceOf(RedisBlacklist::class, $manager->driver());
            $this->assertInstanceOf(DatabaseBlacklist::class, $manager->driver('database'));
            $this->assertInstanceOf(FileBlacklist::class, $manager->driver('file'));
            $this->assertTrue($database->hasTable('revoked'));

            $token = new Config('secret', ['HS256'])->parse(Builder::create()->identifiedBy('j1')->expiresIn(60)->signedWith('secret')->toString());
            $manager->driver('file')->add($token);
            $this->assertTrue($manager->driver('file')->has($token));
            $this->assertFileExists("$dir/jwt_blacklist.json");
        } finally {
            unset($_SERVER['JWT_BLACKLIST_PATH'], $_SERVER['JWT_BLACKLIST_TABLE']);
            @unlink("$dir/jwt_blacklist.json");
            @rmdir($dir);
        }
    }

    public function test_the_redis_blacklist_asks_for_its_connection_on_each_use(): void
    {
        $connection = $this->createStub(\Ryra\Core\Redis\Connections\Connection::class);
        $connection->method('exists')->willReturn(true);
        $redis = new class ($connection) {
            public array $names = [];

            public function __construct(private object $connection)
            {
            }

            public function connection(string $name): object
            {
                $this->names[] = $name;

                return $this->connection;
            }
        };
        $_SERVER['JWT_REDIS_CONNECTION'] = 'cache';

        try {
            $blacklist = new BlacklistManager(new FakeContainer(['redis' => $redis]))->driver('redis');
            $token = new Token([], ['jti' => 'j'], '');
            $this->assertTrue($blacklist->has($token));
            $this->assertTrue($blacklist->has($token));
            $this->assertSame(['cache', 'cache'], $redis->names);
        } finally {
            unset($_SERVER['JWT_REDIS_CONNECTION']);
        }
    }

    public function test_the_file_blacklist_is_in_the_storage_by_default(): void
    {
        $instance = new ReflectionProperty(App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);
        $base = sys_get_temp_dir() . '/ryra-jwt-base-' . uniqid();

        try {
            new ReflectionProperty(App::class, 'basePath')->setValue(App::getInstance(), $base);
            $blacklist = new BlacklistManager(new FakeContainer())->driver('file');

            $this->assertSame(storage_path('jwt') . '/jwt_blacklist.json', new ReflectionProperty($blacklist, 'path')->getValue($blacklist));
            $this->assertStringStartsWith($base, storage_path('jwt'));
        } finally {
            $instance->setValue(null, $previous);
        }
    }

    public function test_an_entry_expires_at_its_second(): void
    {
        $dir = sys_get_temp_dir() . '/ryra-jwt-now-' . uniqid();
        mkdir($dir);
        file_put_contents("$dir/jwt_blacklist.json", json_encode(['now' => time(), 'later' => time() + 60]));

        try {
            $blacklist = new FileBlacklist($dir);
            $this->assertFalse($blacklist->has(new Token([], ['jti' => 'now'], '')));
            $blacklist->flush();
            $this->assertSame(['later'], array_keys(json_decode(file_get_contents("$dir/jwt_blacklist.json"), true)));
        } finally {
            unlink("$dir/jwt_blacklist.json");
            rmdir($dir);
        }
    }

    public function test_provider_and_facade(): void
    {
        $instance = new ReflectionProperty(App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);

        try {
            new JWTServiceProvider(App::getInstance())->register();
            $this->assertInstanceOf(JWTManager::class, App::getInstance()->get('jwt'));
            $this->assertInstanceOf(BlacklistManager::class, App::getInstance()->get('jwt.blacklist'));
            $this->assertInstanceOf(Builder::class, Jwt::builder());
        } finally {
            $instance->setValue(null, $previous);
        }
    }

    /* file blacklist ---------------------------------------------------------- */

    public function test_workers_revoking_at_the_same_time_lose_nothing(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs pcntl.');
        }

        $dir = sys_get_temp_dir() . '/ryra-jwt-race-' . uniqid();
        $config = new Config('secret', ['HS256']);
        $token = static fn (string $jti) => $config->parse(Builder::create()->identifiedBy($jti)->expiresIn(600)->signedWith('secret')->toString());
        $workers = [];

        for ($worker = 0; $worker < 6; $worker++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $blacklist = new FileBlacklist($dir);
                for ($i = 0; $i < 40; $i++) {
                    $blacklist->add($token("w$worker-$i"));
                    $blacklist->has($token("w$worker-0"));
                }
                exit(0);
            }
            $workers[] = $pid;
        }

        foreach ($workers as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
        }

        try {
            $this->assertCount(240, json_decode(file_get_contents("$dir/jwt_blacklist.json"), true));
            $this->assertTrue(new FileBlacklist($dir)->has($token('w5-39')));
        } finally {
            unlink("$dir/jwt_blacklist.json");
            rmdir($dir);
        }
    }

    public function test_a_blacklist_that_cannot_be_written_says_why(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'jwt');
        $token = new Token([], ['jti' => 'j', 'exp' => time() + 60], '');

        try {
            try {
                new FileBlacklist("$file/sub")->add($token);
                $this->fail('It must throw.');
            } catch (JWTException $e) {
                $this->assertSame("The blacklist directory [$file/sub] cannot be created.", $e->getMessage());
            }

            mkdir($dir = sys_get_temp_dir() . '/ryra-jwt-dir-' . uniqid());
            mkdir("$dir/jwt_blacklist.json");
            try {
                $this->expectException(JWTException::class);
                $this->expectExceptionMessage('cannot be opened');
                new FileBlacklist($dir)->add($token);
            } finally {
                rmdir("$dir/jwt_blacklist.json");
                rmdir($dir);
            }
        } finally {
            unlink($file);
        }
    }

    public function test_a_damaged_blacklist_file_counts_as_empty(): void
    {
        $dir = sys_get_temp_dir() . '/ryra-jwt-bad-' . uniqid();
        mkdir($dir);
        file_put_contents("$dir/jwt_blacklist.json", '{broken');
        $token = new Token([], ['jti' => 'j', 'exp' => time() + 60], '');

        try {
            $blacklist = new FileBlacklist($dir);
            $this->assertFalse($blacklist->has($token));
            $blacklist->add($token);
            $this->assertTrue($blacklist->has($token));
        } finally {
            unlink("$dir/jwt_blacklist.json");
            rmdir($dir);
        }
    }

    public function test_tokens_that_cannot_be_revoked(): void
    {
        $neverCalled = static fn () => throw new \LogicException('The store must not be used.');
        \Ryra\Core\Database\Support\PortableTable::forget();
        $stores = [
            new RedisBlacklist($neverCalled),
            new DatabaseBlacklist(new \Ryra\Core\Database\Connection(['driver' => 'sqlite', 'database' => ':memory:'])),
        ];

        foreach ($stores as $store) {
            foreach ([[['exp' => time() + 60], 'JTI'], [['jti' => 'j'], 'expiration']] as [$claims, $missing]) {
                try {
                    $store->add(new Token([], $claims, ''));
                    $this->fail('It must throw.');
                } catch (JWTException $e) {
                    $this->assertStringContainsString($missing, $e->getMessage());
                }
            }

            // Expired already: nothing to store, and nothing to find without jti.
            $store->add(new Token([], ['jti' => 'old', 'exp' => time() - 1], ''));
            $this->assertFalse($store->has(new Token([], ['exp' => time() + 60], '')));
        }

        $this->assertFalse($stores[1]->has(new Token([], ['jti' => 'old'], '')));
    }

    /* database blacklist ------------------------------------------------------ */

    public function test_the_jti_is_stored_as_it_is(): void
    {
        \Ryra\Core\Database\Support\PortableTable::forget();
        $connection = new \Ryra\Core\Database\Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $blacklist = new DatabaseBlacklist($connection);
        $longest = new Token([], ['jti' => str_repeat('y', 64), 'exp' => time() + 60], '');

        $blacklist->add($longest);
        $blacklist->add($longest);
        $this->assertTrue($blacklist->has($longest));
        $this->assertSame([str_repeat('y', 64)], array_column($connection->select('select jti from jwt_blacklist'), 'jti'));
    }
}
