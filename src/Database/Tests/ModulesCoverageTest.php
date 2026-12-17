<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use Monolog\Level;
use Monolog\Logger;
use Ryra\Core\App;
use Ryra\Core\Cache\Drivers\DatabaseDriver as CacheDatabaseDriver;
use Ryra\Core\Cache\Marshallers\SerializeMarshaller;
use Ryra\Core\Config\Repository;
use Ryra\Core\Container\Container;
use Ryra\Core\Contracts\Pool\Pool as PoolContract;
use Ryra\Core\Contracts\Pool\PoolManager as PoolManagerContract;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DatabaseServiceProvider;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Jwt\Blacklist\DatabaseBlacklist;
use Ryra\Core\Jwt\Exception\JWTException;
use Ryra\Core\Jwt\Token;
use Ryra\Core\Log\Handlers\DatabaseHandler;
use Ryra\Core\Messenger\Envelope;
use Ryra\Core\Messenger\Serialization\PhpSerializer;
use Ryra\Core\Messenger\Stamp\StampInterface;
use Ryra\Core\Messenger\Transport\Database\DatabaseReceiver;
use Ryra\Core\Messenger\Transport\Database\DatabaseSender;
use Ryra\Core\Messenger\Transport\Database\JobTables;
use Ryra\Core\Pagination\Cursor;
use Ryra\Core\Pagination\CursorPaginator;
use Ryra\Core\Permission\HasPermission;
use Ryra\Core\Pool\PoolManager;
use Ryra\Core\RateLimit\Drivers\DatabaseDriver as RateLimitDatabaseDriver;
use Ryra\Core\Session\DatabaseSessionHandler;
use Ryra\Core\Translation\Loader\DatabaseLoader;
use Ryra\Core\Database\DatabaseManager;
use Swoole\Coroutine;

/**
 * Framework modules that store data through the database layer, on every
 * driver: session, log, permission, cursor pagination with a request, and the
 * remaining branches of cache / rate limit / JWT / queue / translations, plus
 * connection pooling and config-file wiring in DB.
 */
class ModulesCoverageTest extends DatabaseTestCase
{
    /** @var list<string> */
    private array $registered = [];

    protected function tearDown(): void
    {
        foreach ($this->registered as $id) {
            $this->forget(App::getInstance(), $id);
        }

        parent::tearDown();
    }

    private function register(string $id, object $service): void
    {
        $this->forget(App::getInstance(), $id);
        App::getInstance()->singleton($id, fn () => $service);
        $this->registered[] = $id;
    }

    private function forget(object $app, string $id): void
    {
        $reflection = new \ReflectionClass(Container::class);

        foreach (['bindings', 'singletionInstances', 'scopedInstances', 'aliases'] as $name) {
            if (!$reflection->hasProperty($name)) {
                continue;
            }

            $property = $reflection->getProperty($name);
            $value = $property->getValue($app);

            if (!is_array($value)) {
                continue;
            }

            unset($value[$id]);

            // bindings are grouped by lifetime: bindings['singleton'][$id].
            foreach ($value as $key => $entries) {
                if (is_array($entries)) {
                    unset($value[$key][$id]);
                }
            }

            $property->setValue($app, $value);
        }
    }

    /**
     * Run in a coroutine, then switch the PDO hooks off again: App configures
     * SWOOLE_HOOK_ALL, and a hooked pdo_pgsql cannot run outside a coroutine.
     */
    private function co(callable $callback): void
    {
        try {
            Coroutine\run($callback);
        } finally {
            \Swoole\Runtime::enableCoroutine(0);
            Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL]); // App's default: hooks inside coroutines only
        }
    }

    private function fakeRequest(array $query = []): object
    {
        return new class ($query) {
            public function __construct(private array $query)
            {
            }

            public function ip(): string
            {
                return '203.0.113.7';
            }

            public function header(string $name): ?string
            {
                return $name === 'User-Agent' ? str_repeat('UA', 300) : null;
            }

            public function query(string $key): mixed
            {
                return $this->query[$key] ?? null;
            }

            public function url(): string
            {
                return 'https://app.test/posts';
            }

            public function fullUrlWithQuery(array $query): string
            {
                return 'https://app.test/posts?'.http_build_query($query);
            }
        };
    }

    /* ------------------------------------------------------------------
     * Session
     * ---------------------------------------------------------------- */

    public function test_database_session_handler_lifecycle(): void
    {
        $this->register('request', $this->fakeRequest());
        $handler = new DatabaseSessionHandler(DB::connection(), 'sessions', 10, App::getInstance());

        $this->assertTrue($handler->open('', 'sid'));
        $this->assertSame('', $handler->read('missing'));
        $this->assertTrue($handler->write('abc', 'payload-1'));
        $this->assertTrue($handler->write('abc', 'payload-2 ✓'));
        $this->assertSame('payload-2 ✓', $handler->read('abc'));
        $this->assertTrue($handler->close());

        $row = DB::table('sessions')->where('id', 'abc')->first();
        $this->assertSame('203.0.113.7', $row['ip_address']);
        $this->assertSame(500, strlen($row['user_agent']));

        // Expired sessions read as empty.
        DB::table('sessions')->where('id', 'abc')->update(['last_activity' => time() - 3600]);
        $this->assertSame('', $handler->read('abc'));

        DB::table('sessions')->insert(['id' => 'other', 'payload' => 'x', 'last_activity' => time(), 'ip_address' => '', 'user_agent' => '']);
        $this->assertSame(1, $handler->gc(600));
        $this->assertTrue($handler->destroy('other'));
        $this->assertSame(0, DB::table('sessions')->count());
    }

    /* ------------------------------------------------------------------
     * Log handler
     * ---------------------------------------------------------------- */

    public function test_database_log_handler_writes_records(): void
    {
        $logger = new Logger('app', [new DatabaseHandler(Level::Info, true, 'app_logs')]);
        $logger->debug('ignored');
        $logger->warning('Disk {pct}% full', ['pct' => 93, 'host' => 'web-1', 'note' => 'tiếng việt']);

        $rows = DB::table('app_logs')->get()->all();
        $this->assertCount(1, $rows);
        $this->assertSame('Disk {pct}% full', $rows[0]['message']);
        $this->assertSame('app', $rows[0]['channel']);
        $this->assertSame(300, (int) $rows[0]['level']);
        $this->assertSame('WARNING', $rows[0]['level_name']);
        $this->assertSame(['pct' => 93, 'host' => 'web-1', 'note' => 'tiếng việt'], json_decode($rows[0]['context'], true));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $rows[0]['created_at']);

        // Another connection name.
        DB::addConnection('logs', static::connectionConfigFor());
        (new Logger('other', [new DatabaseHandler(Level::Debug, true, 'app_logs', 'logs')]))->info('second');
        $this->assertSame(1, DB::table('app_logs', 'logs')->where('channel', 'other')->count());
    }

    /* ------------------------------------------------------------------
     * Permission
     * ---------------------------------------------------------------- */

    public function test_has_permission_checks_once_per_permission(): void
    {
        $this->createTable('admins', ['id' => 'id', 'name' => 'string']);
        $this->createTable('admin_roles', ['admin_id' => 'int', 'role_id' => 'int']);
        $this->createTable('role_permissions', ['id' => 'int', 'permission_id' => 'string']);
        DB::table('admins')->insert([['id' => 1, 'name' => 'root'], ['id' => 2, 'name' => 'guest']]);
        DB::table('admin_roles')->insert(['admin_id' => 1, 'role_id' => 10]);
        DB::table('role_permissions')->insert(['id' => 10, 'permission_id' => 'posts.edit']);

        $admin = PermissionAdmin::find(1);
        $connection = DB::connection();
        $connection->enableQueryLog();

        $this->assertTrue($admin->can('posts.edit'));
        $this->assertTrue($admin->can('posts.edit'));
        $this->assertFalse($admin->can('posts.delete'));
        $this->assertCount(2, $connection->getQueryLog(), 'one query per distinct permission');
        $connection->disableQueryLog();

        $this->assertFalse(PermissionAdmin::find(2)->can('posts.edit'));
    }

    /* ------------------------------------------------------------------
     * Cursor pagination with a request
     * ---------------------------------------------------------------- */

    public function test_cursor_paginator_reads_the_request_and_serializes(): void
    {
        $this->createTable('posts', ['id' => 'id', 'title' => 'string']);
        foreach (range(1, 5) as $i) {
            DB::table('posts')->insert(['id' => $i, 'title' => 'P'.$i]);
        }

        $this->register('request', $this->fakeRequest());
        $first = DB::table('posts')->orderBy('id')->cursorPaginate(2);
        $this->assertSame(2, $first->getPerPage());
        $this->assertTrue($first->hasMorePages());
        $this->assertNull($first->previousCursor());

        $array = $first->toArray();
        $this->assertSame('https://app.test/posts', $array['path']);
        $this->assertSame(2, $array['per_page']);
        $this->assertNull($array['prev_cursor']);
        $this->assertNull($array['prev_page_url']);
        $this->assertSame('https://app.test/posts?cursor='.urlencode($array['next_cursor']), $array['next_page_url']);
        $this->assertSame($array, $first->jsonSerialize());
        $this->assertSame([1, 2], array_map(fn ($r) => (int) $r['id'], iterator_to_array($first)));

        // The next page cursor comes from the request.
        $this->register('request', $this->fakeRequest(['cursor' => $array['next_cursor']]));
        $second = DB::table('posts')->orderBy('id')->cursorPaginate(2);
        $this->assertSame([3, 4], array_map(fn ($r) => (int) $r['id'], $second->getData()->all()));
        $this->assertTrue($second->hasMorePages());
        $this->assertNotNull($second->previousCursor());

        // __call forwards to the collection and keeps the paginator.
        $this->assertSame($second, $second->map(fn ($r) => $r['title']));
        $this->assertSame(['P3', 'P4'], $second->getData()->all());

        // Last page: no next cursor.
        $last = DB::table('posts')->orderBy('id')->cursorPaginate(2, cursor: new Cursor(['id' => 4]));
        $this->assertSame([5], array_map(fn ($r) => (int) $r['id'], $last->getData()->all()));
        $this->assertFalse($last->hasMorePages());
        $this->assertNull($last->nextCursor());
        $this->assertNull($last->toArray()['next_page_url']);

        // Going back from a "previous" cursor always has pages after it.
        $back = DB::table('posts')->orderBy('id')->cursorPaginate(2, cursor: new Cursor(['id' => 3], false));
        $this->assertSame([1, 2], array_map(fn ($r) => (int) $r['id'], $back->getData()->all()));
        $this->assertTrue($back->hasMorePages());

        // An invalid cursor string in the request is ignored.
        $this->register('request', $this->fakeRequest(['cursor' => '!!not-base64!!']));
        $this->assertSame([1, 2], array_map(fn ($r) => (int) $r['id'], DB::table('posts')->orderBy('id')->cursorPaginate(2)->getData()->all()));

        // A request service that fails is treated as "no cursor".
        $this->register('request', new class {
            public function query(string $key): never
            {
                throw new \RuntimeException('no request in this context');
            }
        });
        $this->assertSame([1, 2], array_map(fn ($r) => (int) $r['id'], DB::table('posts')->orderBy('id')->cursorPaginate(2)->getData()->all()));

        $cursor = new Cursor(['id' => 7]);
        $this->assertSame($cursor->encode(), (string) $cursor);
        $this->assertNull(Cursor::fromEncoded(base64_encode('{"id":1}')), 'no direction flag');
        $this->assertNull(Cursor::fromEncoded('%%%'));
    }

    /* ------------------------------------------------------------------
     * Cache / rate limiter / JWT / queue / translations
     * ---------------------------------------------------------------- */

    public function test_cache_driver_expiry_paths_and_clear_without_prefix(): void
    {
        $cache = new CacheDatabaseDriver(DB::connection(), 'cache', new SerializeMarshaller());

        $this->assertSame('d', $cache->get('nope', 'd'));
        $this->assertSame([], $cache->getMultiple([]));

        $cache->set('fresh', 1);
        $cache->set('stale', 2);
        $cache->set('forever', 3, 0);
        DB::table('cache')->where('key', 'stale')->update(['lifetime' => 10, 'time' => time() - 60]);

        $this->assertSame(['fresh' => 1, 'stale' => 'x', 'forever' => 3], $cache->getMultiple(['fresh', 'stale', 'forever'], 'x'));
        $this->assertSame(0, DB::table('cache')->where('key', 'stale')->count(), 'expired rows are removed on read');

        $cache->set('stale2', 2);
        DB::table('cache')->where('key', 'stale2')->update(['lifetime' => 10, 'time' => time() - 60]);
        $this->assertFalse($cache->has('stale2'));
        $this->assertSame(0, DB::table('cache')->where('key', 'stale2')->count());
        $this->assertTrue($cache->has('fresh'));

        $this->assertTrue($cache->deleteMultiple(['fresh', 'missing']));
        $this->assertTrue($cache->deleteMultiple([]));
        $this->assertFalse($cache->has('fresh'));

        $this->assertTrue($cache->clear());
        $this->assertSame(0, DB::table('cache')->count());
    }

    public function test_rate_limiter_remaining_paths_with_fault_injection(): void
    {
        $limiter = new RateLimitDatabaseDriver(DB::connection());

        // ttl() of a window without expiry; getData() of an expired window.
        DB::table('rate_limits')->insert(['key' => 'rl:forever', 'value' => '1', 'expires_at' => 0]);
        $this->assertSame(-1, $limiter->ttl('forever'));
        $limiter->setData('old', ['a' => 1], 60);
        DB::table('rate_limits')->where('key', 'rl:old')->update(['expires_at' => time() - 1]);
        $this->assertNull($limiter->getData('old'));
        $this->assertSame(0, DB::table('rate_limits')->where('key', 'rl:old')->count());
        DB::table('rate_limits')->insert(['key' => 'rl:junk', 'value' => 'not json', 'expires_at' => time() + 60]);
        $this->assertNull($limiter->getData('junk'));

        // Another request creates the row between our SELECT and INSERT: the
        // insert is ignored and the second pass increments the new row.
        $connection = DB::connection();
        $busy = false;
        $insertAfterSelect = function (string $sql) use ($connection, &$busy): void {
            if ($busy || !str_contains($sql, 'select') || !str_contains($sql, 'rate_limits')) {
                return;
            }

            $busy = true;
            $connection->table('rate_limits')->insertOrIgnore(['key' => 'rl:race', 'value' => '5', 'expires_at' => time() + 60]);
            $busy = false;
        };
        $connection->listen($insertAfterSelect);

        $this->assertSame(6, $limiter->increment('race', 60));

        // If the row keeps vanishing (deleted right after every insert
        // attempt), the increment gives up with a clear error.
        $deleteAfterInsert = function (string $sql) use ($connection, &$busy): void {
            if ($busy || !str_contains(strtolower($sql), 'insert') || !str_contains($sql, 'rate_limits')) {
                return;
            }

            $busy = true;
            $connection->table('rate_limits')->where('key', 'rl:ghost')->delete();
            $busy = false;
        };
        $connection->listen($deleteAfterInsert);
        $connection->listen(function (string $sql) use ($connection, &$busy): void {
            if ($busy || !str_contains($sql, 'select') || !str_contains($sql, 'rate_limits')) {
                return;
            }

            $busy = true;
            $connection->table('rate_limits')->insertOrIgnore(['key' => 'rl:ghost', 'value' => '1', 'expires_at' => time() + 60]);
            $busy = false;
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to increment the rate limit counter for [rl:ghost].');
        $limiter->increment('ghost', 60);
    }

    public function test_jwt_blacklist_rejects_incomplete_tokens(): void
    {
        $blacklist = new DatabaseBlacklist(DB::connection());

        $this->assertFalse($blacklist->has(new Token([], ['exp' => time() + 60], 'raw')));

        try {
            $blacklist->add(new Token([], ['exp' => time() + 60], 'raw'));
            $this->fail('jti required');
        } catch (JWTException $e) {
            $this->assertSame('Token must have a JTI claim to be blacklisted.', $e->getMessage());
        }

        $this->expectException(JWTException::class);
        $this->expectExceptionMessage('Token must have an expiration time to be blacklisted.');
        $blacklist->add(new Token([], ['jti' => 'x'], 'raw'));
    }

    public function test_queue_round_trips_stamps_filters_queues_and_rejects_corrupted_payloads(): void
    {
        $config = new Repository();
        $config->set('messenger', ['default' => 'database', 'connections' => ['database' => ['queue' => 'default']]]);
        $this->register('config', $config);

        $manager = new DatabaseManager();
        $sender = new DatabaseSender($manager, new PhpSerializer());
        $receiver = new DatabaseReceiver($manager, new PhpSerializer());

        $sender->send((new Envelope(new ModulesJob('stamped'), [], [], false, 'database'))->addStamp(new ModulesTraceStamp('trace-1')));

        $this->assertNull($receiver->get(['other-queue']));
        $received = $receiver->get(['default']);
        $this->assertSame('stamped', $received->getBody()->name);
        $this->assertSame('trace-1', $received->getStamp(ModulesTraceStamp::class)->id);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Corrupted job payload.');
        JobTables::decode('***not base64***');
    }

    public function test_translation_loader_cache_paths(): void
    {
        $loader = new DatabaseLoader(DB::connection());
        $loader->addPath('/ignored', 'ns');

        $this->assertTrue($loader->set('vi', 'app', 'hi', 'Xin chào'));
        $this->assertTrue($loader->set('vi', 'web', 'hi', 'Chào'));
        $this->assertSame(['hi' => 'Xin chào'], $loader->load('vi', 'app'));

        $connection = DB::connection();
        $connection->enableQueryLog();
        $this->assertSame(['hi' => 'Xin chào'], $loader->load('vi', 'app'));
        $this->assertSame([], $connection->getQueryLog(), 'served from memory');
        $connection->disableQueryLog();

        $this->assertSame(0, $loader->import('vi', 'app', ['nested' => ['not' => 'a string'], 'n' => 5]));

        DB::table('translations')->where('key', 'hi')->update(['value' => 'Changed']);
        $loader->load('vi', 'web');
        $loader->clearCache('vi', 'app');
        $this->assertSame(['hi' => 'Changed'], $loader->load('vi', 'app'));
        DB::table('translations')->update(['value' => 'Again']);
        $loader->clearCache('vi');
        $this->assertSame(['hi' => 'Again'], $loader->load('vi', 'web'));
    }

    /* ------------------------------------------------------------------
     * DB: config file wiring and pooling paths
     * ---------------------------------------------------------------- */

    public function test_db_and_service_provider_configure_from_the_config_file(): void
    {
        $config = new Repository();
        $config->set('database', ['default' => 'from_file', 'connections' => ['from_file' => static::connectionConfigFor()]]);
        $this->register('config', $config);

        // DB reads config('database') lazily when nothing is configured.
        $this->resetStaticProperties(DB::class, ['configs', 'connections', 'dbPools', 'default']);
        $this->assertSame('from_file', DB::connection()->getName());

        // ... and ignores a config without connections.
        $config->set('database', ['default' => 'x']);
        $this->resetStaticProperties(DB::class, ['configs', 'connections', 'dbPools', 'default']);
        DB::addConnection('manual', static::connectionConfigFor());
        $this->assertSame('manual', DB::connection()->getName());

        $this->resetStaticProperties(DB::class, ['configs', 'connections', 'dbPools', 'default']);
        try {
            DB::connection();
            $this->fail('no usable config');
        } catch (\RuntimeException $e) {
            $this->assertSame('No database connection has been configured.', $e->getMessage());
        }

        // The provider ignores a malformed config and configures a valid one.
        $app = App::getInstance();
        $this->resetStaticProperties(DB::class, ['configs', 'connections', 'dbPools', 'default']);
        (new DatabaseServiceProvider($app))->boot();
        $this->assertSame([], (new \ReflectionProperty(DB::class, 'configs'))->getValue());
        $config->set('database', ['default' => 'prov', 'connections' => ['prov' => static::connectionConfigFor()]]);
        (new DatabaseServiceProvider($app))->boot();
        $this->assertSame(['prov'], array_keys((new \ReflectionProperty(DB::class, 'configs'))->getValue()));
        $this->assertSame('prov', DB::connection()->getName());

        // Without a config service the provider does nothing.
        $this->forget($app, 'config');
        $this->resetStaticProperties(DB::class, ['configs', 'connections', 'dbPools', 'default']);
        (new DatabaseServiceProvider($app))->boot();
        $this->assertSame([], (new \ReflectionProperty(DB::class, 'configs'))->getValue());

        // The shipped config file is valid for every SQL driver.
        $file = require __DIR__.'/../config.php';
        foreach (['mysql', 'pgsql', 'sqlite'] as $driver) {
            $this->assertSame($driver, $file['connections'][$driver]['driver']);
        }
        $this->assertArrayHasKey($file['default'], $file['connections']);

        // ... and connects to the server under test with its own options.
        $shipped = $file['connections'][$this->driver()];
        $test = static::connectionConfigFor();
        $merged = array_merge($shipped, array_intersect_key($test, array_flip(['host', 'port', 'database', 'username', 'password'])));
        unset($merged['pool']);
        if ($this->driver() === 'sqlite') {
            $merged['database'] = $test['database'];
            $merged['journal_mode'] = 'DELETE';
        }
        DB::addConnection('shipped', $merged);
        $this->assertSame(1, (int) DB::connection('shipped')->selectOne('select 1 as one')['one']);
    }

    public function test_coroutine_connections_are_released_and_purged(): void
    {
        if (!class_exists(Coroutine::class)) {
            $this->markTestSkipped('Swoole is required.');
        }

        $manager = new PoolManager();
        $this->register('pool', $manager);
        $config = static::connectionConfigFor();
        DB::addConnection('pooled', $config + ['pool' => ['min_connections' => 0, 'max_connections' => 2, 'wait_timeout' => 1.0, 'heartbeat' => -1, 'max_idle_time' => 60.0]]);
        DB::addConnection('plain', $config);
        // A separate name: DB::purge($name) drops that name in every coroutine.
        DB::addConnection('plain_purged', $config);

        $events = [];
        $this->co(function () use (&$events, $manager): void {
            // Purging a pooled connection inside the coroutine returns it to
            // the pool; the end-of-coroutine release then finds nothing to do.
            $pooled = DB::connection('pooled');
            $events[] = $manager->has('_db:pooled');
            DB::purge('pooled');
            $events[] = $manager->has('_db:pooled');

            // A plain connection opened in a coroutine is closed when it ends,
            // unless it was purged (and replaced) first.
            Coroutine::create(function () use (&$events): void {
                $plain = DB::connection('plain');
                $plain->pdo();
                $events[] = $plain;
            });

            Coroutine::create(function (): void {
                DB::connection('plain_purged')->pdo();
                DB::purge('plain_purged');
            });
        });

        $this->assertSame([true, false], array_slice($events, 0, 2));
        $this->assertFalse($events[2]->isConnected(), 'closed when its coroutine ended');

        // A "pool" section without a pool service: a direct connection.
        $this->forget(App::getInstance(), 'pool');
        $direct = null;
        $this->co(function () use (&$direct): void {
            $direct = DB::connection('pooled');
            $direct->pdo();
        });
        $this->assertInstanceOf(Connection::class, $direct);

        // A pool that hands out something else is an error.
        $this->register('pool', new ModulesBrokenPoolManager());
        DB::addConnection('broken', $config + ['pool' => ['max_connections' => 1]]);
        $error = null;
        $this->co(function () use (&$error): void {
            try {
                DB::connection('broken');
            } catch (\RuntimeException $e) {
                $error = $e->getMessage();
            }
        });
        $this->assertSame('Database connection pool [_db:broken] did not return a Connection instance.', $error);
    }
}

#[Table('admins')]
class PermissionAdmin extends Model
{
    use HasPermission;
}

final class ModulesJob
{
    public function __construct(public readonly string $name)
    {
    }
}

final class ModulesTraceStamp implements StampInterface
{
    public function __construct(public readonly string $id)
    {
    }
}

final class ModulesBrokenPoolManager implements PoolManagerContract
{
    private bool $registered = false;

    public function register(string $name, \Ryra\Core\Contracts\Pool\ConnectionFactory $connectionFactory, \Ryra\Core\Contracts\Pool\PoolOption|array $options): void
    {
        $this->registered = true;
    }

    public function has(string $name): bool
    {
        return $this->registered;
    }

    public function get(string $name): ?PoolContract
    {
        return new class implements PoolContract {
            public function get(): object
            {
                return new \stdClass();
            }

            public function release(object $connection): void
            {
            }

            public function getConnectionsInChannel(): int
            {
                return 0;
            }

            public function getCurrentConnections(): int
            {
                return 0;
            }

            public function flush(): void
            {
            }
        };
    }

    public function release(string $name, object $connection): void
    {
    }

    public function remove(string $name): void
    {
        $this->registered = false;
    }
}
