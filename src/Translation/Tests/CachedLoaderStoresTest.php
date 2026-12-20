<?php

namespace Ryra\Core\Translation\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\SimpleCache\CacheInterface;
use Ryra\Core\Cache\Drivers\DatabaseDriver;
use Ryra\Core\Cache\Drivers\FileDriver;
use Ryra\Core\Cache\Drivers\RedisDriver;
use Ryra\Core\Cache\Marshallers\SerializeMarshaller;
use Ryra\Core\Config\Repository;
use Ryra\Core\Contracts\Pool\PoolManager;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Tests\DatabaseTestCase;
use Ryra\Core\Redis\RedisManager;
use Ryra\Core\Translation\Loader\CachedLoader;
use Ryra\Core\Translation\Loader\DatabaseLoader;

/**
 * Flushing translations on the real cache drivers.
 *
 * Redis runs only when REDIS_TEST_HOST is set (REDIS_TEST_PORT, default 6379).
 * Use a throwaway server: database 15 is wiped.
 */
class CachedLoaderStoresTest extends DatabaseTestCase
{
    private ?string $folder = null;

    protected function createSchema(): void
    {
    }

    protected function tearDown(): void
    {
        if ($this->folder !== null) {
            (new FileDriver($this->folder, new SerializeMarshaller()))->clear();
            @rmdir($this->folder);
        }

        parent::tearDown();
    }

    public static function stores(): array
    {
        $cases = [];

        foreach (['file', 'database', 'redis'] as $driver) {
            $cases[$driver] = [$driver, null];
            $cases["$driver with prefix"] = [$driver, 'app:'];
        }

        return $cases;
    }

    private function store(string $driver, ?string $prefix): CacheInterface
    {
        $marshaller = new SerializeMarshaller();

        if ($driver === 'file') {
            $this->folder = sys_get_temp_dir().'/ryra-cache-'.bin2hex(random_bytes(6));

            return new FileDriver($this->folder, $marshaller, $prefix);
        }

        if ($driver === 'database') {
            return new DatabaseDriver(DB::connection(), 'cache', $marshaller, $prefix);
        }

        $host = getenv('REDIS_TEST_HOST');

        if (!$host) {
            $this->markTestSkipped('Set REDIS_TEST_HOST to test the Redis driver.');
        }

        $config = new Repository();
        $config->set('database', ['redis' => [
            'client' => 'phpredis',
            'default' => ['host' => $host, 'port' => (int) (getenv('REDIS_TEST_PORT') ?: 6379), 'database' => 15],
        ]]);
        $redis = new RedisManager($config, $this->createStub(PoolManager::class));
        $redis->connection()->flushdb();

        return new RedisDriver($redis, 'default', $marshaller, $prefix);
    }

    #[DataProvider('stores')]
    public function test_flush(string $driver, ?string $prefix): void
    {
        $cache = $this->store($driver, $prefix);
        $texts = new DatabaseLoader(DB::connection());
        $loader = new CachedLoader($texts, $cache, 100);
        $cache->set('user:1', 'An', 100);

        foreach (['vi', 'en'] as $locale) {
            foreach (['messages', 'auth'] as $group) {
                $texts->set($locale, $group, 'k', 'old');
            }
        }

        $read = static function () use ($loader): array {
            $values = [];

            foreach (['vi', 'en'] as $locale) {
                foreach (['messages', 'auth'] as $group) {
                    $values["$locale.$group"] = $loader->load($locale, $group)['k'];
                }
            }

            return $values;
        };

        $cases = [
            [['vi', 'messages'], ['vi.messages']],
            [['vi'], ['vi.messages', 'vi.auth']],
            [['vi'], ['vi.messages', 'vi.auth']],
            [[], ['vi.messages', 'vi.auth', 'en.messages', 'en.auth']],
            [['en'], ['en.messages', 'en.auth']],
        ];

        $expected = $read();

        foreach ($cases as $i => [$arguments, $refreshed]) {
            // Change every text behind the cache: only flushed ones may show it.
            DB::table('translations')->update(['value' => "new$i"]);
            $this->assertSame($expected, $read(), 'still cached');

            $this->assertTrue($loader->flush(...$arguments));

            $expected = array_replace($expected, array_fill_keys($refreshed, "new$i"));
            $this->assertSame($expected, $read(), 'flush('.implode(', ', $arguments).')');
            $this->assertSame('An', $cache->get('user:1'), 'the rest of the cache is untouched');
        }
    }
}
