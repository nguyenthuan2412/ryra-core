<?php

namespace Ryra\Core\Redis\Tests\Predis;

class RedisPoolTest extends \Ryra\Core\Redis\Tests\RedisPoolTest
{
    protected function client(): string
    {
        return 'predis';
    }
}
