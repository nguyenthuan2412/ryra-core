<?php

namespace Ryra\Core\Redis\Tests\Predis;

class RedisCommandsTest extends \Ryra\Core\Redis\Tests\RedisCommandsTest
{
    protected function client(): string
    {
        return 'predis';
    }
}
