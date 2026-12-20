<?php

namespace Ryra\Core\Redis\Tests\Predis;

class RedisDriversTest extends \Ryra\Core\Redis\Tests\RedisDriversTest
{
    protected function client(): string
    {
        return 'predis';
    }
}
