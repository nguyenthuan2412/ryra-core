<?php

namespace Ryra\Core\Redis\Tests\Predis;

class RedisConnectionTest extends \Ryra\Core\Redis\Tests\RedisConnectionTest
{
    protected function client(): string
    {
        return 'predis';
    }
}
