<?php

namespace Ryra\Core\Redis\Tests;

/**
 * Behavior that Predis does not have.
 */
class PhpRedisOnlyTest extends RedisTestCase
{
    public function test_serializer(): void
    {
        $redis = $this->connect(['serializer' => \Redis::SERIALIZER_PHP]);
        $redis->set('k', ['a' => 1]);
        $this->assertSame(['a' => 1], $redis->get('k'));
        $this->assertSame('a:1:{s:1:"a";i:1;}', $this->connect()->get('k'));
        $this->assertSame([true, ['a' => 1]], $redis->transaction(function ($redis) {
            $redis->set('n', 1);
            $redis->get('k');
        }));
    }

    public function test_ping_when_the_server_is_gone(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        $redis = $this->connect(['host' => '127.0.0.1', 'port' => $port, 'database' => 0]);
        fclose(stream_socket_accept($server));
        fclose($server);

        $this->assertFalse($redis->ping());
        $redis->disconnect();
        $this->assertFalse($redis->ping());
    }
}
