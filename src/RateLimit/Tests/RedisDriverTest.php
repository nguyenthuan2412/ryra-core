<?php

namespace Ryra\Core\RateLimit\Tests;

use Ryra\Core\RateLimit\Contracts\RateLimiterDriverInterface;
use Ryra\Core\RateLimit\Drivers\RedisDriver;
use Ryra\Core\Redis\Tests\RedisTestCase;

/**
 * On a real Redis server (REDIS_TEST_HOST), skipped without one.
 */
class RedisDriverTest extends RedisTestCase
{
    use RateLimitBehaviour;

    protected function limitDriver(): RateLimiterDriverInterface
    {
        return new RedisDriver($this->manager(), 'default', 'rl:');
    }

    public function test_update_gives_up_when_the_key_keeps_changing(): void
    {
        $driver = $this->limitDriver();
        $other  = $this->connect();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to update the rate limit data for [rl:busy].');

        // Another client changes the key between every read and write.
        $driver->update('busy', 60, function (?array $data) use ($other) {
            $other->set('rl:busy', (string) random_int(1, PHP_INT_MAX));

            return [['n' => 1], null];
        });
    }

    public function test_a_value_that_is_not_json_counts_as_missing(): void
    {
        $this->connect()->set('rl:junk', 'not json');

        $this->assertSame('seen null', $this->limitDriver()->update('junk', 60, fn (?array $data) => [['a' => 1], $data === null ? 'seen null' : 'seen data']));
    }

    public static function junk(): array
    {
        return [
            'fixed, not json'     => ['fixed_window', 'k:fw', 'not json'],
            'fixed, wrong type'   => ['fixed_window', 'k:fw', '{"start":"x","count":1}'],
            'sliding, not json'   => ['sliding_window', 'k:sw', 'not json'],
            'sliding, no list'    => ['sliding_window', 'k:sw', '{"timestamps":5}'],
            'token, not json'     => ['token_bucket', 'k:tb', 'not json'],
            'token, wrong type'   => ['token_bucket', 'k:tb', '{"tokens":"x","last_refill":1}'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('junk')]
    public function test_the_scripts_treat_junk_as_a_new_key(string $algorithm, string $key, string $value): void
    {
        $this->connect()->set('rl:' . $key, $value);

        $result = (new \Ryra\Core\RateLimit\RateLimiter($this->limitDriver()))->attempt('k', 3, 60, $algorithm);

        $this->assertSame([true, 2], [$result->allowed, $result->remaining]);
    }

    public function test_the_token_bucket_script_keeps_the_refill_time_to_the_microsecond(): void
    {
        $script = (new \ReflectionClassConstant(\Ryra\Core\RateLimit\Algorithms\TokenBucket::class, 'LUA'))->getValue();

        $this->limitDriver()->script($script, 'p:tb', [61, '1766400000.123456', 60, '1.000000000000']);

        $this->assertSame('{"tokens":59,"last_refill":1766400000.123456}', $this->connect()->get('rl:p:tb'));
    }

    public function test_concurrent_processes_never_lose_an_update(): void
    {
        $children = [];
        for ($p = 0; $p < 4; $p++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $driver = $this->limitDriver();
                for ($i = 0; $i < 25; $i++) {
                    $driver->update('procs', 60, fn (?array $data) => [['n' => ($data['n'] ?? 0) + 1], null]);
                }
                exit(0);
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $this->assertSame(['n' => 100], $this->limitDriver()->getData('procs'));
    }
}
