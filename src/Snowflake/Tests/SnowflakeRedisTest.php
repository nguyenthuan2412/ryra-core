<?php

namespace Ryra\Core\Snowflake\Tests;

use Ryra\Core\Redis\Tests\RedisTestCase;
use Ryra\Core\Snowflake\RedisSequenceResolver;
use Ryra\Core\Snowflake\Snowflake;

/**
 * On a real Redis server (REDIS_TEST_HOST), skipped without one.
 */
class SnowflakeRedisTest extends RedisTestCase
{
    private function resolver(): RedisSequenceResolver
    {
        return new RedisSequenceResolver($this->manager(), null, 'test:sf:', 10);
    }

    public function test_the_counter_of_each_unit_is_kept_in_redis(): void
    {
        $resolver = $this->resolver();

        $this->assertSame([0, 1, 2], [$resolver->sequence(1000), $resolver->sequence(1000), $resolver->sequence(1000)]);
        $this->assertSame(0, $resolver->sequence(1001));
        $this->assertSame(0, $this->resolver()->sequence(1002));
        $this->assertSame(3, $this->resolver()->sequence(1000), 'Another resolver shares the counter.');

        $connection = $this->connect();
        $this->assertSame('3', $connection->get('test:sf:1000'));
        $this->assertGreaterThan(8, $connection->ttl('test:sf:1000'));
        $this->assertLessThanOrEqual(10, $connection->ttl('test:sf:1000'));
    }

    public function test_servers_with_skewed_clocks_sharing_redis_never_share_an_id(): void
    {
        $resolver = $this->resolver();
        $clocks   = [(object) ['now' => 1766400000000], (object) ['now' => 1766400000003]];
        $servers  = array_map(static fn (object $clock) => (new class (3, 3) extends Snowflake {
            public object $clock;

            public function getCurrentMillisecond(): int
            {
                return $this->clock->now;
            }
        }), $clocks);
        foreach ($servers as $i => $server) {
            $server->clock = $clocks[$i];
            $server->setSequenceResolver($resolver);
        }

        $ids = [];
        for ($step = 0; $step < 300; $step++) {
            foreach ($servers as $i => $server) {
                $ids[] = $server->id();
                // Each clock drifts on its own, and sometimes goes back.
                $clocks[$i]->now += $step % 7 === 3 ? -2 : 1;
            }
        }

        $this->assertCount(600, array_unique($ids));
    }

    public function test_processes_with_the_same_node_never_share_an_id(): void
    {
        $file     = tempnam(sys_get_temp_dir(), 'sf');
        $children = [];

        for ($p = 0; $p < 4; $p++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $snowflake = (new Snowflake(1, 1))->setSequenceResolver($this->resolver());
                $ids       = [];
                for ($i = 0; $i < 500; $i++) {
                    $ids[] = $snowflake->id();
                }
                file_put_contents($file, implode("\n", $ids) . "\n", FILE_APPEND | LOCK_EX);
                posix_kill(getmypid(), SIGKILL);
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $ids = array_filter(explode("\n", file_get_contents($file)));
        unlink($file);

        $this->assertCount(2000, $ids);
        $this->assertCount(2000, array_unique($ids));
    }

    public function test_coroutines_of_two_generators_with_the_same_node_never_share_an_id(): void
    {
        $resolver = $this->resolver();
        $first    = (new Snowflake(2, 2))->setSequenceResolver($resolver);
        $second   = (new Snowflake(2, 2))->setSequenceResolver($resolver);
        $ids      = [];

        \Swoole\Coroutine\run(function () use ($first, $second, &$ids) {
            for ($c = 0; $c < 40; $c++) {
                \Swoole\Coroutine::create(function () use ($c, $first, $second, &$ids) {
                    $snowflake = $c % 2 ? $first : $second;
                    for ($i = 0; $i < 50; $i++) {
                        $ids[] = $snowflake->id();
                    }
                });
            }
        });

        $this->assertCount(2000, $ids);
        $this->assertCount(2000, array_unique($ids));
    }
}
