<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use ReflectionClass;
use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DatabaseManager;
use Ryra\Core\Database\DB;
use Ryra\Core\Messenger\Envelope;
use Ryra\Core\Messenger\Serialization\PhpSerializer;
use Ryra\Core\Messenger\Stamp\TransportMessageIdStamp;
use Ryra\Core\Messenger\Transport\Database\DatabaseReceiver;
use Ryra\Core\Messenger\Transport\Database\DatabaseSender;
use Ryra\Core\Pool\PoolManager;
use Ryra\Core\RateLimit\Drivers\DatabaseDriver as RateLimitDatabaseDriver;
use Swoole\Coroutine;
use Swoole\Runtime;

/**
 * Real concurrency against MySQL / MariaDB / PostgreSQL: several Swoole
 * coroutines, each with its own pooled connection, race on the same rows.
 *
 * SQLite is skipped: an in-memory database is private to one connection,
 * so pooled connections would not share any table, and a file database
 * serializes every writer with one file lock (there is nothing to race).
 */
class ConcurrencyTest extends DatabaseTestCase
{
    private PoolManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->driver() === 'sqlite') {
            $this->markTestSkipped('SQLite has no concurrent writers to race (see class docblock).');
        }

        if (!class_exists(Coroutine::class)) {
            $this->markTestSkipped('Swoole coroutine extension is required.');
        }

        $this->manager = new PoolManager();
        $app = App::getInstance();
        $this->forget($app, 'pool');
        $app->singleton('pool', fn () => $this->manager);

        DB::configure([
            $this->driver() => static::connectionConfigFor(),
            'pooled' => static::connectionConfigFor() + [
                'pool' => [
                    'min_connections' => 1,
                    'max_connections' => 6,
                    'wait_timeout' => 5.0,
                    'heartbeat' => -1,
                    'max_idle_time' => 60.0,
                ],
            ],
        ], $this->driver());

    }

    protected function tearDown(): void
    {
        if (isset($this->manager)) {
            // getHookFlags() reports App's configured flags (ALL) even when
            // no hook is active, so "restoring" them would turn hooks on for
            // the main context; switch them off instead.
            Runtime::enableCoroutine(0);
            Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL]); // App's default: hooks inside coroutines only
            DB::purge('pooled');
            $this->forget(App::getInstance(), 'pool');
            $this->forget(App::getInstance(), 'config');
        }

        parent::tearDown();
    }

    /**
     * @param list<callable> $workers
     */
    private function race(array $workers): void
    {
        $errors = [];

        // Without the hook PDO calls block the whole thread and nothing races.
        // It is enabled only for the race: a hooked pdo_pgsql cannot connect
        // outside a coroutine ("API must be called in the coroutine").
        Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

        try {
            $this->runWorkers($workers, $errors);
        } finally {
            // getHookFlags() reports App's configured flags (ALL) even when
            // no hook is active, so "restoring" them would turn hooks on for
            // the main context; switch them off instead.
            Runtime::enableCoroutine(0);
            Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL]); // App's default: hooks inside coroutines only
        }

        if ($errors !== []) {
            throw $errors[0];
        }
    }

    /**
     * @param list<callable> $workers
     * @param list<\Throwable> $errors
     */
    private function runWorkers(array $workers, array &$errors): void
    {
        Coroutine\run(function () use ($workers, &$errors): void {
            $wg = new Coroutine\WaitGroup();

            foreach ($workers as $worker) {
                $wg->add();
                Coroutine::create(function () use ($worker, $wg, &$errors): void {
                    try {
                        $worker();
                    } catch (\Throwable $e) {
                        $errors[] = $e;
                    } finally {
                        $wg->done();
                    }
                });
            }

            $wg->wait(30);
        });
    }

    public function test_concurrent_rate_limit_increments_are_never_lost(): void
    {
        // Create the table once, outside the race.
        new RateLimitDatabaseDriver(DB::connection());

        $seen = [];
        $connections = [];
        $workers = [];

        for ($w = 0; $w < 6; $w++) {
            $workers[] = function () use (&$seen, &$connections): void {
                $connection = DB::connection('pooled');
                $connections[spl_object_id($connection)] = true;
                $limiter = new RateLimitDatabaseDriver($connection);

                for ($i = 0; $i < 10; $i++) {
                    $seen[] = $limiter->increment('race', 60);
                }
            };
        }

        $this->race($workers);

        $this->assertGreaterThan(1, count($connections), 'the workers must use separate connections');
        sort($seen);
        // Every increment saw a distinct counter value: 1..60, none lost or repeated.
        $this->assertSame(range(1, 60), $seen);
        $this->assertSame('60', (string) DB::table('rate_limits')->where('key', 'rl:race')->value('value'));
    }

    public function test_concurrent_queue_workers_claim_each_job_exactly_once(): void
    {
        $app = App::getInstance();
        $config = new Repository();
        $config->set('messenger', ['default' => 'database', 'connections' => ['database' => ['queue' => 'default']]]);
        $app->singleton('config', fn () => $config);

        $sender = new DatabaseSender(new DatabaseManager(), new PhpSerializer());

        for ($i = 1; $i <= 30; $i++) {
            $sender->send(new Envelope(new ConcurrencyJob($i), [], [], false, 'database'));
        }

        DB::setDefault('pooled');
        $claimed = [];
        $workers = [];

        for ($w = 0; $w < 5; $w++) {
            $workers[] = function () use (&$claimed): void {
                $receiver = new DatabaseReceiver(new DatabaseManager(), new PhpSerializer());

                while (($envelope = $receiver->get()) !== null) {
                    $claimed[] = $envelope->getBody()->n;
                    Coroutine::sleep(0.001);
                    $receiver->ack($envelope);
                    $this->assertNotNull($envelope->getStamp(TransportMessageIdStamp::class));
                }
            };
        }

        $this->race($workers);
        DB::setDefault($this->driver());

        sort($claimed);
        $this->assertSame(range(1, 30), $claimed);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_deadlocked_transaction_is_detected_and_retried(): void
    {
        $this->createTable('accounts', ['id' => 'id', 'balance' => 'int']);
        DB::table('accounts')->insert([['id' => 1, 'balance' => 0], ['id' => 2, 'balance' => 0]]);

        if ($this->driver() === 'pgsql') {
            // Detect the deadlock quickly (default 1s).
            DB::connection()->statement("select set_config('deadlock_timeout', '100ms', false)");
        }

        $attempts = 0;
        $transfer = function (int $first, int $second) use (&$attempts): void {
            DB::connection('pooled')->transaction(function (Connection $c) use ($first, $second, &$attempts): void {
                $attempts++;
                $c->table('accounts')->where('id', $first)->increment('balance');
                Coroutine::sleep(0.2);
                $c->table('accounts')->where('id', $second)->increment('balance');
            }, 3);
        };

        $this->race([
            fn () => $transfer(1, 2),
            fn () => $transfer(2, 1),
        ]);

        // One transaction was chosen as deadlock victim and ran again.
        $this->assertGreaterThanOrEqual(3, $attempts);
        $this->assertSame(
            [2, 2],
            DB::table('accounts')->orderBy('id')->pluck('balance')->map(fn ($v) => (int) $v)->all(),
        );
    }

    public function test_lock_for_update_serializes_read_modify_write(): void
    {
        $this->createTable('stock', ['id' => 'id', 'qty' => 'int']);
        DB::table('stock')->insert(['id' => 1, 'qty' => 10]);

        $sold = 0;
        $workers = [];

        for ($w = 0; $w < 6; $w++) {
            $workers[] = function () use (&$sold): void {
                for ($i = 0; $i < 3; $i++) {
                    DB::connection('pooled')->transaction(function (Connection $c) use (&$sold): void {
                        $qty = (int) $c->table('stock')->where('id', 1)->lockForUpdate()->value('qty');
                        Coroutine::sleep(0.001);

                        if ($qty > 0) {
                            $c->table('stock')->where('id', 1)->update(['qty' => $qty - 1]);
                            $sold++;
                        }
                    }, 3);
                }
            };
        }

        $this->race($workers);

        // 18 attempts on 10 items: exactly 10 sold, never oversold.
        $this->assertSame(10, $sold);
        $this->assertSame(0, (int) DB::table('stock')->where('id', 1)->value('qty'));
    }

    private function forget(object $app, string $id): void
    {
        $reflection = new ReflectionClass($app);

        foreach (['bindings', 'singletionInstances'] as $name) {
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
}

final class ConcurrencyJob
{
    public function __construct(public readonly int $n)
    {
    }
}
