<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use Ryra\Core\App;
use Ryra\Core\Cache\Drivers\DatabaseDriver as CacheDatabaseDriver;
use Ryra\Core\Cache\Marshallers\SerializeMarshaller;
use Ryra\Core\Config\Repository;
use Ryra\Core\Container\Container;
use Ryra\Core\Contracts\Database\Connection as ConnectionContract;
use Ryra\Core\Contracts\Database\ConnectionManager;
use Ryra\Core\Database\DatabaseManager;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Support\PortableTable;
use Ryra\Core\Jwt\Blacklist\DatabaseBlacklist;
use Ryra\Core\Jwt\Token;
use Ryra\Core\Messenger\Envelope;
use Ryra\Core\Messenger\Serialization\PhpSerializer;
use Ryra\Core\Messenger\Stamp\DelayStamp;
use Ryra\Core\Messenger\Stamp\TransportMessageIdStamp;
use Ryra\Core\Messenger\Transport\Database\DatabaseReceiver;
use Ryra\Core\Messenger\Transport\Database\DatabaseSender;
use Ryra\Core\RateLimit\Drivers\DatabaseDriver as RateLimitDatabaseDriver;
use Ryra\Core\Translation\Loader\DatabaseLoader;

/**
 * The framework services that keep state in their own tables (cache, rate
 * limits, JWT blacklist, translations, message queue) on every driver: the
 * tables are created on first use and every operation runs on MySQL,
 * PostgreSQL and SQLite alike.
 */
class FrameworkTablesTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
    }

    public function test_database_manager_resolves_named_connections_through_the_contracts(): void
    {
        $manager = new DatabaseManager();

        $this->assertInstanceOf(ConnectionManager::class, $manager);
        $this->assertSame(DB::connection(), $manager->getConnection());
        $this->assertInstanceOf(ConnectionContract::class, $manager->getConnection());
        $this->assertSame($this->driver(), $manager->getDefaultConnection());
        $this->assertSame($this->driver(), $manager->getConfig()['driver']);
    }

    public function test_portable_table_is_created_once_and_honors_the_prefix(): void
    {
        $connection = DB::connection();
        $columns = ['id' => 'id', 'name' => 'string:50', 'note' => 'text|nullable', 'hits' => 'int|default:0'];

        PortableTable::ensure($connection, 'widgets', $columns, unique: [['name']], indexes: [['hits']]);
        PortableTable::forget();
        // "if not exists": running it again is harmless.
        PortableTable::ensure($connection, 'widgets', $columns, unique: [['name']], indexes: [['hits']]);

        $this->assertTrue($connection->hasTable('widgets'));
        DB::table('widgets')->insert(['name' => 'a']);
        $this->assertSame(0, (int) DB::table('widgets')->value('hits'));

        $this->expectException(\Ryra\Core\Database\Exceptions\QueryException::class);
        DB::table('widgets')->insert(['name' => 'a']);
    }

    public function test_cache_driver_round_trips_binary_values_and_expires_them(): void
    {
        $cache = new CacheDatabaseDriver(DB::connection(), 'cache', new SerializeMarshaller(), 'app:');
        $object = new class {
            private string $secret = "nul\0byte";

            public function secret(): string
            {
                return $this->secret;
            }
        };

        $this->assertTrue($cache->set('a', ['x' => 1]));
        $this->assertTrue($cache->set('a', ['x' => 2]));
        $this->assertSame(['x' => 2], $cache->get('a'));
        $this->assertTrue($cache->set('bin', "\0\x01\xff\\x"));
        $this->assertSame("\0\x01\xff\\x", $cache->get('bin'));
        $this->assertSame(['x' => 2], $cache->getMultiple(['a', 'missing'], 'd')['a']);
        $this->assertSame('d', $cache->getMultiple(['missing'], 'd')['missing']);
        $this->assertFalse($cache->has('missing'));

        $this->assertTrue($cache->setMultiple(['m1' => 1, 'm2' => 2]));
        $this->assertSame(['m1' => 1, 'm2' => 2], $cache->getMultiple(['m1', 'm2']));

        $cache->set('gone', 'v', -1);
        $this->assertNull($cache->get('gone'));
        $this->assertSame(0, DB::table('cache')->where('key', 'app:gone')->count());

        // clear() only removes this store's prefix.
        DB::table('cache')->insert(['key' => 'other:k', 'item' => DB::connection()->driver() === 'pgsql' ? '\\x00' : 'x', 'lifetime' => 0, 'time' => time()]);
        $this->assertTrue($cache->clear());
        $this->assertFalse($cache->has('a'));
        $this->assertSame(1, DB::table('cache')->count());

        unset($object);
    }

    public function test_rate_limiter_counts_atomically_and_expires_windows(): void
    {
        $limiter = new RateLimitDatabaseDriver(DB::connection());

        $this->assertSame(1, $limiter->increment('ip', 60));
        $this->assertSame(2, $limiter->increment('ip', 60));
        $this->assertSame(3, $limiter->increment('ip', 60));
        $this->assertGreaterThan(0, $limiter->ttl('ip'));
        $this->assertSame(-2, $limiter->ttl('nobody'));

        DB::table('rate_limits')->where('key', 'rl:ip')->update(['expires_at' => time() - 1]);
        $this->assertSame(1, $limiter->increment('ip', 60), 'an expired window restarts');

        $this->assertTrue($limiter->setData('d', ['tokens' => 5], 60));
        $this->assertTrue($limiter->setData('d', ['tokens' => 4], 60));
        $this->assertSame(['tokens' => 4], $limiter->getData('d'));

        $this->assertTrue($limiter->reset('d'));
        $this->assertNull($limiter->getData('d'));

        DB::table('rate_limits')->insert(['key' => 'rl:old', 'value' => '1', 'expires_at' => time() - 10]);
        $this->assertSame(1, $limiter->prune());
    }

    public function test_jwt_blacklist(): void
    {
        $blacklist = new DatabaseBlacklist(DB::connection());
        $token = new Token([], ['jti' => 'abc', 'exp' => time() + 60], 'raw');
        $expired = new Token([], ['jti' => 'old', 'exp' => time() - 60], 'raw');

        $blacklist->add($token);
        $blacklist->add($token); // duplicates are ignored
        $blacklist->add($expired);

        $this->assertTrue($blacklist->has($token));
        $this->assertFalse($blacklist->has($expired));
        $this->assertSame(1, DB::table('jwt_blacklist')->count());

        DB::table('jwt_blacklist')->update(['expires_at' => time() - 1]);
        $blacklist->flush();
        $this->assertSame(0, DB::table('jwt_blacklist')->count());
    }

    public function test_translation_loader(): void
    {
        $loader = new DatabaseLoader(DB::connection());

        $this->assertTrue($loader->set('en', 'app', 'hello', 'Hello'));
        $this->assertTrue($loader->set('en', 'app', 'hello', 'Hello!'));
        $this->assertTrue($loader->setMany('en', 'app', ['bye' => 'Bye', 'yes' => 'Yes']));
        $this->assertSame(['bye' => 'Bye', 'hello' => 'Hello!', 'yes' => 'Yes'], $this->sorted($loader->load('en', 'app')));

        $this->assertSame(1, $loader->import('en', 'app', ['hello' => 'ignored', 'new' => 'New']));
        $this->assertSame(2, $loader->import('en', 'app', ['hello' => 'Hi', 'new' => 'Newer'], true));

        $loader->clearCache();
        $this->assertSame(['bye' => 'Bye', 'hello' => 'Hi', 'new' => 'Newer', 'yes' => 'Yes'], $this->sorted($loader->load('en', 'app')));
        $this->assertSame(['app'], $loader->namespaces('en'));

        $this->assertTrue($loader->delete('en', 'app', 'bye'));
        $this->assertTrue($loader->deleteNamespace('en', 'app'));
        $this->assertSame([], $loader->load('en', 'app'));
    }

    public function test_messenger_database_transport_claims_each_job_once(): void
    {
        // Envelope reads the messenger config.
        $app = App::getInstance();
        $config = new Repository();
        $config->set('messenger', ['default' => 'database', 'connections' => ['database' => ['queue' => 'default']]]);
        $app->singleton('config', fn () => $config);

        try {
            $this->runMessengerScenario();
        } finally {
            $this->forgetContainerEntry($app, 'config');
        }
    }

    private function runMessengerScenario(): void
    {
        $manager = new DatabaseManager();
        $sender = new DatabaseSender($manager, new PhpSerializer());
        $receiver = new DatabaseReceiver($manager, new PhpSerializer());

        $message = new FrameworkTablesMessage('hi');
        $sent = $sender->send(new Envelope($message, [], [], false, 'database'));
        $sender->send((new Envelope(new FrameworkTablesMessage('later'), [], [], false, 'database'))->addStamp(new DelayStamp(3600)));

        $this->assertNotNull($sent->getStamp(TransportMessageIdStamp::class)->getId());

        $received = $receiver->get();
        $this->assertNotNull($received);
        $this->assertEquals($message, $received->getBody());

        // Reserved by the first get(); the delayed job is not available yet.
        $this->assertNull($receiver->get());
        $this->assertSame(1, (int) DB::table('jobs')->whereNotNull('reserved_at')->value('attempts'));

        $receiver->reject($received);
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame(1, DB::table('jobs')->count());

        DB::table('jobs')->update(['available_at' => time() - 1]);
        $later = $receiver->get();
        $this->assertEquals(new FrameworkTablesMessage('later'), $later->getBody());

        $receiver->ack($later);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    private function forgetContainerEntry(object $app, string $id): void
    {
        $reflection = new \ReflectionClass(Container::class);

        foreach (['bindings', 'singletionInstances', 'scopedInstances'] as $name) {
            if (!$reflection->hasProperty($name)) {
                continue;
            }

            $property = $reflection->getProperty($name);
            $value = $property->getValue($app);
            unset($value[$id]);

            foreach ($value as $key => $entries) {
                if (is_array($entries)) {
                    unset($value[$key][$id]);
                }
            }

            $property->setValue($app, $value);
        }
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }
}

final class FrameworkTablesMessage
{
    public function __construct(private string $text)
    {
    }

    public function text(): string
    {
        return $this->text;
    }
}
