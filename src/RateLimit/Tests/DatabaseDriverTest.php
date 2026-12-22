<?php

namespace Ryra\Core\RateLimit\Tests;

use Ryra\Core\Database\DB;
use Ryra\Core\Database\Tests\DatabaseTestCase;
use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;
use Ryra\Core\RateLimit\Drivers\DatabaseDriver;

/**
 * On the database of DB_TEST_DRIVER (sqlite by default; mysql and pgsql with a server).
 */
class DatabaseDriverTest extends DatabaseTestCase
{
    use RateLimitBehaviour;

    protected function limitDriver(): RateLimiterDriverInterface
    {
        return new DatabaseDriver(DB::connection());
    }

    /**
     * By connection name, as the manager builds it: each coroutine races with its own connection.
     */
    protected function concurrentDriver(): RateLimiterDriverInterface
    {
        if (static::driverUnderTest() === 'sqlite') {
            $this->markTestSkipped('An in-memory SQLite database is private to one connection: nothing to race.');
        }

        return new DatabaseDriver();
    }

    public function test_a_connection_name_is_resolved_at_each_call(): void
    {
        $driver = new DatabaseDriver(null, 'rate_limits', 'named:');
        $driver->increment('k', 60);

        $this->assertSame('1', (string) DB::table('rate_limits')->where('key', 'named:k')->value('value'));
    }

    public function test_a_row_without_expiry(): void
    {
        $driver = $this->limitDriver();
        DB::table('rate_limits')->insert(['key' => 'rl:forever', 'value' => '1', 'expires_at' => 0]);

        $this->assertSame(-1, $driver->ttl('forever'));
        $this->assertSame(2, $driver->increment('forever', 60));
    }

    public function test_prune_deletes_only_expired_rows(): void
    {
        $driver = $this->limitDriver();
        DB::table('rate_limits')->insert([
            ['key' => 'rl:old', 'value' => '1', 'expires_at' => time() - 1],
            ['key' => 'rl:new', 'value' => '1', 'expires_at' => time() + 60],
            ['key' => 'rl:forever', 'value' => '1', 'expires_at' => 0],
        ]);

        $this->assertSame(1, $driver->prune());
        $this->assertSame(['rl:forever', 'rl:new'], DB::table('rate_limits')->orderBy('key')->pluck('key')->all());
    }

    /**
     * Another request deletes the row each time, right after we made sure it exists.
     */
    private function ghostRow(): void
    {
        $connection = DB::connection();
        $busy       = false;
        $connection->listen(function (string $sql) use ($connection, &$busy): void {
            if ($busy || !str_contains($sql, 'rate_limits')) {
                return;
            }

            $busy = true;
            if (str_contains(strtolower($sql), 'insert')) {
                $connection->table('rate_limits')->where('key', 'rl:ghost')->delete();
            }
            $busy = false;
        });
    }

    public function test_increment_gives_up_when_the_row_cannot_be_inserted(): void
    {
        $driver = $this->limitDriver();
        $this->ghostRow();

        $this->expectExceptionMessage('Unable to lock the rate limit row for [rl:ghost].');
        $driver->increment('ghost', 60);
    }

    public function test_a_value_that_is_not_json_counts_as_missing(): void
    {
        $driver = $this->limitDriver();
        DB::table('rate_limits')->insert(['key' => 'rl:junk', 'value' => 'not json', 'expires_at' => time() + 60]);

        $this->assertSame('seen null', $driver->update('junk', 60, fn (?array $data) => [['a' => 1], $data === null ? 'seen null' : 'seen data']));
        $this->assertSame(['a' => 1], $driver->getData('junk'));
    }

    public function test_update_gives_up_when_the_row_cannot_be_inserted(): void
    {
        $driver = $this->limitDriver();

        $this->ghostRow();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to lock the rate limit row for [rl:ghost].');
        $driver->update('ghost', 60, static fn () => [['a' => 1], null]);
    }
}
