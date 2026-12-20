<?php

namespace Ryra\Core\Redis\Tests\Predis;

class RedisPubSubTest extends \Ryra\Core\Redis\Tests\RedisPubSubTest
{
    protected function client(): string
    {
        return 'predis';
    }
}
