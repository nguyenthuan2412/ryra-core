<?php

namespace Ryra\Core\Watcher\Tests;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Watcher\Drivers\FSEvents;
use Ryra\Core\Watcher\Drivers\Polling;
use Ryra\Core\Watcher\Watcher;

class WatcherTest extends TestCase
{
    #[RequiresOperatingSystemFamily('Darwin')]
    public function test_macos_uses_fsevents(): void
    {
        $this->assertInstanceOf(FSEvents::class, Watcher::create());
    }

    public function test_polling_can_be_forced(): void
    {
        $this->assertInstanceOf(Polling::class, Watcher::create(true));
    }
}
