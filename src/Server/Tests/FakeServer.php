<?php

namespace Ryra\Core\Server\Tests;

use Closure;

class FakeServer
{
    public static ?array $started = null;
    public static ?Closure $whileRunning = null;

    public function __construct(private object $app, private array $config) {}

    public function start(): void
    {
        self::$started = [$this->app, $this->config];
        (self::$whileRunning)();
    }
}
