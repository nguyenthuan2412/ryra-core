<?php

namespace Ryra\Core\Redis\Tests;

use Closure;
use Ryra\Core\Redis\RedisManager;
use RuntimeException;
use Swoole\Coroutine;

class RedisPubSubTest extends RedisTestCase
{
    /**
     * Publish while a subscriber listens, and return the arguments that its callback received.
     */
    private function listen(RedisManager $redis, string $method, string $channel, Closure $publish, int $messages = 1): array
    {
        $received = [];

        $this->coroutines(function () use ($redis, $method, $channel, $publish, $messages, &$received) {
            $stopped = new Coroutine\Channel(1);
            $subscriber = $redis->subscriber();

            Coroutine::create(function () use ($subscriber, $method, $channel, $messages, &$received, $stopped) {
                try {
                    $subscriber->{$method}([$channel], function (...$arguments) use (&$received, $messages) {
                        $received[] = $arguments;

                        if (count($received) === $messages) {
                            throw new RuntimeException('enough');
                        }
                    });
                } catch (\Throwable $e) {
                    $stopped->push($e->getMessage());
                }
            });

            Coroutine::sleep(0.05);

            try {
                $publish($redis);
                $this->assertSame('enough', $stopped->pop(5));
            } catch (\Throwable $e) {
                // Do not leave the subscriber waiting for ever.
                $this->raw($this->connect(), 'CLIENT', 'KILL', 'TYPE', 'pubsub');
                throw $e;
            }
        });

        return $received;
    }

    public function test_subscribe(): void
    {
        $received = $this->listen($this->manager(), 'subscribe', 'news', function (RedisManager $redis) {
            $this->assertSame(0, $redis->publish('other', 'nobody'));
            $this->assertSame(1, $redis->publish('news', 'one'));
            $this->assertSame(1, $redis->publish('news', ''));
        }, 2);

        $this->assertSame([['news', 'one'], ['news', '']], $received);
    }

    public function test_psubscribe(): void
    {
        $received = $this->listen($this->manager(), 'psubscribe', 'user.*', function (RedisManager $redis) {
            $this->assertSame(1, $redis->publish('user.5', 'hello'));
        });

        $this->assertSame([['user.5', 'hello', 'user.*']], $received);
    }

    public function test_channels_use_the_prefix(): void
    {
        $redis = $this->manager(['prefix' => 'app:']);

        $this->assertSame([['news', 'one']], $this->listen($redis, 'subscribe', 'news', function ($redis) {
            $this->assertSame(0, $this->connect()->publish('news', 'of another application'));
            $this->assertSame(1, $redis->publish('news', 'one'));
        }));

        $this->assertSame([['user.5', 'two', 'user.*']], $this->listen($redis, 'psubscribe', 'user.*', function ($redis) {
            $this->assertSame(1, $redis->publish('user.5', 'two'));
        }));
    }

    public function test_a_silent_channel_does_not_stop_the_subscriber(): void
    {
        $redis = $this->manager(['read_timeout' => 0.3]);

        $received = $this->listen($redis, 'subscribe', 'news', static function (RedisManager $redis) {
            Coroutine::sleep(0.8);
            $redis->publish('news', 'late');
        });

        $this->assertSame([['news', 'late']], $received);
    }

    public function test_the_connection_works_after_the_callback_stopped_it(): void
    {
        $this->coroutines(function () {
            $redis = $this->connect();

            Coroutine::create(function () {
                Coroutine::sleep(0.05);
                $this->connect()->publish('news', 'one');
            });

            try {
                $redis->subscribe(['news'], static fn() => throw new RuntimeException('stop'));
            } catch (RuntimeException $e) {
                $this->assertSame('stop', $e->getMessage());
            }

            $this->assertTrue($redis->set('k', '1'));
            $this->assertSame('1', $redis->get('k'));
        });
    }
}
