<?php

declare(strict_types=1);

namespace Ryra\Core\Session\Tests;

use Ryra\Core\App;
use Ryra\Core\Database\DatabaseManager;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Tests\DatabaseTestCase;
use Ryra\Core\Session\DatabaseSessionHandler;
use Ryra\Core\Session\Session;

final class DatabaseSessionHandlerTest extends DatabaseTestCase
{
    use InteractsWithSession;

    private const ID = 'abcdefghijabcdefghijabcdefghijabcdefghij';

    private DatabaseSessionHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootSession();
        $this->newRequest(headers: ['user-agent' => \str_repeat('UA', 300)]);
        $this->handler = new DatabaseSessionHandler(DB::connection(), 'sessions', 10, App::getInstance());
    }

    protected function tearDown(): void
    {
        $this->shutdownSession();
        parent::tearDown();
    }

    private function age(string $id, int $seconds): void
    {
        DB::table('sessions')->where('id', $id)->update(['last_activity' => \time() - $seconds]);
    }

    public function test_the_table_is_created_and_the_payload_is_updated_in_place(): void
    {
        $this->assertTrue($this->handler->open('', 'sid'));
        $this->assertSame('', $this->handler->read('a'));
        $this->assertTrue($this->handler->write('a', 'one'));
        $this->assertTrue($this->handler->write('a', 'two ✓'));
        $this->assertSame('two ✓', $this->handler->read('a'));
        $this->assertTrue($this->handler->close());

        $this->assertSame(1, DB::table('sessions')->count());
        $row = DB::table('sessions')->where('id', 'a')->first();
        $this->assertSame('203.0.113.7', $row['ip_address']);
        $this->assertSame(\str_repeat('UA', 250), $row['user_agent']);
        $this->assertEqualsWithDelta(\time(), (int) $row['last_activity'], 2);
    }

    public function test_a_request_without_user_agent(): void
    {
        $this->newRequest();
        $this->handler->write('a', 'x');

        $this->assertSame('', DB::table('sessions')->where('id', 'a')->first()['user_agent']);
    }

    public function test_an_expired_session_reads_as_empty(): void
    {
        $this->handler->write('a', 'x');
        $this->age('a', 590);
        $this->assertSame('x', $this->handler->read('a'));

        $this->age('a', 610);
        $this->assertSame('', $this->handler->read('a'));
    }

    public function test_destroy_deletes_one_session(): void
    {
        $this->handler->write('a', 'x');
        $this->handler->write('b', 'y');

        $this->assertTrue($this->handler->destroy('a'));
        $this->assertSame('', $this->handler->read('a'));
        $this->assertSame('y', $this->handler->read('b'));
    }

    public function test_gc_deletes_only_old_sessions(): void
    {
        foreach (['old', 'new'] as $id) {
            $this->handler->write($id, $id);
        }
        $this->age('old', 601);
        $this->age('new', 590);

        $this->assertSame(1, $this->handler->gc(600));
        $this->assertSame('new', $this->handler->read('new'));
        $this->assertSame(1, DB::table('sessions')->count());
    }

    public function test_the_database_driver_through_the_middleware(): void
    {
        $this->configure(['driver' => 'database', 'table' => 'web_sessions', 'lottery' => [1, 1]]);
        App::getInstance()->singleton('database', static fn () => new DatabaseManager());

        $id = $this->sessionId($this->visit(
            $this->newRequest(),
            static fn (Session $session) => $session->put('name', 'tiếng việt'),
        ));

        $this->visit(
            $this->newRequest(['sid' => $id]),
            fn (Session $session) => $this->assertSame('tiếng việt', $session->get('name')),
        );
        $this->assertSame([], $this->logged);
        $this->assertSame(1, DB::table('web_sessions')->count());
    }

    public function test_the_configured_connection_is_used(): void
    {
        DB::addConnection('web', static::connectionConfigFor());
        $this->configure(['driver' => 'database', 'connection' => 'web', 'table' => 'web_sessions']);
        App::getInstance()->singleton('database', static fn () => new DatabaseManager());
        $this->visit($this->newRequest());

        $this->assertSame(1, DB::table('web_sessions', 'web')->count());
    }

    /**
     * serialize() writes NUL bytes for private properties, and strings may hold any byte.
     * A TEXT column cannot hold both on PostgreSQL and MySQL.
     */
    public function test_any_php_value_can_be_stored(): void
    {
        $value = ['date' => new PrivateValue('x'), 'bytes' => "\xff\x00"];
        $session = new Session('sid', $this->handler, self::ID);
        $session->start();
        $session->put('value', $value);
        $session->save();

        $session = new Session('sid', $this->handler, self::ID);
        $session->start();
        $this->assertEquals($value, $session->get('value'));
    }

    public function test_destroy_before_the_table_exists(): void
    {
        $this->assertTrue($this->handler->destroy('a'));
    }

    public function test_an_active_session_does_not_expire_when_its_data_does_not_change(): void
    {
        $visit = function (): void {
            $session = new Session('sid', $this->handler, self::ID);
            $session->start();
            $session->save();
        };
        $visit();
        $visit();
        $visit();

        $this->age(self::ID, 500);
        $visit();

        $row = DB::table('sessions')->where('id', self::ID)->first();
        $this->assertEqualsWithDelta(\time(), (int) $row['last_activity'], 2);
    }

    public function test_text_payloads_stay_readable_and_old_rows_still_work(): void
    {
        $this->handler->write('a', 'tiếng việt');
        $this->assertSame('tiếng việt', DB::table('sessions')->where('id', 'a')->first()['payload']);

        foreach (['base64:abc', "nul\0", "\xff"] as $data) {
            $this->handler->write('a', $data);
            $this->assertSame($data, $this->handler->read('a'));
            $this->assertStringStartsWith('base64:', DB::table('sessions')->where('id', 'a')->first()['payload']);
        }
    }

    public function test_touch_changes_one_session_and_never_creates_one(): void
    {
        $this->handler->write('a', 'x');
        $this->handler->write('b', 'y');
        $this->age('a', 500);
        $this->age('b', 500);

        $this->assertTrue($this->handler->touch('a'));
        $this->assertTrue($this->handler->touch('missing'));
        $this->assertSame(1, $this->handler->gc(400));
        $this->assertSame('x', $this->handler->read('a'));
        $this->assertSame(1, DB::table('sessions')->count());
    }

    public function test_reading_a_session_close_to_its_end_keeps_it_alive(): void
    {
        $this->handler->write('a', 'x');
        $idle = fn (): int => \time() - (int) DB::table('sessions')->where('id', 'a')->first()['last_activity'];

        $this->age('a', 290);
        $this->handler->read('a');
        $this->assertGreaterThanOrEqual(290, $idle(), 'no useless query');

        $this->age('a', 590);
        $this->assertSame('x', $this->handler->read('a'));
        $this->assertLessThan(5, $idle());
    }

    public function test_a_revoked_session_cannot_be_read_touched_or_written(): void
    {
        $this->handler->write('a', 'x');
        $this->assertFalse($this->handler->isRevoked('a'));
        $this->assertFalse($this->handler->isRevoked('missing'));

        $this->assertTrue($this->handler->revoke('a'));
        $this->assertTrue($this->handler->isRevoked('a'));
        $this->assertSame('', $this->handler->read('a'));
        $this->assertFalse($this->handler->touch('a'));
        $this->assertFalse($this->handler->write('a', 'back again'));
        $this->assertSame('', $this->handler->read('a'));
        $this->assertTrue($this->handler->write('b', 'y'), 'other sessions still work');

        $row = DB::table('sessions')->where('id', 'a')->first();
        $this->assertEqualsWithDelta(\time() - 600 + 60, (int) $row['last_activity'], 2, 'expires in 60 seconds');
    }

    public function test_an_id_can_be_used_again_after_the_revoked_time(): void
    {
        $this->handler->revoke('a');
        $this->age('a', 601);

        $this->assertFalse($this->handler->isRevoked('a'));
        $this->assertSame('', $this->handler->read('a'));
        $this->assertTrue($this->handler->write('a', 'x'));
        $this->assertSame('x', $this->handler->read('a'));
    }

    public function test_the_same_payload_can_be_written_twice_in_a_second(): void
    {
        foreach ([1, 2, 3] as $ignored) {
            $this->assertTrue($this->handler->write('a', 'x'));
            $this->assertTrue($this->handler->touch('a'));
        }
        $this->assertSame('x', $this->handler->read('a'));
    }

    /**
     * MySQL reports 0 changed rows for an identical payload, so write() looks at the row; a logout may
     * happen right after that look.
     */
    public function test_a_logout_between_the_queries_of_a_write_wins(): void
    {
        $handler = new class (DB::connection(), 'sessions', 10, App::getInstance()) extends DatabaseSessionHandler {
            public bool $logout = false;

            protected function updateActive(string $sessionId, array $values): bool
            {
                if (!$this->logout) {
                    return parent::updateActive($sessionId, $values);
                }
                static $calls = 0;
                if ($calls++ === 0) {
                    return false;
                }
                $this->revoke($sessionId);

                return parent::updateActive($sessionId, $values);
            }
        };
        $handler->write('a', 'x');
        $handler->logout = true;

        $this->assertFalse($handler->write('a', 'x'));
        $this->assertTrue($handler->isRevoked('a'));
    }
}

final class PrivateValue
{
    public function __construct(private string $value)
    {
    }
}
