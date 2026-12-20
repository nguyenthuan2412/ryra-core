<?php

namespace Ryra\Core\Redis\Tests\Predis;

class RedisTest extends \Ryra\Core\Redis\Tests\RedisTest
{
    protected function client(): string
    {
        return 'predis';
    }
}
