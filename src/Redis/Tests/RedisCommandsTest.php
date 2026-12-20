<?php

namespace Ryra\Core\Redis\Tests;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Ryra\Core\Redis\Connections\Connection;
use Throwable;

/**
 * Exact results of the commands. They must be the same on both clients.
 */
class RedisCommandsTest extends RedisTestCase
{
    private Connection $redis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redis = $this->connect();
    }

    private function assertRefused(string $message, callable $command): void
    {
        try {
            $command();
        } catch (Throwable $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            return;
        }

        $this->fail("Redis refused the command, but nothing was thrown: $message");
    }

    // ==================== Strings ====================

    public static function setOptions(): array
    {
        return [
            'seconds' => [60, 60],
            'numeric string' => ['60', 60],
            'pair' => [['EX' => 60], 60],
            'lower case' => [['ex' => 60], 60],
            'list' => [['EX', 60], 60],
            'list with flag' => [['NX', 'EX', 60], 60],
            'pair with flag' => [['nx', 'ex' => 60], 60],
            'flag as pair' => [['NX' => true, 'EX' => 60], 60],
            'disabled flag' => [['XX' => false, 'EX' => 60], 60],
            'milliseconds' => [['PX' => 60_000], 60],
            'milliseconds in a list' => [['PX', 60_000], 60],
            'one second' => [1, 1],
            'only a flag' => ['NX', -1],
            'nothing' => [[], -1],
            'null' => [null, -1],
        ];
    }

    #[DataProvider('setOptions')]
    public function test_set_options(mixed $options, int $ttl): void
    {
        $this->assertTrue($this->redis->set('k', 'v', $options));
        $this->assertSame('v', $this->redis->get('k'));
        $this->assertEqualsWithDelta($ttl, $this->redis->ttl('k'), $ttl > 0 ? 5 : 0);
    }

    public function test_set_with_a_timestamp(): void
    {
        foreach (['EXAT' => time() + 60, 'PXAT' => (time() + 60) * 1000] as $option => $timestamp) {
            foreach ([[$option => $timestamp], [$option, $timestamp]] as $options) {
                $this->redis->set('k', 'v', $options);
                $this->assertEqualsWithDelta(60, $this->redis->ttl('k'), 5);
            }
        }
    }

    public function test_set_conditions(): void
    {
        $this->assertFalse($this->redis->set('k', 'v', 'XX'));
        $this->assertTrue($this->redis->set('k', 'v', ['NX', 'EX' => 60]));
        $this->assertFalse($this->redis->set('k', 'other', ['NX', 'EX' => 60]));
        $this->assertTrue($this->redis->set('k', 'new', ['XX', 'KEEPTTL']));
        $this->assertSame('new', $this->redis->get('k'));
        $this->assertGreaterThan(50, $this->redis->ttl('k'));
    }

    public static function badSetOptions(): array
    {
        return [
            'unknown' => [['FOO' => 1], 'Invalid SET option [FOO].'],
            'unknown flag' => ['foo', 'Invalid SET option [FOO].'],
            'zero' => [0, 'Invalid SET option [EX].'],
            'not a number' => [['EX' => 'soon'], 'Invalid SET option [EX].'],
            'value missing' => [['NX', 'EX'], 'SET option [EX] needs a value.'],
        ];
    }

    #[DataProvider('badSetOptions')]
    public function test_bad_set_options_are_refused(mixed $options, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $this->redis->set('k', 'v', $options);
    }

    public function test_strings(): void
    {
        $this->assertTrue($this->redis->setex('k', 60, '1'));
        $this->assertFalse($this->redis->setnx('k', '2'));
        $this->assertTrue($this->redis->setnx('n', '2'));
        $this->assertTrue($this->redis->persist('k'));
        $this->assertFalse($this->redis->persist('k'));
        $this->assertTrue($this->redis->expire('k', 60));
        $this->assertFalse($this->redis->expire('missing', 60));
        $this->assertTrue($this->redis->pexpire('k', 60_000));
        $this->assertGreaterThan(50_000, $this->redis->pttl('k'));
        $this->assertSame(-2, $this->redis->ttl('missing'));
        $this->assertTrue($this->redis->mset(['a' => '1', 'b' => '']));
        $this->assertSame(['1', null, ''], $this->redis->mget(['x' => 'a', 'y' => 'missing', 'z' => 'b']));
        $this->assertSame([], $this->redis->mget([]));
        $this->assertSame(2, $this->redis->incr('a'));
        $this->assertSame(7, $this->redis->incrby('a', 5));
        $this->assertSame(6, $this->redis->decr('a'));
        $this->assertSame(4, $this->redis->decrby('a', 2));
        $this->assertSame(4.5, $this->redis->incrbyfloat('a', 0.5));
        $this->assertSame(5, $this->redis->append('a', 'xy'));
        $this->assertSame(5, $this->redis->strlen('a'));
        $this->assertTrue($this->redis->exists('a'));
        $this->assertFalse($this->redis->exists('missing'));
        $this->assertSame(2, $this->redis->del('a', 'b', 'missing'));
        $this->assertSame(0, $this->redis->del());
    }

    public function test_types(): void
    {
        $this->redis->set('string', '1');
        $this->redis->sadd('set', '1');
        $this->redis->rpush('list', '1');
        $this->redis->zadd('zset', 1, '1');
        $this->redis->hset('hash', 'f', '1');
        $this->raw($this->redis, 'XADD', 'stream', '*', 'f', '1');

        foreach (['string', 'set', 'list', 'zset', 'hash', 'stream'] as $type) {
            $this->assertSame($type, $this->redis->type($type));
        }

        $this->assertSame('none', $this->redis->type('missing'));
    }

    public function test_rename(): void
    {
        $this->redis->mset(['a' => '1', 'b' => '2']);
        $this->assertFalse($this->redis->renamenx('a', 'b'));
        $this->assertTrue($this->redis->renamenx('a', 'c'));
        $this->assertTrue($this->redis->rename('c', 'b'));
        $this->assertSame('1', $this->redis->get('b'));
    }

    // ==================== Hashes ====================

    public function test_hashes(): void
    {
        $this->assertSame(1, $this->redis->hset('h', 'f', '1'));
        $this->assertSame(0, $this->redis->hset('h', 'f', '2'));
        $this->assertSame('2', $this->redis->hget('h', 'f'));
        $this->assertNull($this->redis->hget('h', 'missing'));
        $this->assertTrue($this->redis->hmset('h', ['g' => '', 'n' => '5']));
        $this->assertSame(['f' => '2', 'missing' => null, 'g' => ''], $this->redis->hmget('h', ['f', 'missing', 'g']));
        $this->assertSame([], $this->redis->hmget('h', []));
        $this->assertSame(['f' => '2', 'g' => '', 'n' => '5'], $this->redis->hgetall('h'));
        $this->assertSame([], $this->redis->hgetall('missing'));
        $this->assertSame(['f', 'g', 'n'], $this->redis->hkeys('h'));
        $this->assertSame(['2', '', '5'], $this->redis->hvals('h'));
        $this->assertSame(3, $this->redis->hlen('h'));
        $this->assertTrue($this->redis->hexists('h', 'f'));
        $this->assertFalse($this->redis->hexists('h', 'missing'));
        $this->assertFalse($this->redis->hsetnx('h', 'f', '9'));
        $this->assertTrue($this->redis->hsetnx('h', 'x', '9'));
        $this->assertSame(8, $this->redis->hincrby('h', 'n', 3));
        $this->assertSame(8.5, $this->redis->hincrbyfloat('h', 'n', 0.5));
        $this->assertSame(2, $this->redis->hdel('h', 'f', 'g', 'missing'));
        $this->assertSame(0, $this->redis->hdel('h'));
    }

    // ==================== Lists ====================

    public function test_lists(): void
    {
        $this->assertSame(2, $this->redis->rpush('l', 'b', 'a'));
        $this->assertSame(4, $this->redis->lpush('l', 'a', 'x'));
        $this->assertSame(['x', 'a', 'b', 'a'], $this->redis->lrange('l', 0, -1));
        $this->assertSame(1, $this->redis->lrem('l', -1, 'a'));
        $this->assertSame(['x', 'a', 'b'], $this->redis->lrange('l', 0, -1));
        $this->assertTrue($this->redis->lset('l', 0, 'y'));
        $this->assertSame('y', $this->redis->lindex('l', 0));
        $this->assertNull($this->redis->lindex('l', 9));
        $this->assertSame(3, $this->redis->llen('l'));
        $this->assertSame('y', $this->redis->lpop('l'));
        $this->assertSame('b', $this->redis->rpop('l'));
        $this->assertNull($this->redis->lpop('missing'));
        $this->assertNull($this->redis->rpop('missing'));
        $this->assertSame([], $this->redis->lrange('missing', 0, -1));
    }

    public function test_blocking_pop(): void
    {
        $this->redis->rpush('l', 'a', 'b');
        $this->assertSame(['l', 'a'], $this->redis->blpop(['other', 'l'], 1));
        $this->assertSame(['l', 'b'], $this->redis->brpop(['l'], 1));
    }

    public function test_blocking_pop_waits_less_than_a_second(): void
    {
        $start = microtime(true);
        $this->assertNull($this->redis->blpop(['missing'], 0.2));
        $this->assertNull($this->redis->brpop(['missing'], 0.2));
        $this->assertEqualsWithDelta(0.5, microtime(true) - $start, 0.35);
    }

    // ==================== Sets ====================

    public function test_sets(): void
    {
        $sorted = static function (array $members): array {
            sort($members);
            return $members;
        };

        $this->assertSame(3, $this->redis->sadd('s', 'a', 'b', 'c', 'a'));
        $this->assertSame(2, $this->redis->sadd('t', 'b', 'z'));
        $this->assertSame(['a', 'b', 'c'], $sorted($this->redis->smembers('s')));
        $this->assertSame(['a', 'b', 'c', 'z'], $sorted($this->redis->sunion('s', 't')));
        $this->assertSame(['b'], $this->redis->sinter('s', 't'));
        $this->assertSame(['a', 'c'], $sorted($this->redis->sdiff('s', 't')));
        $this->assertTrue($this->redis->sismember('s', 'a'));
        $this->assertFalse($this->redis->sismember('s', 'z'));
        $this->assertSame(1, $this->redis->srem('s', 'a', 'z'));
        $this->assertSame(2, $this->redis->scard('s'));
        $this->assertSame([], $this->redis->smembers('missing'));
    }

    public function test_random_members(): void
    {
        $this->redis->sadd('s', 'a');
        $this->assertSame('a', $this->redis->srandmember('s'));
        $this->assertSame(['a'], $this->redis->srandmember('s', 2));
        $this->assertNull($this->redis->srandmember('missing'));
        $this->assertSame([], $this->redis->srandmember('missing', 2));
        $this->assertSame('a', $this->redis->spop('s'));
        $this->assertNull($this->redis->spop('s'));
        $this->redis->sadd('s', 'a');
        $this->assertSame(['a'], $this->redis->spop('s', 2));
        $this->assertSame([], $this->redis->spop('s', 2));
    }

    // ==================== Sorted sets ====================

    public function test_sorted_sets(): void
    {
        $this->assertSame(1, $this->redis->zadd('z', 1.5, 'a'));
        $this->assertSame(3, $this->redis->zadd('z', 2, '1.2', 3, '1.7', 4, 'd'));
        $this->assertSame(['a', '1.2', '1.7', 'd'], $this->redis->zrange('z', 0, -1));
        $this->assertSame(['d', '1.7'], $this->redis->zrevrange('z', 0, 1));
        $this->assertSame(['a' => 1.5, '1.2' => 2.0], $this->redis->zrange('z', 0, 1, true));
        $this->assertSame(['d' => 4.0], $this->redis->zrevrange('z', 0, 0, true));
        $this->assertSame(['a', '1.2'], $this->redis->zrangebyscore('z', '-inf', '2'));
        $this->assertSame(['1.2'], $this->redis->zrangebyscore('z', '(1.5', '(3'));
        $this->assertSame(
            ['1.2' => 2.0],
            $this->redis->zrangebyscore('z', '-inf', '+inf', ['withscores' => true, 'limit' => [1, 1]]),
        );
        $this->assertSame(['d' => 4.0, '1.7' => 3.0], $this->redis->zrevrangebyscore('z', '+inf', '3', ['WITHSCORES' => true]));
        $this->assertSame(['d' => 4.0, '1.7' => 3.0], $this->redis->zrevrangebyscore('z', '+inf', '3', ['withscores']));
        $this->assertSame(['d', '1.7'], $this->redis->zrevrangebyscore('z', '+inf', '3', ['withscores' => false]));
        $this->assertSame([], $this->redis->zrange('missing', 0, -1, true));
        $this->assertSame(1.5, $this->redis->zscore('z', 'a'));
        $this->assertNull($this->redis->zscore('z', 'missing'));
        $this->assertSame(0, $this->redis->zrank('z', 'a'));
        $this->assertSame(3, $this->redis->zrevrank('z', 'a'));
        $this->assertNull($this->redis->zrank('z', 'missing'));
        $this->assertNull($this->redis->zrevrank('z', 'missing'));
        $this->assertSame(4, $this->redis->zcard('z'));
        $this->assertSame(2, $this->redis->zcount('z', '2', '3'));
        $this->assertSame(2.0, $this->redis->zincrby('z', 0.5, 'a'));
        $this->assertSame(1, $this->redis->zrem('z', 'a', 'missing'));
        $this->assertSame(1, $this->redis->zremrangebyrank('z', 0, 0));
        $this->assertSame(1, $this->redis->zremrangebyscore('z', '4', '+inf'));
    }

    // ==================== Keys and prefix ====================

    public function test_keys_never_contain_the_prefix(): void
    {
        $redis = $this->connect(['prefix' => 'app:']);
        $this->redis->set('user:9', 'of another application');
        $redis->mset(['user:1' => 'a', 'user:2' => 'b', 'post:1' => 'c']);
        $this->assertSame('a', $this->redis->get('app:user:1'));

        $keys = $redis->keys('user:*');
        sort($keys);
        $this->assertSame(['user:1', 'user:2'], $keys);

        $cursor = null;
        $keys = $redis->scan($cursor, 'user:*', 100);
        sort($keys);
        $this->assertSame(['user:1', 'user:2'], $keys);

        $redis->rpush('queue', 'job');
        $this->assertSame(['queue', 'job'], $redis->blpop(['queue'], 1));

        $this->assertSame(3, $redis->del(...$redis->keys('*')));
        $this->assertSame(['user:9'], $this->redis->keys('*'));
    }

    public function test_the_prefix_can_come_from_the_options(): void
    {
        $this->manager([], ['options' => ['prefix' => 'all:']])->connection()->set('k', '1');
        $this->manager(['prefix' => 'own:'], ['options' => ['prefix' => 'all:']])->connection()->set('k', '2');
        $this->assertSame(['1', '2'], $this->redis->mget(['all:k', 'own:k']));
    }

    public function test_scan_reads_every_key_once_and_stops(): void
    {
        $expected = [];

        for ($i = 0; $i < 300; $i++) {
            $expected[] = "n:$i";
            $this->redis->set("n:$i", '1');
            $this->redis->set("other:$i", '1');
        }

        $found = [];
        $cursor = null;

        while (($keys = $this->redis->scan($cursor, 'n:*', 5)) !== false) {
            array_push($found, ...$keys);
            $this->assertTrue($keys !== [] || $cursor === 0, 'Only the last page may be empty.');
        }

        sort($expected);
        $found = array_unique($found);
        sort($found);
        $this->assertSame($expected, $found);
    }

    public function test_scan_without_keys(): void
    {
        $cursor = null;
        $this->assertSame([], $this->redis->scan($cursor));
        $this->assertSame(0, $cursor);
        $this->assertFalse($this->redis->scan($cursor));
    }

    public function test_scan_is_refused_in_a_transaction(): void
    {
        $this->redis->multi();
        $this->expectException(LogicException::class);
        $cursor = null;
        $this->redis->scan($cursor);
    }

    public function test_select_and_flushdb(): void
    {
        $this->redis->set('k', '1');
        $this->assertTrue($this->redis->select(14));
        $this->assertFalse($this->redis->exists('k'));
        $this->redis->set('other', '1');
        $this->assertTrue($this->redis->flushdb());
        $this->assertFalse($this->redis->exists('other'));
        $this->redis->select(15);
        $this->assertTrue($this->redis->exists('k'));
    }

    // ==================== Errors ====================

    public function test_a_refused_command_throws(): void
    {
        $this->redis->set('text', 'abc');
        $wrongType = 'WRONGTYPE';

        $this->assertRefused('not an integer', fn() => $this->redis->incr('text'));
        $this->assertRefused($wrongType, fn() => $this->redis->hgetall('text'));
        $this->assertRefused($wrongType, fn() => $this->redis->lpush('text', 'a'));
        $this->assertRefused($wrongType, fn() => $this->redis->zscore('text', 'a'));
        $this->assertRefused('no such key', fn() => $this->redis->rename('missing', 'b'));
        $this->assertRefused('no such key', fn() => $this->redis->lset('missing', 0, 'a'));
        $this->assertRefused('DB index', fn() => $this->redis->select(9999));

        // The error is not reported again for a command that only finds nothing.
        $this->assertNull($this->redis->get('missing'));
        $this->assertSame('abc', $this->redis->get('text'));
    }

    // ==================== Scripts ====================

    public function test_scripts(): void
    {
        $script = 'return {KEYS[1], ARGV[1], ARGV[2]}';
        $this->assertSame(['k', 'a', 'b'], $this->redis->eval($script, ['name' => 'k'], ['x' => 'a', 'y' => 'b']));
        $this->assertSame(['k', 'a', 'b'], $this->redis->evalsha(sha1($script), ['name' => 'k'], ['x' => 'a', 'y' => 'b']));
        $this->assertNull($this->redis->eval('return false'));
        $this->assertTrue($this->redis->eval("return redis.call('SET', KEYS[1], '1')", ['k']));
        $this->assertRefused('NOSCRIPT', fn() => $this->redis->evalsha(str_repeat('0', 40)));
        $this->assertRefused('', fn() => $this->redis->eval('this is not lua'));
    }

    // ==================== Transactions ====================

    public function test_commands_in_a_transaction(): void
    {
        $this->redis->set('old', 'v');
        $queued = [];

        $results = $this->redis->transaction(function (Connection $redis) use (&$queued) {
            $queued = [
                $redis->set('n', '5'),
                $redis->incr('n'),
                $redis->incrbyfloat('n', 0.5),
                $redis->get('old'),
                $redis->get('missing'),
                $redis->mget(['old', 'missing']),
                $redis->hmset('h', ['f' => '1', 'g' => '2']),
                $redis->hgetall('h'),
                $redis->hmget('h', ['g', 'missing']),
                $redis->zadd('z', 1.5, 'a'),
                $redis->zrange('z', 0, -1, true),
                $redis->zrank('z', 'a'),
                $redis->zrank('z', 'missing'),
                $redis->zscore('z', 'a'),
                $redis->sadd('s', 'a'),
                $redis->smembers('s'),
                $redis->type('s'),
                $redis->type('missing'),
                $redis->expire('n', 60),
                $redis->keys('ol*'),
                $redis->blpop(['missing'], 1),
            ];
        });

        $this->assertSame(
            [true, 0, 0.0, null, null, [], true, [], [], 0, [], null, null, null, 0, [], 'none', 'none', true, [], null],
            $queued,
        );
        $this->assertSame([
            true, 6, 6.5, 'v', null, ['v', null], true, ['f' => '1', 'g' => '2'], ['g' => '2', 'missing' => null],
            1, ['a' => 1.5], 0, null, 1.5, 1, ['a'], 'set', 'none', true, ['old'], null,
        ], $results);
    }

    public function test_a_failed_command_in_a_transaction_throws(): void
    {
        $this->redis->set('text', 'abc');

        $this->assertRefused('not an integer', fn() => $this->redis->transaction(function (Connection $redis) {
            $redis->set('before', '1');
            $redis->incr('text');
            $redis->set('after', '1');
        }));

        $this->assertSame(['1', '1'], $this->redis->mget(['before', 'after']));

        // The transaction is over.
        $cursor = null;
        $this->assertCount(3, $this->redis->scan($cursor, '*', 100));
    }

    public function test_an_unknown_command_aborts_the_transaction(): void
    {
        $this->redis->multi();

        try {
            $this->raw($this->redis, 'NOPE');
        } catch (Throwable) {
            // Predis throws at once, phpredis on exec().
        }

        $this->redis->set('k', '1');

        try {
            $this->redis->exec();
            $this->fail('The transaction was aborted, but nothing was thrown.');
        } catch (\RedisException | \Predis\PredisException) {
            $this->assertFalse($this->redis->exists('k'));
        }
    }

    public function test_a_watched_key_that_changed_cancels_the_transaction(): void
    {
        $this->redis->command('watch', ['k']);
        $this->connect()->set('k', 'other');
        $this->assertFalse($this->redis->transaction(fn(Connection $redis) => $redis->set('k', 'mine')));
        $this->assertSame('other', $this->redis->get('k'));
    }

    public function test_the_exception_of_the_callback_is_kept(): void
    {
        $error = new \DomainException('mine');

        try {
            $this->redis->transaction(function (Connection $redis) use ($error) {
                $redis->set('k', '1');
                throw $error;
            });
        } catch (Throwable $e) {
            $this->assertSame($error, $e);
        }

        $this->assertFalse($this->redis->exists('k'));
        $this->assertTrue($this->redis->set('k', '2'));
    }

    public function test_the_exception_of_the_callback_is_kept_when_the_connection_is_lost(): void
    {
        $this->expectExceptionObject(new \DomainException('mine'));

        $this->redis->transaction(function (Connection $redis) {
            $this->killInTransaction($redis);
            throw new \DomainException('mine');
        });
    }

    private function killInTransaction(Connection $redis): void
    {
        $this->raw($this->connect(), 'CLIENT', 'KILL', 'TYPE', 'normal', 'SKIPME', 'yes');
        usleep(20_000);
    }

    public function test_commands_on_the_raw_client_in_a_transaction(): void
    {
        $this->redis->multi();
        $this->assertTrue($this->redis->set('k', 'v'));
        $this->redis->command('get', ['k']);
        $this->assertSame([true, 'v'], $this->redis->exec());

        $this->redis->multi();
        $this->redis->client()->set('k', 'w');
        $this->redis->get('k');
        $this->assertSame([true, 'w'], $this->redis->exec());
    }

    public function test_discard(): void
    {
        $this->redis->multi();
        $this->redis->set('k', '1');
        $this->assertTrue($this->redis->discard());
        $this->assertSame([true], $this->redis->transaction(fn(Connection $redis) => $redis->set('n', '1')));
        $this->assertFalse($this->redis->exists('k'));
    }

    // ==================== Connection ====================

    public function test_other_commands_go_to_the_client(): void
    {
        $this->redis->set('k', '1');
        $this->assertEquals(1, $this->redis->touch('k'));
        $this->assertSame('1', $this->redis->command('get', ['k']));
    }

    public function test_last_query_time(): void
    {
        $this->assertEqualsWithDelta(time(), $this->redis->getLastQueryTime(), 1);
        $property = new \ReflectionProperty(Connection::class, 'lastQueryTime');
        $cursor = null;

        foreach ([
            fn() => $this->redis->get('k'),
            fn() => $this->redis->scan($cursor),
            fn() => $this->redis->command('get', ['k']),
            fn() => $this->redis->transaction(static fn() => null),
        ] as $command) {
            $property->setValue($this->redis, 0);
            $command();
            $this->assertEqualsWithDelta(time(), $this->redis->getLastQueryTime(), 1);
        }
    }

    public function test_it_connects_again_after_disconnect(): void
    {
        $this->redis->set('k', '1');
        $this->redis->disconnect();
        $this->assertSame('1', $this->redis->get('k'));
    }
}
